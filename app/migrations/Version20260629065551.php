<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;
use Mautic\LeadBundle\Field\Helper\IndexHelper;

final class Version20260629065551 extends PreUpAssertionMigration
{
    protected function preUpAssertions(): void
    {
        $this->skipAssertion(function (Schema $schema): bool {
            $table = $schema->getTable($this->getTableName());

            if ($table->hasIndex($this->getIndexName())) {
                return true;
            }

            return count($table->getIndexes()) >= IndexHelper::MAX_COUNT_ALLOWED && !$this->hasSearchIndex($table);
        }, sprintf('Index %s cannot be created because the %s table has hit the index limit or the index already exists', $this->getIndexName(), $this->getTableName()));

        $this->skipAssertion(
            fn (Schema $schema): bool => !$this->isIndexFlagOn() || !$this->willHaveOnlyTheEntityIndex($schema->getTable($this->getTableName())),
            sprintf('The last_active field in %slead_fields needs no is_index change', $this->prefix)
        );
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable($this->getTableName());

        if (!$table->hasIndex($this->getIndexName()) && $this->hasSearchIndex($table)) {
            $this->addSql(sprintf('ALTER TABLE %s RENAME INDEX %s TO %s', $this->getTableName(), $this->getSearchIndexName(), $this->getIndexName()));
        } elseif (!$table->hasIndex($this->getIndexName())) {
            $this->addSql(sprintf('ALTER TABLE %s ADD INDEX %s (last_active)', $this->getTableName(), $this->getIndexName()));
        }

        if ($this->isIndexFlagOn() && $this->willHaveOnlyTheEntityIndex($table)) {
            $this->addSql(sprintf("UPDATE %slead_fields SET is_index = 0 WHERE object = 'lead' AND alias = 'last_active'", $this->prefix));
        }
    }

    /**
     * Tells whether the table has the search index that installs up to 4.2 built on last_active.
     *
     * @param Table $table the contacts table
     *
     * @return bool true when the search index exists and is a plain index on last_active alone
     */
    private function hasSearchIndex(Table $table): bool
    {
        return $this->isPlainLastActiveIndex($table, $this->getSearchIndexName());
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

    private function getTableName(): string
    {
        return "{$this->prefix}leads";
    }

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

    /**
     * Tells whether last_active will have the entity's index and no search index once this migration has run.
     *
     * @param Table $table the contacts table before the migration
     *
     * @return bool true when the migration renames the search index, adds the index where there is no search index, or finds the index alone
     */
    private function willHaveOnlyTheEntityIndex(Table $table): bool
    {
        if ($table->hasIndex($this->getIndexName())) {
            return $this->isPlainLastActiveIndex($table, $this->getIndexName()) && !$table->hasIndex($this->getSearchIndexName());
        }

        if ($this->hasSearchIndex($table)) {
            return true;
        }

        return !$table->hasIndex($this->getSearchIndexName()) && count($table->getIndexes()) < IndexHelper::MAX_COUNT_ALLOWED;
    }

    /**
     * Tells whether the last_active field has is_index = 1, which makes Mautic build the search index again.
     *
     * @return bool true when the flag is on
     */
    private function isIndexFlagOn(): bool
    {
        return (bool) $this->connection->fetchOne(sprintf("SELECT is_index FROM %slead_fields WHERE object = 'lead' AND alias = 'last_active'", $this->prefix));
    }
}
