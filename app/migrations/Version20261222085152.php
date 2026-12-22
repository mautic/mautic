<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;
use Mautic\EmailBundle\Entity\Email;

final class Version20261222085152 extends PreUpAssertionMigration
{
    private const string COLUMN_NAME = 'archived_at';

    private const string INDEX_NAME = 'email_archived_at';

    protected function preUpAssertions(): void
    {
        $this->skipAssertion(
            fn (Schema $schema): bool => $schema->getTable($this->getPrefixedTableName(Email::TABLE_NAME))->hasColumn(self::COLUMN_NAME),
            sprintf('Column %s.%s already exists', Email::TABLE_NAME, self::COLUMN_NAME)
        );

        $this->skipAssertion(
            fn (Schema $schema): bool => $schema->getTable($this->getPrefixedTableName(Email::TABLE_NAME))->hasIndex($this->getIndexName()),
            sprintf('Index %s already exists', $this->getIndexName())
        );
    }

    public function getDescription(): string
    {
        return 'Add a nullable email archive timestamp and an index for archived email listings';
    }

    public function up(Schema $schema): void
    {
        $tableName = $this->getPrefixedTableName(Email::TABLE_NAME);
        $table     = $schema->getTable($tableName);

        if (!$table->hasColumn(self::COLUMN_NAME)) {
            // Doctrine's schema API does not express MySQL column placement.
            $this->addSql("ALTER TABLE {$tableName} ADD COLUMN ".self::COLUMN_NAME.' DATETIME DEFAULT NULL AFTER checked_out_by_user');
        }

        // Archived listings can use this index when archived rows are a small subset.
        if (!$table->hasIndex($this->getIndexName())) {
            $this->addSql("CREATE INDEX {$this->getIndexName()} ON {$tableName} (".self::COLUMN_NAME.')');
        }
    }

    public function down(Schema $schema): void
    {
        $tableName = $this->getPrefixedTableName(Email::TABLE_NAME);
        $table     = $schema->getTable($tableName);

        if ($table->hasIndex($this->getIndexName())) {
            $this->addSql("ALTER TABLE {$tableName} DROP INDEX {$this->getIndexName()}");
        }

        if ($table->hasColumn(self::COLUMN_NAME)) {
            $this->addSql("ALTER TABLE {$tableName} DROP COLUMN ".self::COLUMN_NAME);
        }
    }

    private function getIndexName(): string
    {
        return $this->prefix.self::INDEX_NAME;
    }
}
