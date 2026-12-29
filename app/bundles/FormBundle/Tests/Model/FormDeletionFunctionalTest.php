<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\Model;

use Doctrine\DBAL\DriverManager;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Traits\LoggerTrait;
use Mautic\FormBundle\Entity\Field;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Model\FormModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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
     * A second connection reads the results table in an open transaction, so the database does not let it be dropped.
     */
    #[DataProvider('provideWaysToDelete')]
    public function testFormIsDeletedWhenItsResultsTableCannotBeDropped(bool $isBatch): void
    {
        $form            = $this->createForm();
        $formId          = (int) $form->getId();
        $resultsTable    = $this->getResultsTable($form);
        $otherConnection = DriverManager::getConnection($this->connection->getParams());
        $otherConnection->beginTransaction();
        $otherConnection->fetchAllAssociative('SELECT * FROM '.$resultsTable);
        $this->connection->executeStatement('SET SESSION lock_wait_timeout = 1');

        try {
            $this->deleteForm($form, $isBatch);
        } finally {
            $this->connection->executeStatement('SET SESSION lock_wait_timeout = DEFAULT');
            $otherConnection->rollBack();
        }

        $this->assertFalse($otherConnection->fetchOne('SELECT id FROM '.MAUTIC_TABLE_PREFIX.'forms WHERE id = ?', [$formId]), 'the form is deleted for every connection');
        $this->assertTrue($this->isTableInDatabase($resultsTable));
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
        $this->connection->update(MAUTIC_TABLE_PREFIX.'forms', ['name' => 'Changed'], ['id' => $otherFormId]);
        $this->deleteForm($form, $isBatch);
        $this->connection->rollBack();
        $this->endRequest();

        $this->assertSame(
            ['Contact us', 'Contact us'],
            $this->connection->fetchFirstColumn('SELECT name FROM '.MAUTIC_TABLE_PREFIX.'forms WHERE id IN (?, ?)', [$formId, $otherFormId])
        );
        $this->assertTrue($this->isTableInDatabase($resultsTable));
    }

    #[DataProvider('provideWaysToDelete')]
    public function testResultsTableIsDroppedOnceTheTransactionIsCommitted(bool $isBatch): void
    {
        $form         = $this->createForm();
        $resultsTable = $this->getResultsTable($form);

        $this->connection->beginTransaction();
        $this->deleteForm($form, $isBatch);
        $this->assertTrue($this->isTableInDatabase($resultsTable));
        $this->connection->commit();
        $this->endRequest();

        $this->assertFalse($this->isTableInDatabase($resultsTable));
    }

    private function endRequest(): void
    {
        $this->assertInstanceOf(TerminableInterface::class, self::$kernel);
        self::$kernel->terminate(new Request(), new Response());
    }

    private function deleteForm(Form $form, bool $isBatch): void
    {
        $formModel = self::getContainer()->get(FormModel::class);

        $isBatch ? $formModel->deleteEntities([$form->getId()]) : $formModel->deleteEntity($form);
    }

    private function isTableInDatabase(string $table): bool
    {
        return $this->connection->createSchemaManager()->tablesExist([$table]);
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
