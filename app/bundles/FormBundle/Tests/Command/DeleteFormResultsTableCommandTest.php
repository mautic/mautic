<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\Command;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\FormBundle\Command\DeleteOrphanFormResultsTableCommand;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\FormRepository;
use Mautic\FormBundle\Entity\Submission;
use Mautic\FormBundle\Entity\SubmissionRepository;
use Mautic\FormBundle\Tests\FormTestHelperTrait;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\Translation\TranslatorInterface;

final class DeleteFormResultsTableCommandTest extends MauticMysqlTestCase
{
    use FormTestHelperTrait;

    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        parent::setUp();

        // In case any form results table exists whose form is deleted in previous test cases
        $this->deleteAllFormResultsTable();
    }

    protected function beforeTearDown(): void
    {
        $this->deleteAllFormResultsTable();
    }

    public function testResultsTableAreDeletedIfFormsAreRemovedFromTable(): void
    {
        /** @var SubmissionRepository $submissionRepository */
        $submissionRepository = $this->em->getRepository(Submission::class);

        /** @var FormRepository $formRepository */
        $formRepository = $this->em->getRepository(Form::class);

        $deletedForms = 20;

        for ($i = 0; $i < $deletedForms; ++$i) {
            $payload = $this->getPayLoad();

            $form = $this->createFormViaApi($payload);

            $this->submitForm($form);

            $deleteForm = $formRepository->findOneBy(['id' => $form['id']]);
            $formRepository->deleteEntity($deleteForm);

            $deletedForm = $formRepository->findBy(['id' => $form['id']]);

            $this->assertCount(0, $deletedForm);

            $submissions = $submissionRepository->findBy(['form' => $form['id']]);

            $this->assertCount(0, $submissions);
        }

        $kernel      = self::$kernel;
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $command = $application->find('mautic:forms:delete-results-table');

        $commandTester = new CommandTester($command);
        $this->em->clear();

        $commandTester->execute([]);

        $this->assertSame(0, $commandTester->getStatusCode());
        $outputMessage = $commandTester->getDisplay();
        $message       = "Dropped {$deletedForms} form results table whose forms have been deleted";

        $this->assertStringContainsString($message, $outputMessage);
    }

    public function testNoTableIsDroppedWhenTheFormsCannotBeRead(): void
    {
        $tableName      = $this->createFormWithResultsTable();
        $formRepository = $this->createPartialMock(FormRepository::class, ['getValidFormResultsTable']);
        $formRepository->method('getValidFormResultsTable')->willThrowException(new \RuntimeException('The forms cannot be read.'));

        $errorMessage = null;
        try {
            $this->executeCommand($formRepository);
        } catch (\RuntimeException $exception) {
            $errorMessage = $exception->getMessage();
        }

        $this->assertTableExists($tableName);
        $this->assertSame('The forms cannot be read.', $errorMessage);
    }

    /**
     * Another Mautic in the same database has its own table prefix, and its form IDs can be missing in this one. A copy of a table can have the ID later in its name.
     */
    public function testOnlyTablesOfDeletedFormsAreDropped(): void
    {
        $tableName              = $this->createFormWithResultsTable();
        $tableNameOfDeletedForm = $this->getFormRepository()->getResultsTableName(999999, 'deleted');
        $archiveTableName       = MAUTIC_TABLE_PREFIX.'form_results_archive_'.$tableNameOfDeletedForm;
        $tableNamesToKeep       = [$tableName, $tableName.'_copy', 'other_'.$tableName, 'other_'.$tableNameOfDeletedForm, $archiveTableName];
        foreach ([$tableNameOfDeletedForm, ...array_slice($tableNamesToKeep, 1)] as $newTableName) {
            $this->connection->executeStatement("CREATE TABLE {$newTableName} LIKE {$tableName}");
        }

        $this->executeCommand($this->getFormRepository());

        array_map($this->assertTableExists(...), $tableNamesToKeep);
        $this->assertFalse($this->connection->createSchemaManager()->tablesExist([$tableNameOfDeletedForm]), 'The table of a deleted form is dropped.');
    }

    public function testTableOfFormCreatedDuringTheRunIsNotDropped(): void
    {
        $tableName      = null;
        $formRepository = $this->createPartialMock(FormRepository::class, ['getValidFormResultsTable']);
        $formRepository->method('getValidFormResultsTable')->willReturnCallback(function () use (&$tableName): array {
            $tableNamesOfForms = $this->getFormRepository()->getValidFormResultsTable();
            $tableName         = $this->createFormWithResultsTable();

            return $tableNamesOfForms;
        });

        $this->executeCommand($formRepository);

        $this->assertNotNull($tableName);
        $this->assertTableExists($tableName);
    }

    private function getFormRepository(): FormRepository
    {
        return self::getContainer()->get(FormRepository::class);
    }

    /**
     * Creates a form and returns the name of its results table.
     */
    private function createFormWithResultsTable(): string
    {
        $form = $this->createFormViaApi($this->getPayLoad());

        return $this->getFormRepository()->getResultsTableName($form['id'], $form['alias']);
    }

    private function executeCommand(FormRepository $formRepository): void
    {
        $command = new DeleteOrphanFormResultsTableCommand(
            $this->em,
            new NullLogger(),
            self::getContainer()->get(TranslatorInterface::class),
            $formRepository,
            self::getContainer()->get(SubmissionRepository::class),
        );

        (new CommandTester($command))->execute([]);
    }

    private function assertTableExists(string $tableName): void
    {
        $this->assertTrue($this->connection->createSchemaManager()->tablesExist([$tableName]), "The table {$tableName} is dropped.");
    }
}
