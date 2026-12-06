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
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\Translation\TranslatorInterface;

final class MaintenanceSubscriberFunctionalTest extends MauticMysqlTestCase
{
    use FormTestHelperTrait;

    private const RETENTION_DAYS = 30;

    private const STAT_LABEL_KEY = 'mautic.maintenance.form_submissions';

    protected $useCleanupRollback = false;

    /**
     * @var string[]
     */
    private array $uploadDirectories = [];

    protected function setUp(): void
    {
        if (!str_starts_with($this->name(), 'testSubmissionsAreKeptWithoutARetentionPeriod')) {
            $this->configParams[MaintenanceSubscriber::RETENTION_DAYS_PARAMETER] = self::RETENTION_DAYS;
        }

        parent::setUp();
    }

    protected function beforeTearDown(): void
    {
        (new Filesystem())->remove($this->uploadDirectories);
    }

    public function testSubmissionsOlderThanTheRetentionPeriodAreDeletedWithTheirValues(): void
    {
        $formA   = $this->createFormViaApi($this->getPayLoad());
        $formB   = $this->createFormViaApi($this->getPayLoad());
        $contact = $this->createContact('contact@example.com');

        $this->createSubmission($formA, 'Old with contact', '-31 days', $contact);
        $this->createSubmission($formA, 'Old without contact', '-400 days');
        $keptSubmissionId = $this->createSubmission($formA, 'New', '-29 days', $contact);
        $this->createSubmission($formB, 'Old B', '-31 days');
        $this->assertSame(3, $this->getSubmissionCount($formA));

        $commandTester = $this->runCleanup();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertSame(3, $this->getStat($commandTester->getDisplay()));
        $this->assertSame(['New'], $this->getResultsNames($formA));
        $this->assertSame([], $this->getResultsNames($formB));
        $this->assertSame([$keptSubmissionId], $this->getSubmissionIds());
        $this->assertSame(1, $this->getSubmissionCount($formA), 'The deleted submissions must no longer count toward the submission limit.');
        $this->assertSame(0, $this->getSubmissionCount($formB));
        $this->assertInstanceOf(Lead::class, $this->em->find(Lead::class, $contact->getId()), 'The contact of a deleted submission must be kept.');
    }

    public function testSubmissionStatisticsAreKept(): void
    {
        $form      = $this->createFormViaApi($this->getPayLoad());
        $submitted = new \DateTime('-31 days');
        $this->createSubmission($form, 'Old', '-31 days');
        self::getContainer()->get(SubmissionTotalRepository::class)->increment($form['id'], $submitted);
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
        $this->createSubmission($form, 'Old', '-31 days');
        $this->createSubmission($form, 'New', '-29 days');

        $commandTester = $this->runCleanup($options);

        $this->assertSame(1, $this->getStat($commandTester->getDisplay()));
        $this->assertSame(['New'], $this->getResultsNames($form));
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
        $this->createSubmission($form, 'Old', '-4000 days');

        $commandTester = $this->runCleanup(['--days-old' => 1]);

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertNull($this->getStat($commandTester->getDisplay()), 'Without a retention period the cleanup must not report form submissions.');
        $this->assertSame(['Old'], $this->getResultsNames($form));
        $this->assertSame(1, $this->getSubmissionCount($form));
    }

    public function testNothingIsDeletedWhenNoSubmissionIsOlderThanTheRetentionPeriod(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad());
        $this->createSubmission($form, 'New', '-29 days');

        $commandTester = $this->runCleanup();

        $this->assertSame(0, $commandTester->getStatusCode());
        $this->assertSame(0, $this->getStat($commandTester->getDisplay()));
        $this->assertSame(['New'], $this->getResultsNames($form));
        $this->assertSame(1, $this->getSubmissionCount($form));
    }

    public function testOldSubmissionsAreDeletedWhenTheFormResultsTableIsMissing(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad());
        $this->createSubmission($form, 'Old', '-31 days');
        $keptSubmissionId = $this->createSubmission($form, 'New', '-1 day');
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
        $file = $this->createUploadedFile($form, 'old.pdf');
        $this->createSubmission($form, 'Old 1', '-31 days', null, ['document' => 'old.pdf']);
        $this->createSubmission($form, 'Old 2', '-60 days');
        $this->createSubmission($form, 'New', '-1 day');

        $commandTester = $this->runCleanup(['--dry-run' => true]);

        $this->assertSame(2, $this->getStat($commandTester->getDisplay()));
        $this->assertSame(['Old 1', 'Old 2', 'New'], $this->getResultsNames($form));
        $this->assertSame(3, $this->getSubmissionCount($form));
        $this->assertFileExists($file);
    }

    public function testUploadedFilesOfDeletedSubmissionsAreDeleted(): void
    {
        $form     = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $oldFile  = $this->createUploadedFile($form, 'old.pdf');
        $keptFile = $this->createUploadedFile($form, 'new.pdf');
        $this->createSubmission($form, 'Old', '-31 days', null, ['document' => 'old.pdf']);
        $this->createSubmission($form, 'New', '-1 day', null, ['document' => 'new.pdf']);

        $this->runCleanup();

        $this->assertFileDoesNotExist($oldFile);
        $this->assertFileExists($keptFile);
        $this->assertSame(['New'], $this->getResultsNames($form));
    }

    public function testSubmissionIsKeptWhenItsUploadedFileCannotBeDeleted(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $file = $this->createUploadedFile($form, 'locked.pdf');
        $this->createSubmission($form, 'Locked', '-31 days', null, ['document' => 'locked.pdf']);
        $this->createSubmission($form, 'Old without file', '-31 days');

        // A file uploader that cannot delete the file, for example because of missing permissions.
        $submissionRepository = self::getContainer()->get(SubmissionRepository::class);
        $subscriber           = new MaintenanceSubscriber(
            self::getContainer()->get(CoreParametersHelper::class),
            self::getContainer()->get(FormRepository::class),
            $submissionRepository,
            new SubmissionFileRemover(
                $submissionRepository,
                self::getContainer()->get(FormUploader::class),
                $this->createStub(FileUploader::class),
                new NullLogger(),
                self::getContainer()->get(LockFactory::class),
                new Filesystem()
            ),
            self::getContainer()->get(TranslatorInterface::class)
        );

        $this->em->clear();
        $event = new MaintenanceEvent(365, false, false);
        $subscriber->onDataCleanup($event);

        $this->assertSame([$this->getStatLabel() => 1], $event->getStats());
        $this->assertFileDoesNotExist($file, 'The file must not keep a name that a newer upload can get.');
        $claimedFileName = (string) $this->getStoredFileName($form, 'document');
        $this->assertFileExists(dirname($file).'/'.$claimedFileName);
        $this->assertNotSame($claimedFileName, InputHelper::filename($claimedFileName), 'No upload must be able to get the new name of the file.');
        $this->assertSame(['Locked'], $this->getResultsNames($form));
        $this->assertSame(1, $this->getSubmissionCount($form));
    }

    public function testDeletedFileIsForgottenWhenAnotherFileOfTheSubmissionCannotBeDeleted(): void
    {
        $fields   = $this->getFieldsWithFileField();
        $fields[] = ['label' => 'Contract', 'type' => 'file', 'alias' => 'contract', 'properties' => ['allowed_file_size' => 1, 'allowed_file_extensions' => ['pdf']]];
        $form     = $this->createFormViaApi($this->getPayLoad(['fields' => $fields]));
        $deleted  = $this->createUploadedFile($form, 'report.pdf');
        $locked   = $this->createUploadedFile($form, 'locked.pdf', 'contract');
        $this->createSubmission($form, 'Partly deleted', '-31 days', null, ['document' => 'report.pdf', 'contract' => 'locked.pdf']);

        // A file uploader that can delete one of the two files only.
        $fileUploader = $this->createStub(FileUploader::class);
        $fileUploader->method('delete')->willReturnCallback(static function (string $path) use ($deleted): void {
            if (dirname($path) === dirname($deleted)) {
                unlink($path);
            }
        });
        $submissionRepository = self::getContainer()->get(SubmissionRepository::class);
        $subscriber           = new MaintenanceSubscriber(
            self::getContainer()->get(CoreParametersHelper::class),
            self::getContainer()->get(FormRepository::class),
            $submissionRepository,
            new SubmissionFileRemover($submissionRepository, self::getContainer()->get(FormUploader::class), $fileUploader, new NullLogger(), self::getContainer()->get(LockFactory::class), new Filesystem()),
            self::getContainer()->get(TranslatorInterface::class)
        );

        $this->em->clear();
        $subscriber->onDataCleanup(new MaintenanceEvent(365, false, false));

        $this->assertFileDoesNotExist($deleted);
        $this->assertNull($this->getStoredFileName($form, 'document'));
        $this->assertFileExists(dirname($locked).'/'.$this->getStoredFileName($form, 'contract'));
        $this->assertSame(['Partly deleted'], $this->getResultsNames($form));

        // A newer submission gets the name of the deleted file. The next run must not delete this file.
        (new Filesystem())->dumpFile($deleted, 'Newer personal data');
        $this->em->clear();
        $subscriber->onDataCleanup(new MaintenanceEvent(365, false, false));

        $this->assertFileExists($deleted);
        $this->assertSame(['Partly deleted'], $this->getResultsNames($form));
    }

    public function testFileUploadedUnderTheSameNameDuringTheCleanupIsKept(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $file = $this->createUploadedFile($form, 'report.pdf');
        $this->createSubmission($form, 'Old', '-31 days', null, ['document' => 'report.pdf']);

        // A newer submission uploads a file with the same name right after the cleanup deleted the old file.
        $fileUploader = $this->createStub(FileUploader::class);
        $fileUploader->method('delete')->willReturnCallback(static function (string $path) use ($file): void {
            unlink($path);
            (new Filesystem())->dumpFile($file, 'Newer personal data');
        });
        $submissionRepository = self::getContainer()->get(SubmissionRepository::class);
        $subscriber           = new MaintenanceSubscriber(
            self::getContainer()->get(CoreParametersHelper::class),
            self::getContainer()->get(FormRepository::class),
            $submissionRepository,
            new SubmissionFileRemover($submissionRepository, self::getContainer()->get(FormUploader::class), $fileUploader, new NullLogger(), self::getContainer()->get(LockFactory::class), new Filesystem()),
            self::getContainer()->get(TranslatorInterface::class)
        );

        $this->em->clear();
        $event = new MaintenanceEvent(365, false, false);
        $subscriber->onDataCleanup($event);

        $this->assertSame([$this->getStatLabel() => 1], $event->getStats());
        $this->assertSame([], $this->getResultsNames($form));
        $this->assertStringEqualsFile($file, 'Newer personal data');
        $this->assertSame(['report.pdf'], array_values(array_diff(scandir(dirname($file)), ['.', '..'])));
    }

    public function testClaimedFileIsDeletedLaterEvenIfItsNewNameWasNotStored(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $file = $this->createUploadedFile($form, 'report.pdf');
        $this->createSubmission($form, 'Old', '-31 days', null, ['document' => 'report.pdf']);

        // The first run cannot delete the file.
        $submissionRepository = self::getContainer()->get(SubmissionRepository::class);
        $subscriber           = new MaintenanceSubscriber(
            self::getContainer()->get(CoreParametersHelper::class),
            self::getContainer()->get(FormRepository::class),
            $submissionRepository,
            new SubmissionFileRemover($submissionRepository, self::getContainer()->get(FormUploader::class), $this->createStub(FileUploader::class), new NullLogger(), self::getContainer()->get(LockFactory::class), new Filesystem()),
            self::getContainer()->get(TranslatorInterface::class)
        );
        $this->em->clear();
        $subscriber->onDataCleanup(new MaintenanceEvent(365, false, false));
        $claimedFile = dirname($file).'/'.$this->getStoredFileName($form, 'document');
        $this->assertFileExists($claimedFile);

        // The new name was not stored, and a newer submission uploaded a file with the old name in the meantime.
        $table = $submissionRepository->getResultsTableName($form['id'], $form['alias']);
        $this->connection->executeStatement("UPDATE {$table} SET document = 'report.pdf'");
        (new Filesystem())->dumpFile($file, 'Newer personal data');

        $this->runCleanup();

        $this->assertFileDoesNotExist($claimedFile);
        $this->assertStringEqualsFile($file, 'Newer personal data');
        $this->assertSame([], $this->getResultsNames($form));
    }

    public function testSubmissionKeepsItsFileNameWhenTheFileCannotBeRenamed(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $file = $this->createUploadedFile($form, 'locked.pdf');
        $this->createSubmission($form, 'Locked', '-31 days', null, ['document' => 'locked.pdf']);

        $filesystem = $this->createStub(Filesystem::class);
        $filesystem->method('rename')->willThrowException(new IOException('The file cannot be renamed.'));
        $logger = $this->createMock(LoggerInterface::class);
        $loggedFileNames = [];
        $logger->expects($this->once())->method('error')->willReturnCallback(static function (string $message, array $context) use (&$loggedFileNames): void {
            $loggedFileNames[] = $context['fileName'];
        });
        $submissionRepository = self::getContainer()->get(SubmissionRepository::class);
        $subscriber           = new MaintenanceSubscriber(
            self::getContainer()->get(CoreParametersHelper::class),
            self::getContainer()->get(FormRepository::class),
            $submissionRepository,
            new SubmissionFileRemover(
                $submissionRepository,
                self::getContainer()->get(FormUploader::class),
                self::getContainer()->get(FileUploader::class),
                $logger,
                self::getContainer()->get(LockFactory::class),
                $filesystem
            ),
            self::getContainer()->get(TranslatorInterface::class)
        );

        $this->em->clear();
        $event = new MaintenanceEvent(365, false, false);
        $subscriber->onDataCleanup($event);

        $this->assertSame([$this->getStatLabel() => 0], $event->getStats());
        $this->assertSame(['locked.pdf'], $loggedFileNames);
        $this->assertFileExists($file);
        $this->assertSame('locked.pdf', $this->getStoredFileName($form, 'document'));
        $this->assertSame(['Locked'], $this->getResultsNames($form));
    }

    public function testSubmissionStoresTheNewFileNameBeforeTheFileIsDeleted(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $this->createUploadedFile($form, 'report.pdf');
        $this->createSubmission($form, 'Old', '-31 days', null, ['document' => 'report.pdf']);

        // If the run stops right after the file is deleted, the submission must not know the name "report.pdf" anymore.
        $storedFileNames = [];
        $fileUploader    = $this->createStub(FileUploader::class);
        $fileUploader->method('delete')->willReturnCallback(function (string $path) use ($form, &$storedFileNames): void {
            $storedFileNames[basename($path)] = $this->getStoredFileName($form, 'document');
            unlink($path);
        });
        $submissionRepository = self::getContainer()->get(SubmissionRepository::class);
        $subscriber           = new MaintenanceSubscriber(
            self::getContainer()->get(CoreParametersHelper::class),
            self::getContainer()->get(FormRepository::class),
            $submissionRepository,
            new SubmissionFileRemover($submissionRepository, self::getContainer()->get(FormUploader::class), $fileUploader, new NullLogger(), self::getContainer()->get(LockFactory::class), new Filesystem()),
            self::getContainer()->get(TranslatorInterface::class)
        );

        $this->em->clear();
        $subscriber->onDataCleanup(new MaintenanceEvent(365, false, false));

        $this->assertCount(1, $storedFileNames);
        $this->assertSame(array_keys($storedFileNames), array_values($storedFileNames), 'The submission must store the new name of the file before the file is deleted.');
        $this->assertNotSame('report.pdf', array_key_first($storedFileNames));
        $this->assertSame([], $this->getResultsNames($form));
    }

    public function testNameOfAMissingFileIsForgottenBeforeTheSubmissionIsDeleted(): void
    {
        $formData     = $this->createFormViaApi($this->getPayLoad(['fields' => $this->getFieldsWithFileField()]));
        $submissionId = $this->createSubmission($formData, 'Old', '-31 days', null, ['document' => 'missing.pdf']);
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

        $this->assertNull($this->getStoredFileName($formData, 'document'), 'A newer upload can get the name of the missing file, so the submission must not know it anymore.');
        $this->assertSame(['Old'], $this->getResultsNames($formData));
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
        $table      = MAUTIC_TABLE_PREFIX.'form_submissions';
        $submitted  = (new \DateTime('-31 days', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $batchLimit = 1000;
        $rows       = array_fill(0, $batchLimit + 5, sprintf("(%d, '%s', 'https://example.com/form')", $form['id'], $submitted));
        $this->connection->executeStatement("INSERT INTO {$table} (form_id, date_submitted, referer) VALUES ".implode(', ', $rows));
        $this->connection->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX.'forms SET submission_count = ? WHERE id = ?', [$batchLimit + 5, $form['id']]);
        $keptSubmissionId = $this->createSubmission($form, 'New', '-1 day');

        $commandTester = $this->runCleanup();

        $this->assertSame($batchLimit + 5, $this->getStat($commandTester->getDisplay()));
        $this->assertSame([$keptSubmissionId], $this->getSubmissionIds());
        $this->assertSame(1, $this->getSubmissionCount($form));
    }

    public function testTheDeletedSubmissionsAreWrittenToTheAuditLog(): void
    {
        $form = $this->createFormViaApi($this->getPayLoad());
        $this->createSubmission($form, 'Old', '-31 days');

        $this->runCleanup();

        $details = $this->connection->fetchOne(
            'SELECT details FROM '.MAUTIC_TABLE_PREFIX."audit_log WHERE bundle = 'core' AND object = 'maintenance' AND action = 'cleanup' ORDER BY id DESC LIMIT 1"
        );
        $this->assertIsString($details);
        $this->assertSame(1, Serializer::decode($details)['stats'][$this->getStatLabel()] ?? null);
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
            ['label' => 'Document', 'type' => 'file', 'alias' => 'document', 'properties' => ['allowed_file_size' => 1, 'allowed_file_extensions' => ['pdf']]],
            ['label' => 'Submit', 'type' => 'button'],
        ];
    }

    /**
     * @param array<string, mixed> $form
     */
    private function createUploadedFile(array $form, string $fileName, string $fieldAlias = 'document'): string
    {
        $fieldIds = array_column($form['fields'], 'id', 'alias');
        $field    = $this->em->find(Field::class, $fieldIds[$fieldAlias]);
        $this->assertInstanceOf(Field::class, $field);

        $filePath = self::getContainer()->get(FormUploader::class)->getCompleteFilePath($field, $fileName);
        (new Filesystem())->dumpFile($filePath, 'Personal data');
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
        $table = self::getContainer()->get(SubmissionRepository::class)->getResultsTableName($form['id'], $form['alias']);

        return $this->connection->fetchOne("SELECT {$fieldAlias} FROM {$table} ORDER BY submission_id LIMIT 1") ?: null;
    }

    /**
     * @param array<string, mixed> $form
     *
     * @return string[]
     */
    private function getResultsNames(array $form): array
    {
        $table = self::getContainer()->get(SubmissionRepository::class)->getResultsTableName($form['id'], $form['alias']);

        return $this->connection->fetchFirstColumn("SELECT name FROM {$table} ORDER BY submission_id");
    }
}
