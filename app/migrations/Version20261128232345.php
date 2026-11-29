<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;

final class Version20261128232345 extends PreUpAssertionMigration
{
    protected const TABLE_NAME = 'leads';

    protected function preUpAssertions(): void
    {
        $this->skipAssertion(
            fn (Schema $schema): bool => !$this->hasSearchIndexToReplace($schema->getTable($this->getPrefixedTableName())),
            "Table {$this->getPrefixedTableName()} has no {$this->getSearchIndexName()} index to replace with {$this->getIndexName()}"
        );
    }

    public function up(Schema $schema): void
    {
        $query = $schema->getTable($this->getPrefixedTableName())->hasIndex($this->getIndexName())
            ? "ALTER TABLE {$this->getPrefixedTableName()} DROP INDEX {$this->getSearchIndexName()}"
            : "ALTER TABLE {$this->getPrefixedTableName()} RENAME INDEX {$this->getSearchIndexName()} TO {$this->getIndexName()}";

        $this->addSql($query);
        $this->addSql("UPDATE {$this->prefix}lead_fields SET is_index = 0 WHERE object = 'lead' AND alias = 'last_active'");
    }

    /**
     * Tells whether the table has a search index on last_active that the index of the Lead entity can replace.
     *
     * @param Table $table the contacts table
     *
     * @return bool true when the search index is a plain index on last_active alone, and the entity's index is missing or the same
     */
    private function hasSearchIndexToReplace(Table $table): bool
    {
        if (!$this->isPlainLastActiveIndex($table, $this->getSearchIndexName())) {
            return false;
        }

        return !$table->hasIndex($this->getIndexName()) || $this->isPlainLastActiveIndex($table, $this->getIndexName());
    }

    /**
     * Tells whether an index of the table is a plain index on last_active alone.
     *
     * @param Table  $table     the contacts table
     * @param string $indexName the prefixed index name
     *
     * @return bool true when the index exists, is not unique and covers only last_active
     */
    private function isPlainLastActiveIndex(Table $table, string $indexName): bool
    {
        if (!$table->hasIndex($indexName)) {
            return false;
        }

        $index = $table->getIndex($indexName);

        return !$index->isUnique() && ['last_active'] === array_map(strtolower(...), $index->getColumns());
    }

    /**
     * Returns the name of the last_active index of the Lead entity.
     *
     * @return string the prefixed index name
     */
    private function getIndexName(): string
    {
        return "{$this->prefix}last_active";
    }

    /**
     * Returns the name that installs up to 4.2 gave the search index on last_active.
     *
     * @return string the prefixed index name
     */
    private function getSearchIndexName(): string
    {
        return "{$this->prefix}last_active_search";
    }
}
