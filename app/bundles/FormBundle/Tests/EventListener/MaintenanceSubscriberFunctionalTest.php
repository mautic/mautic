<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\EventListener;

use Mautic\CoreBundle\Command\CleanupMaintenanceCommand;
use Mautic\CoreBundle\Event\MaintenanceEvent;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\FileUploader;
use Mautic\CoreBundle\Helper\InputHelper;
use Mautic\CoreBundle\Helper\Serializer;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\FormBundle\Entity\Field;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\FormRepository;
use Mautic\FormBundle\Entity\Submission;
use Mautic\FormBundle\Entity\SubmissionRepository;
use Mautic\FormBundle\Entity\SubmissionTotal;
use Mautic\FormBundle\Entity\SubmissionTotalRepository;
use Mautic\FormBundle\EventListener\MaintenanceSubscriber;
use Mautic\FormBundle\Helper\FormUploader;
use Mautic\FormBundle\Helper\SubmissionFileRemover;
use Mautic\FormBundle\Tests\FormTestHelperTrait;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\Translation\TranslatorInterface;

// Upload folders are named after form ids, which repeat across the per-worker databases, and teardown removes them,
// so a parallel worker could delete the files of a test running in another one
#[Group('non-parallel')]
final class MaintenanceSubscriberFunctionalTest extends MauticMysqlTestCase
{
    use FormTestHelperTrait;

    private const int RETENTION_DAYS = 30;

    private const string STAT_LABEL_KEY = 'mautic.maintenance.form_submissions';

    private const string KEPT_STAT_LABEL_KEY = 'mautic.maintenance.form_submissions_kept';

    private const string CONFIRMATION_KEY = 'mautic.maintenance.confirm_form_submission_purge';

    private const string SUBMITTED_BEFORE_RETENTION = '-31 days';

    private const string SUBMITTED_WITHIN_RETENTION = '-29 days';

    private const string SUBMITTED_YESTERDAY = '-1 day';

    private const string FILE_FIELD_ALIAS = 'document';

    private const string SECOND_FILE_FIELD_ALIAS = 'contract';

    private const string FILE_NAME = 'report.pdf';

    private const string LOCKED_FILE_NAME = 'locked.pdf';

    private const string OLD_FILE_NAME = 'old.pdf';

    private const string NEWER_FILE_CONTENT = 'Newer personal data';

    private const string OLD_SUBMISSION_NAME = 'Old';

    private const string NEW_SUBMISSION_NAME = 'New';

    private const string LOCKED_SUBMISSION_NAME = 'Locked';

    private const string NEW_FILE_NAME = 'new.pdf';

    private const string PARTLY_DELETED_SUBMISSION_NAME = 'Partly deleted';

    protected $useCleanupRollback = false;

    /**
     * @var string[]
     */
    private array $uploadDirectories = [];

    protected function setUp(): void
    {
        // Set either way, so that a period saved on the instance that runs the tests does not change the result
        $this->configParams[MaintenanceSubscriber::RETENTION_DAYS_PARAMETER] = str_contains($this->name(), 'WithoutARetentionPeriod') ? null : self::RETENTION_DAYS;

        parent::setUp();
    }

    protected function beforeTearDown(): void
    {
        new Filesystem()->remove($this->uploadDirectories);
    }

    public function testSubmissionsOlderThanTheRetentionPeriodAreDeletedWithTheirValues(): void
    {
        $formA   = $this->createFormViaApi($this->getPayLoad());
        $formB   = $this->createFormViaApi($this->getPayLoad());
        $contact = $this->createContact('contact@example.com');

        $this->createSubmission($formA, 'Old with contact', self::SUBMITTED_BEFORE_RETENTION, $contact);
        $this->createSubmission($formA, 'Old without contact', '-400 days');
        $keptSubmissionId = $this->createSubmission($formA, self::NEW_SUBMISSION_NAME, self::SUBMITTED_WITHIN_RETENTION, $contact);
        $this->createSubmission($formB, 'Old B', self::SUBMITTED_BEFORE_RETENTION);
        $this->assertSame(3, $this->getSubmissionCount($formA));

        $commandTester = $this->runCleanup();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertSame(3, $this->getStat($commandTester->getDisplay()));
        $this->assertSame([self::NEW_SUBMISSION_NAME], $this->getResultsNames($formA));
        $this->assertSame([], $this->getResultsNames($formB));
        $this->assertSame([$keptSubmissionId], $this->getSubmissionIds());
        $this->assertSame(1, $this->getSubmissionCount($formA), 'The deleted submissions must no longer count toward the submission limit.');
        $this->assertSame(0, $this->getSubmissionCount($formB));
        $this->assertInstanceOf(Lead::class, $this->em->find(Lead::class, $contact->getId()), 'The contact of a deleted submission must be kept.');
    }

    public function testSubmissionStatisticsAreKept(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad());
        $this->createSubmission($form, self::OLD_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION);
        self::getContainer()->get(SubmissionTotalRepository::class)->increment($form['id'], new \DateTime(self::SUBMITTED_BEFORE_RETENTION));
        $totalsBefore = $this->getSubmissionTotals();
        $this->assertNotSame([], $totalsBefore);

        $this->runCleanup();

        $this->assertSame([], $this->getSubmissionIds());
        $this->assertSame($totalsBefore, $this->getSubmissionTotals());
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('cleanupOptionsProvider')]
    public function testTheOptionsOfTheCommandDoNotChangeTheRetentionPeriod(array $options): void
    {
        $form = $this->createFormViaApi($this->getPayLoad());
        $this->createSubmission($form, self::OLD_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION);
        $this->createSubmission($form, self::NEW_SUBMISSION_NAME, self::SUBMITTED_WITHIN_RETENTION);

        $this->assertSame(1, $this->getStat($this->runCleanup($options)->getDisplay()));
        $this->assertSame([self::NEW_SUBMISSION_NAME], $this->getResultsNames($form));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function cleanupOptionsProvider(): iterable
    {
        yield 'days-old shorter than the retention period' => [['--days-old' => 1]];
        yield 'days-old longer than the retention period' => [['--days-old' => 3650]];
        yield 'gdpr' => [['--gdpr' => true]];
    }

    public function testSubmissionsAreKeptWithoutARetentionPeriod(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad());
        $this->createSubmission($form, self::OLD_SUBMISSION_NAME, '-4000 days');

        $commandTester = $this->runCleanup(['--days-old' => 1]);

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertNull($this->getStat($commandTester->getDisplay()), 'Without a retention period the cleanup must not report form submissions.');
        $this->assertSame([self::OLD_SUBMISSION_NAME], $this->getResultsNames($form));
        $this->assertSame(1, $this->getSubmissionCount($form));
    }

    public function testNothingIsDeletedWhenNoSubmissionIsOlderThanTheRetentionPeriod(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad());
        $this->createSubmission($form, self::NEW_SUBMISSION_NAME, self::SUBMITTED_WITHIN_RETENTION);

        $commandTester = $this->runCleanup();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertSame(0, $this->getStat($commandTester->getDisplay()));
        $this->assertSame([self::NEW_SUBMISSION_NAME], $this->getResultsNames($form));
        $this->assertSame(1, $this->getSubmissionCount($form));
    }

    public function testOldSubmissionsAreDeletedWhenTheFormResultsTableIsMissing(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad());
        $this->createSubmission($form, self::OLD_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION);
        $keptSubmissionId = $this->createSubmission($form, self::NEW_SUBMISSION_NAME, self::SUBMITTED_YESTERDAY);
        $this->connection->executeStatement(
            'DROP TABLE '.self::getContainer()->get(SubmissionRepository::class)->getResultsTableName($form['id'], $form['alias'])
        );

        $commandTester = $this->runCleanup();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertSame(1, $this->getStat($commandTester->getDisplay()));
        $this->assertSame([$keptSubmissionId], $this->getSubmissionIds());
        $this->assertSame(1, $this->getSubmissionCount($form));
    }

    public function testDryRunCountsTheSubmissionsAndDeletesNothing(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $file = $this->createUploadedFile($form, self::OLD_FILE_NAME);
        $this->createSubmission($form, 'Old 1', self::SUBMITTED_BEFORE_RETENTION, null, [self::FILE_FIELD_ALIAS => self::OLD_FILE_NAME]);
        $this->createSubmission($form, 'Old 2', '-60 days');
        $this->createSubmission($form, self::NEW_SUBMISSION_NAME, self::SUBMITTED_YESTERDAY);

        $this->assertSame(2, $this->getStat($this->runCleanup(['--dry-run' => true])->getDisplay()));
        $this->assertSame(['Old 1', 'Old 2', self::NEW_SUBMISSION_NAME], $this->getResultsNames($form));
        $this->assertSame(3, $this->getSubmissionCount($form));
        $this->assertFileExists($file);
    }

    public function testUploadedFilesOfDeletedSubmissionsAreDeleted(): void
    {
        $form     = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $oldFile  = $this->createUploadedFile($form, self::OLD_FILE_NAME);
        $keptFile = $this->createUploadedFile($form, self::NEW_FILE_NAME);
        $this->createSubmission($form, self::OLD_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION, null, [self::FILE_FIELD_ALIAS => self::OLD_FILE_NAME]);
        $this->createSubmission($form, self::NEW_SUBMISSION_NAME, self::SUBMITTED_YESTERDAY, null, [self::FILE_FIELD_ALIAS => self::NEW_FILE_NAME]);

        $this->runCleanup();

        $this->assertFileDoesNotExist($oldFile);
        $this->assertFileExists($keptFile);
        $this->assertSame([self::NEW_SUBMISSION_NAME], $this->getResultsNames($form));
    }

    public function testSubmissionIsKeptWhenItsUploadedFileCannotBeDeleted(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $file = $this->createUploadedFile($form, self::LOCKED_FILE_NAME);
        $this->createSubmission($form, self::LOCKED_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION, null, [self::FILE_FIELD_ALIAS => self::LOCKED_FILE_NAME]);
        $this->createSubmission($form, 'Old without file', self::SUBMITTED_BEFORE_RETENTION);

        // A file uploader that cannot delete the file, for example because of missing permissions.
        $event = $this->runSubscriber($this->createSubscriber($this->createStub(FileUploader::class)));

        $this->assertSame([$this->getStatLabel() => 1, $this->getKeptStatLabel() => 1], $event->getStats());
        $this->assertFileDoesNotExist($file, 'The file must not keep a name that a newer upload can get.');
        $claimedFileName = (string) $this->getStoredFileName($form, self::FILE_FIELD_ALIAS);
        $this->assertFileExists(dirname($file).'/'.$claimedFileName);
        $this->assertNotSame($claimedFileName, InputHelper::filename($claimedFileName), 'No upload must be able to get the new name of the file.');
        $this->assertSame([self::LOCKED_SUBMISSION_NAME], $this->getResultsNames($form));
        $this->assertSame(1, $this->getSubmissionCount($form));
    }

    public function testDeletedFileIsForgottenWhenAnotherFileOfTheSubmissionCannotBeDeleted(): void
    {
        $fields   = $this->getFieldsWithFileField();
        $fields[] = ['label' => 'Contract', 'type' => 'file', 'alias' => self::SECOND_FILE_FIELD_ALIAS, 'properties' => ['allowed_file_size' => 1, 'allowed_file_extensions' => ['pdf']]];
        $form     = $this->createFormViaApi($this->getPayLoad(['fields' => $fields]));
        $deleted  = $this->createUploadedFile($form, self::FILE_NAME);
        $locked   = $this->createUploadedFile($form, self::LOCKED_FILE_NAME, self::SECOND_FILE_FIELD_ALIAS);
        $this->createSubmission($form, self::PARTLY_DELETED_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION, null, [self::FILE_FIELD_ALIAS => self::FILE_NAME, self::SECOND_FILE_FIELD_ALIAS => self::LOCKED_FILE_NAME]);

        // A file uploader that can delete one of the two files only.
        $fileUploader = $this->createStub(FileUploader::class);
        $fileUploader->method('delete')->willReturnCallback(static function (string $path) use ($deleted): void {
            if (dirname($path) === dirname($deleted)) {
                unlink($path);
            }
        });
        $subscriber = $this->createSubscriber($fileUploader);

        $this->runSubscriber($subscriber);

        $this->assertFileDoesNotExist($deleted);
        $this->assertNull($this->getStoredFileName($form, self::FILE_FIELD_ALIAS));
        $this->assertFileExists(dirname($locked).'/'.$this->getStoredFileName($form, self::SECOND_FILE_FIELD_ALIAS));
        $this->assertSame([self::PARTLY_DELETED_SUBMISSION_NAME], $this->getResultsNames($form));

        // A newer submission gets the name of the deleted file. The next run must not delete this file.
        new Filesystem()->dumpFile($deleted, self::NEWER_FILE_CONTENT);
        $this->runSubscriber($subscriber);

        $this->assertFileExists($deleted);
        $this->assertSame([self::PARTLY_DELETED_SUBMISSION_NAME], $this->getResultsNames($form));
    }

    public function testFileUploadedUnderTheSameNameDuringTheCleanupIsKept(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $file = $this->createUploadedFile($form, self::FILE_NAME);
        $this->createSubmission($form, self::OLD_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION, null, [self::FILE_FIELD_ALIAS => self::FILE_NAME]);

        // A newer submission uploads a file with the same name right after the cleanup deleted the old file.
        $fileUploader = $this->createStub(FileUploader::class);
        $fileUploader->method('delete')->willReturnCallback(static function (string $path) use ($file): void {
            unlink($path);
            new Filesystem()->dumpFile($file, self::NEWER_FILE_CONTENT);
        });
        $event = $this->runSubscriber($this->createSubscriber($fileUploader));

        $this->assertSame([$this->getStatLabel() => 1], $event->getStats());
        $this->assertSame([], $this->getResultsNames($form));
        $this->assertStringEqualsFile($file, self::NEWER_FILE_CONTENT);
        $this->assertSame([self::FILE_NAME], array_values(array_diff(scandir(dirname($file)), ['.', '..'])));
    }

    public function testClaimedFileIsDeletedLaterEvenIfItsNewNameWasNotStored(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $file = $this->createUploadedFile($form, self::FILE_NAME);
        $this->createSubmission($form, self::OLD_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION, null, [self::FILE_FIELD_ALIAS => self::FILE_NAME]);

        // The first run cannot delete the file.
        $this->runSubscriber($this->createSubscriber($this->createStub(FileUploader::class)));
        $claimedFile = dirname($file).'/'.$this->getStoredFileName($form, self::FILE_FIELD_ALIAS);
        $this->assertFileExists($claimedFile);

        // The new name was not stored, and a newer submission uploaded a file with the old name in the meantime.
        $this->connection->executeStatement('UPDATE '.self::getContainer()->get(SubmissionRepository::class)->getResultsTableName($form['id'], $form['alias']).' SET '.self::FILE_FIELD_ALIAS." = '".self::FILE_NAME."'");
        new Filesystem()->dumpFile($file, self::NEWER_FILE_CONTENT);

        $this->runCleanup();

        $this->assertFileDoesNotExist($claimedFile);
        $this->assertStringEqualsFile($file, self::NEWER_FILE_CONTENT);
        $this->assertSame([], $this->getResultsNames($form));
    }

    public function testSubmissionKeepsItsFileNameWhenTheFileCannotBeRenamed(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $file = $this->createUploadedFile($form, self::LOCKED_FILE_NAME);
        $this->createSubmission($form, self::LOCKED_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION, null, [self::FILE_FIELD_ALIAS => self::LOCKED_FILE_NAME]);

        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('rename')->willThrowException(new IOException('The file cannot be renamed.'));
        $logger = $this->createMock(LoggerInterface::class);
        $loggedFileNames = [];
        $logger->expects($this->once())->method('error')->willReturnCallback(static function (string $message, array $context) use (&$loggedFileNames): void {
            $loggedFileNames[] = $context['fileName'];
        });
        $event = $this->runSubscriber($this->createSubscriber(self::getContainer()->get(FileUploader::class), $logger, $filesystem));

        $this->assertSame([$this->getStatLabel() => 0, $this->getKeptStatLabel() => 1], $event->getStats());
        $this->assertSame([self::LOCKED_FILE_NAME], $loggedFileNames);
        $this->assertFileExists($file);
        $this->assertSame(self::LOCKED_FILE_NAME, $this->getStoredFileName($form, self::FILE_FIELD_ALIAS));
        $this->assertSame([self::LOCKED_SUBMISSION_NAME], $this->getResultsNames($form));
    }

    public function testSubmissionStoresTheNewFileNameBeforeTheFileIsDeleted(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $this->createUploadedFile($form, self::FILE_NAME);
        $this->createSubmission($form, self::OLD_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION, null, [self::FILE_FIELD_ALIAS => self::FILE_NAME]);

        // If the run stops right after the file is deleted, the submission must not know the name "report.pdf" anymore.
        $storedFileNames = [];
        $fileUploader    = $this->createStub(FileUploader::class);
        $fileUploader->method('delete')->willReturnCallback(function (string $path) use ($form, &$storedFileNames): void {
            $storedFileNames[basename($path)] = $this->getStoredFileName($form, self::FILE_FIELD_ALIAS);
            unlink($path);
        });
        $this->runSubscriber($this->createSubscriber($fileUploader));

        $this->assertCount(1, $storedFileNames);
        $this->assertSame(array_keys($storedFileNames), array_values($storedFileNames), 'The submission must store the new name of the file before the file is deleted.');
        $this->assertNotSame(self::FILE_NAME, array_key_first($storedFileNames));
        $this->assertSame([], $this->getResultsNames($form));
    }

    public function testNameOfAMissingFileIsForgottenBeforeTheSubmissionIsDeleted(): void
    {
        $formData     = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $submissionId = $this->createSubmission($formData, self::OLD_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION, null, [self::FILE_FIELD_ALIAS => 'missing.pdf']);
        $this->em->clear();
        $form = $this->em->find(Form::class, $formData['id']);
        $this->assertInstanceOf(Form::class, $form);

        // The run stops before the submission is deleted.
        self::getContainer()->get(SubmissionFileRemover::class)->deleteSubmissionsInBatches(
            $form,
            true,
            1,
            static fn (int $lastId): array => 0 === $lastId ? [$submissionId] : [],
            static fn (): int => 0
        );

        $this->assertNull($this->getStoredFileName($formData, self::FILE_FIELD_ALIAS), 'A newer upload can get the name of the missing file, so the submission must not know it anymore.');
        $this->assertSame([self::OLD_SUBMISSION_NAME], $this->getResultsNames($formData));
    }

    public function testFilesOfAFormAreDeletedByOneProcessAtATime(): void
    {
        $form = $this->em->find(Form::class, $this->createFormViaApi($this->getPayLoad())['id']);
        $this->assertInstanceOf(Form::class, $form);
        $otherProcessLock = self::getContainer()->get(LockFactory::class)->createLock(SubmissionFileRemover::LOCK_KEY_PREFIX.$form->getId());

        $lockedForOthers = null;
        self::getContainer()->get(SubmissionFileRemover::class)->deleteSubmissionsInBatches(
            $form,
            true,
            1,
            static fn (int $lastId): array => 0 === $lastId ? [1] : [],
            static function () use ($otherProcessLock, &$lockedForOthers): int {
                $lockedForOthers = !$otherProcessLock->acquire();

                return 0;
            }
        );

        $this->assertTrue($lockedForOthers, 'Another process must wait while the files of the form are deleted.');
        $this->assertTrue($otherProcessLock->acquire(), 'The lock must be released afterwards.');
        $otherProcessLock->release();
    }

    public function testAllBatchesAreDeleted(): void
    {
        $form       = $this->createFormViaApi($this->getPayLoad());
        $batchLimit = 1000;
        $this->connection->executeStatement('INSERT INTO '.MAUTIC_TABLE_PREFIX.'form_submissions (form_id, date_submitted, referer) VALUES '.implode(', ', array_fill(0, $batchLimit + 5, sprintf("(%d, '%s', 'https://example.com/form')", $form['id'], new \DateTime(self::SUBMITTED_BEFORE_RETENTION, new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')))));
        $this->connection->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX.'forms SET submission_count = ? WHERE id = ?', [$batchLimit + 5, $form['id']]);
        $keptSubmissionId = $this->createSubmission($form, self::NEW_SUBMISSION_NAME, self::SUBMITTED_YESTERDAY);

        $this->assertSame($batchLimit + 5, $this->getStat($this->runCleanup()->getDisplay()));
        $this->assertSame([$keptSubmissionId], $this->getSubmissionIds());
        $this->assertSame(1, $this->getSubmissionCount($form));
    }

    public function testTheDeletedSubmissionsAreWrittenToTheAuditLog(): void
    {
        $this->createSubmission($this->createFormViaApi($this->getPayLoad()), self::OLD_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION);

        $this->runCleanup();

        $details = $this->connection->fetchOne(
            'SELECT details FROM '.MAUTIC_TABLE_PREFIX."audit_log WHERE bundle = 'core' AND object = 'maintenance' AND action = 'cleanup' ORDER BY id DESC LIMIT 1"
        );
        $this->assertIsString($details);
        $details = Serializer::decode($details);
        $this->assertSame(1, $details['stats'][$this->getStatLabel()] ?? null);
        $this->assertSame(self::RETENTION_DAYS, $details[MaintenanceSubscriber::RETENTION_DAYS_PARAMETER] ?? null, 'The log must say which period decided what was deleted.');
    }

    public function testTheConfirmationNamesTheRetentionPeriodAndNothingIsDeletedWhenDeclined(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad());
        $this->createSubmission($form, self::OLD_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION);

        $display = $this->runCleanupAndDecline();

        $this->assertStringContainsString($this->getConfirmation(), $display);
        $this->assertSame([self::OLD_SUBMISSION_NAME], $this->getResultsNames($form));
    }

    public function testTheConfirmationDoesNotMentionFormSubmissionsWithoutARetentionPeriod(): void
    {
        $this->assertStringNotContainsString($this->getConfirmation(), $this->runCleanupAndDecline());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function storedNameThatIsNotAnUploadProvider(): iterable
    {
        yield 'the folder of the field' => ['.'];
        yield 'the folder of the form' => ['..'];
        yield 'a file of another field' => ['../other/report.pdf'];
        yield 'a path inside the folder' => ['archive/report.pdf'];
        yield 'a path with a backslash' => ['archive\\report.pdf'];
        yield 'a folder inside the folder of the field' => ['archive'];
    }

    /**
     * No upload can be stored under such a name, but if one is, the cleanup must not follow it out of the folder of the field.
     */
    #[DataProvider('storedNameThatIsNotAnUploadProvider')]
    public function testStoredNameThatIsNotAnUploadIsNeverRenamedOrDeleted(string $storedName): void
    {
        $form        = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $otherUpload = $this->createUploadedFile($form, self::NEW_FILE_NAME);
        $fieldFolder = dirname($otherUpload);
        $archived    = $fieldFolder.'/archive/report.pdf';
        $otherField  = dirname($fieldFolder).'/other/report.pdf';
        new Filesystem()->dumpFile($archived, 'Personal data');
        new Filesystem()->dumpFile($otherField, 'Personal data');
        $this->createSubmission($form, self::OLD_SUBMISSION_NAME, self::SUBMITTED_BEFORE_RETENTION, null, [self::FILE_FIELD_ALIAS => $storedName]);

        $fileUploader = $this->createMock(FileUploader::class);
        $fileUploader->expects($this->never())->method('delete');
        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->expects($this->never())->method('rename');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $event = $this->runSubscriber($this->createSubscriber($fileUploader, $logger, $filesystem));

        $this->assertSame([$this->getStatLabel() => 1], $event->getStats(), 'The submission itself is still deleted.');
        $this->assertFileExists($otherUpload);
        $this->assertFileExists($archived);
        $this->assertFileExists($otherField);
    }

    private function createSubscriber(FileUploader $fileUploader, LoggerInterface $logger = new NullLogger(), Filesystem $filesystem = new Filesystem()): MaintenanceSubscriber
    {
        $submissionRepository = self::getContainer()->get(SubmissionRepository::class);

        return new MaintenanceSubscriber(
            self::getContainer()->get(CoreParametersHelper::class),
            self::getContainer()->get(FormRepository::class),
            $submissionRepository,
            new SubmissionFileRemover($submissionRepository, self::getContainer()->get(FormUploader::class), $fileUploader, $logger, self::getContainer()->get(LockFactory::class), $filesystem),
            self::getContainer()->get(TranslatorInterface::class)
        );
    }

    private function runSubscriber(MaintenanceSubscriber $subscriber): MaintenanceEvent
    {
        $this->em->clear();
        $event = new MaintenanceEvent(365, false, false);
        $subscriber->onDataCleanup($event);

        return $event;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runCleanup(array $options = []): CommandTester
    {
        $this->em->clear();

        return $this->testSymfonyCommand(CleanupMaintenanceCommand::NAME, $options + ['--no-interaction' => true]);
    }

    /**
     * Runs the cleanup as someone would by hand and answers the confirmation with "n".
     */
    private function runCleanupAndDecline(): string
    {
        $this->em->clear();
        $command       = new Application(self::getContainer()->get(KernelInterface::class))->find(CleanupMaintenanceCommand::NAME);
        $commandTester = new CommandTester($command);
        $commandTester->setInputs(['n']);
        $commandTester->execute(['--bypass-locking' => true]);

        return $commandTester->getDisplay();
    }

    private function getConfirmation(): string
    {
        return self::getContainer()->get(TranslatorInterface::class)->trans(self::CONFIRMATION_KEY, ['%days%' => self::RETENTION_DAYS]);
    }

    /**
     * Reads the number of form submissions from the table of the cleanup command. Null if the table has no such row.
     */
    private function getStat(string $display): ?int
    {
        return 1 === preg_match('/\|\s*'.preg_quote($this->getStatLabel(), '/').'\s*\|\s*(\d+)\s*\|/', $display, $matches) ? (int) $matches[1] : null;
    }

    private function getStatLabel(): string
    {
        return self::getContainer()->get(TranslatorInterface::class)->trans(self::STAT_LABEL_KEY);
    }

    private function getKeptStatLabel(): string
    {
        return self::getContainer()->get(TranslatorInterface::class)->trans(self::KEPT_STAT_LABEL_KEY);
    }

    private function createContact(string $email): Lead
    {
        $contact = new Lead();
        $contact->setEmail($email);
        $this->em->persist($contact);
        $this->em->flush();

        return $contact;
    }

    /**
     * Creates a submission and its record in the form results table.
     *
     * @param array<string, mixed>  $form
     * @param array<string, string> $results
     */
    private function createSubmission(array $form, string $name, string $submitted, ?Lead $contact = null, array $results = []): int
    {
        $submission = new Submission();
        $submission->setForm($this->em->getReference(Form::class, $form['id']));
        $submission->setLead($contact);
        $submission->setDateSubmitted(new \DateTime($submitted));
        $submission->setReferer('https://example.com/form');
        $submission->setResults(['name' => $name] + $results);
        self::getContainer()->get(SubmissionRepository::class)->saveEntity($submission);

        return $submission->getId();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getFieldsWithFileField(): array
    {
        return [
            ['label' => 'Name', 'type' => 'text', 'alias' => 'name'],
            ['label' => 'Document', 'type' => 'file', 'alias' => self::FILE_FIELD_ALIAS, 'properties' => ['allowed_file_size' => 1, 'allowed_file_extensions' => ['pdf']]],
            ['label' => 'Submit', 'type' => 'button'],
        ];
    }

    /**
     * @param array<string, mixed> $form
     */
    private function createUploadedFile(array $form, string $fileName, string $fieldAlias = self::FILE_FIELD_ALIAS): string
    {
        $field = $this->em->find(Field::class, array_column($form['fields'], 'id', 'alias')[$fieldAlias]);
        $this->assertInstanceOf(Field::class, $field);

        $filePath = self::getContainer()->get(FormUploader::class)->getCompleteFilePath($field, $fileName);
        new Filesystem()->dumpFile($filePath, 'Personal data');
        $this->uploadDirectories[] = dirname($filePath, 2);

        return $filePath;
    }

    /**
     * @param array<string, mixed> $form
     */
    private function getSubmissionCount(array $form): int
    {
        return (int) $this->connection->fetchOne('SELECT submission_count FROM '.MAUTIC_TABLE_PREFIX.'forms WHERE id = ?', [$form['id']]);
    }

    /**
     * @return int[]
     */
    private function getSubmissionIds(): array
    {
        return array_map(intval(...), $this->connection->fetchFirstColumn('SELECT id FROM '.MAUTIC_TABLE_PREFIX.'form_submissions ORDER BY id'));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getSubmissionTotals(): array
    {
        return $this->connection->fetchAllAssociative('SELECT form_id, total FROM '.MAUTIC_TABLE_PREFIX.SubmissionTotal::TABLE_NAME.' ORDER BY form_id');
    }

    /**
     * @param array<string, mixed> $form
     */
    private function getStoredFileName(array $form, string $fieldAlias): ?string
    {
        return $this->connection->fetchOne('SELECT '.$fieldAlias.' FROM '.self::getContainer()->get(SubmissionRepository::class)->getResultsTableName($form['id'], $form['alias']).' ORDER BY submission_id LIMIT 1') ?: null;
    }

    /**
     * @param array<string, mixed> $form
     *
     * @return string[]
     */
    private function getResultsNames(array $form): array
    {
        return $this->connection->fetchFirstColumn('SELECT name FROM '.self::getContainer()->get(SubmissionRepository::class)->getResultsTableName($form['id'], $form['alias']).' ORDER BY submission_id');
    }
}
