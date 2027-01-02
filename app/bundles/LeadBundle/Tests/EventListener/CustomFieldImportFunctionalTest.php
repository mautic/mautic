<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\EventListener;

use Mautic\CoreBundle\Event\EntityImportEvent;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Model\LeadModel;
use Ramsey\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class CustomFieldImportFunctionalTest extends MauticMysqlTestCase
{
    /**
     * A new field adds a column, which ends the transaction.
     */
    protected $useCleanupRollback = false;

    /**
     * Checks that a field that got a new alias in its first import keeps it in the next ones, with the values of the contacts.
     */
    public function testLaterImportsKeepTheAlias(): void
    {
        $this->dropColumnsOfEarlierRuns();

        $field = new LeadField();
        $field->setLabel('Shoe size');
        $field->setAlias('shoe_size');
        $field->setType('text');
        $field->setObject('lead');
        self::getContainer()->get(FieldModel::class)->saveEntity($field);

        $fieldData = [
            'id'            => 1000,
            'uuid'          => Uuid::uuid4()->toString(),
            'is_published'  => true,
            'label'         => 'Shoe size',
            'alias'         => 'shoe_size',
            'type'          => 'text',
            'field_group'   => 'core',
            'object'        => 'lead',
            'default_value' => null,
            'properties'    => [],
        ];
        $importedField = $this->importField($fieldData);
        $this->assertSame('shoe_size_1', $importedField->getAlias());
        $this->assertSame('Shoe size (shoe_size_1)', $importedField->getLabel());

        $contactModel = self::getContainer()->get(LeadModel::class);
        $contact      = new Lead();
        $contactModel->setFieldValues($contact, ['shoe_size' => 'Own value', 'shoe_size_1' => 'Imported value']);
        $contactModel->saveEntity($contact);

        $laterImports = [
            ['Shoe size', '40', 'Shoe size (shoe_size_1)'],
            ['Size of the shoes', '41', 'Size of the shoes'],
            ['Size of the shoes', '42', 'Size of the shoes'],
        ];
        foreach ($laterImports as [$label, $defaultValue, $expectedLabel]) {
            $importedField = $this->importField(['label' => $label, 'default_value' => $defaultValue] + $fieldData);
            $this->assertSame('shoe_size_1', $importedField->getAlias());
            $this->assertSame($expectedLabel, $importedField->getLabel());
            $this->assertSame($defaultValue, $importedField->getDefaultValue());
        }

        $savedContact = $contactModel->getEntity($contact->getId());
        $this->assertInstanceOf(Lead::class, $savedContact);
        $this->assertSame('Own value', $savedContact->getFieldValue('shoe_size'));
        $this->assertSame('Imported value', $savedContact->getFieldValue('shoe_size_1'));
    }

    /**
     * Drops the columns of this test's fields. The cleanup removes the fields, but not their columns.
     */
    private function dropColumnsOfEarlierRuns(): void
    {
        $table   = MAUTIC_TABLE_PREFIX.'leads';
        $columns = $this->connection->fetchFirstColumn("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME LIKE 'shoe\\_size%'", [$table]);
        foreach ($columns as $column) {
            $this->connection->executeStatement("ALTER TABLE {$table} DROP COLUMN {$column}");
        }
    }

    /**
     * Imports a contact field and returns it as it is saved.
     *
     * @param array<string, mixed> $fieldData the exported field
     */
    private function importField(array $fieldData): LeadField
    {
        $event = new EntityImportEvent(LeadField::ENTITY_NAME, [$fieldData], null);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch($event);
        $this->em->clear();

        $field = $this->em->getRepository(LeadField::class)->findOneBy(['uuid' => $fieldData['uuid']]);
        $this->assertInstanceOf(LeadField::class, $field);

        return $field;
    }
}
