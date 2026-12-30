<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\Model;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\DriverManager;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Traits\LoggerTrait;
use Mautic\FormBundle\Entity\Field;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Model\FormModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\TerminableInterface;

final class FormDeletionFunctionalTest extends MauticMysqlTestCase
{
    use LoggerTrait;

    protected $useCleanupRollback = false;

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideWaysToDelete(): iterable
    {
        yield 'one form' => [false];
        yield 'several forms' => [true];
    }

    /**
     * A second connection reads the results table in an open transaction, so the database does not let it be dropped. In a batch that is the first form, and the second one is still deleted with its table.
     */
    #[DataProvider('provideWaysToDelete')]
    public function testFormIsDeletedWhenItsResultsTableCannotBeDropped(bool $isBatch): void
    {
        $form              = $this->createForm();
        $formId            = (int) $form->getId();
        $resultsTable      = $this->getResultsTable($form);
        $otherForms        = $isBatch ? [$this->createForm()] : [];
        $formIds           = array_map(static fn (Form $formToDelete): int => (int) $formToDelete->getId(), [$form, ...$otherForms]);
        $otherResultTables = array_map($this->getResultsTable(...), $otherForms);
        $this->assertSame($otherResultTables, array_filter($otherResultTables, $this->isTableInDatabase(...)));
        $otherConnection = DriverManager::getConnection($this->connection->getParams());
        $otherConnection->beginTransaction();
        $otherConnection->fetchAllAssociative('SELECT * FROM '.$resultsTable);
        $this->connection->executeStatement('SET SESSION lock_wait_timeout = 1');

        try {
            $this->deleteForms([$form, ...$otherForms], $isBatch);
        } finally {
            $this->connection->executeStatement('SET SESSION lock_wait_timeout = DEFAULT');
            $otherConnection->rollBack();
        }

        $this->assertSame([], $otherConnection->fetchFirstColumn(sprintf('SELECT id FROM %s WHERE id IN (?)', $this->getFormTable()), [$formIds], [ArrayParameterType::INTEGER]), 'the forms are deleted for every connection');
        $this->assertTrue($this->isTableInDatabase($resultsTable));
        $this->assertSame([], array_filter($otherResultTables, $this->isTableInDatabase(...)));
        $this->assertTrue($this->testHandler->hasErrorThatContains(sprintf('Could not drop the results table of the deleted form %d: ', $formId)));
        $otherConnection->close();
    }

    #[DataProvider('provideWaysToDelete')]
    public function testRollbackRestoresTheFormAndTheOtherChanges(bool $isBatch): void
    {
        $form         = $this->createForm();
        $formId       = $form->getId();
        $resultsTable = $this->getResultsTable($form);
        $otherFormId  = $this->createForm()->getId();

        $this->connection->beginTransaction();
        $this->connection->update($this->getFormTable(), ['name' => 'Changed'], ['id' => $otherFormId]);
        $this->deleteForms([$form], $isBatch);
        $this->connection->rollBack();
        $this->endRequest();

        $this->assertSame(
            ['Contact us', 'Contact us'],
            $this->connection->fetchFirstColumn(sprintf('SELECT name FROM %s WHERE id IN (?, ?)', $this->getFormTable()), [$formId, $otherFormId])
        );
        $this->assertTrue($this->isTableInDatabase($resultsTable));
    }

    #[DataProvider('provideWaysToDelete')]
    public function testResultsTableIsDroppedOnceTheTransactionIsCommitted(bool $isBatch): void
    {
        $form         = $this->createForm();
        $resultsTable = $this->getResultsTable($form);

        $this->connection->beginTransaction();
        $this->deleteForms([$form], $isBatch);
        $this->assertTrue($this->isTableInDatabase($resultsTable));
        $this->connection->commit();
        $this->endRequest();

        $this->assertFalse($this->isTableInDatabase($resultsTable));
    }

    public function testListenersOfSeveralDeletionsAreAddedOnceAndRemovedAtTheEnd(): void
    {
        $forms             = [$this->createForm(), $this->createForm()];
        $numberOfListeners = $this->countListeners();

        $this->connection->beginTransaction();
        $this->deleteForms($forms, false);
        $this->assertSame([$numberOfListeners[0] + 1, $numberOfListeners[1] + 1], $this->countListeners());
        $this->connection->commit();
        $this->endRequest();

        $this->assertSame($numberOfListeners, $this->countListeners());
    }

    /**
     * @return int[] the numbers of listeners for the end of a request and of a command
     */
    private function countListeners(): array
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);

        return [count($dispatcher->getListeners(KernelEvents::TERMINATE)), count($dispatcher->getListeners(ConsoleEvents::TERMINATE))];
    }

    private function endRequest(): void
    {
        $this->assertInstanceOf(TerminableInterface::class, self::$kernel);
        self::$kernel->terminate(new Request(), new Response());
    }

    /**
     * @param Form[] $forms
     */
    private function deleteForms(array $forms, bool $isBatch): void
    {
        $formModel = self::getContainer()->get(FormModel::class);
        if ($isBatch) {
            $formModel->deleteEntities(array_map(static fn (Form $form): ?int => $form->getId(), $forms));

            return;
        }

        foreach ($forms as $form) {
            $formModel->deleteEntity($form);
        }
    }

    private function isTableInDatabase(string $table): bool
    {
        return $this->connection->createSchemaManager()->tablesExist([$table]);
    }

    private function getFormTable(): string
    {
        return $this->em->getClassMetadata(Form::class)->getTableName();
    }

    private function getResultsTable(Form $form): string
    {
        return MAUTIC_TABLE_PREFIX.'form_results_'.$form->getId().'_'.$form->getAlias();
    }

    private function createForm(): Form
    {
        $field = new Field();
        $field->setLabel('Email');
        $field->setAlias('email');
        $field->setType('email');

        $form = new Form();
        $form->setName('Contact us');
        $form->setAlias('contact_us');
        $form->addField('email', $field);
        $field->setForm($form);
        self::getContainer()->get(FormModel::class)->saveEntity($form);

        return $form;
    }
}
