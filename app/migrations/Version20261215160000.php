<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;
use Mautic\LeadBundle\Entity\LeadList;

final class Version20261215160000 extends PreUpAssertionMigration
{
    protected const string TABLE_NAME = LeadList::TABLE_NAME;

    private const string INTERVAL_COLUMN = 'rebuild_interval_minutes';

    private const string START_DATE_COLUMN = 'last_rebuild_start_date';

    protected function preUpAssertions(): void
    {
        foreach ([self::INTERVAL_COLUMN, self::START_DATE_COLUMN] as $column) {
            $this->skipAssertion(
                fn (Schema $schema): bool => $schema->getTable($this->getPrefixedTableName())->hasColumn($column),
                "Table {$this->getPrefixedTableName()} already has the '{$column}' column"
            );
        }
    }

    public function up(Schema $schema): void
    {
        $tableName = $this->getPrefixedTableName();
        $table     = $schema->getTable($tableName);

        if (!$table->hasColumn(self::INTERVAL_COLUMN)) {
            $this->addSql("ALTER TABLE {$tableName} ADD ".self::INTERVAL_COLUMN.' SMALLINT UNSIGNED DEFAULT NULL');
        }

        if (!$table->hasColumn(self::START_DATE_COLUMN)) {
            $this->addSql("ALTER TABLE {$tableName} ADD ".self::START_DATE_COLUMN.' DATETIME DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable($this->getPrefixedTableName());

        foreach ([self::INTERVAL_COLUMN, self::START_DATE_COLUMN] as $column) {
            if ($table->hasColumn($column)) {
                $table->dropColumn($column);
            }
        }
    }
}
