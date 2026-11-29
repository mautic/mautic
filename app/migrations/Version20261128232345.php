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

        $this->skipAssertion(
            fn (Schema $schema): bool => !$this->isIndexFlagOn() || !$this->willHaveOnlyTheEntityIndex($schema->getTable($this->getPrefixedTableName())),
            "The last_active field in {$this->prefix}lead_fields needs no is_index change"
        );
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable($this->getPrefixedTableName());

        if ($this->hasSearchIndexToReplace($table)) {
            $query = $table->hasIndex($this->getIndexName())
                ? "ALTER TABLE {$this->getPrefixedTableName()} DROP INDEX {$this->getSearchIndexName()}"
                : "ALTER TABLE {$this->getPrefixedTableName()} RENAME INDEX {$this->getSearchIndexName()} TO {$this->getIndexName()}";

            $this->addSql($query);
        }

        if ($this->isIndexFlagOn() && $this->willHaveOnlyTheEntityIndex($table)) {
            $this->addSql("UPDATE {$this->prefix}lead_fields SET is_index = 0 WHERE object = 'lead' AND alias = 'last_active'");
        }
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
     * Tells whether last_active will have the entity's index and no search index once this migration has run.
     *
     * @param Table $table the contacts table before the migration
     *
     * @return bool true when the migration replaces the search index, or finds the entity's index alone
     */
    private function willHaveOnlyTheEntityIndex(Table $table): bool
    {
        if ($this->hasSearchIndexToReplace($table)) {
            return true;
        }

        return $this->isPlainLastActiveIndex($table, $this->getIndexName()) && !$table->hasIndex($this->getSearchIndexName());
    }

    /**
     * Tells whether the last_active field has is_index = 1, which makes Mautic build the search index again.
     *
     * @return bool true when the flag is on
     */
    private function isIndexFlagOn(): bool
    {
        return (bool) $this->connection->fetchOne("SELECT is_index FROM {$this->prefix}lead_fields WHERE object = 'lead' AND alias = 'last_active'");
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
