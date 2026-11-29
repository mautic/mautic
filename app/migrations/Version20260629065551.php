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
    }

    public function up(Schema $schema): void
    {
        if ($this->hasSearchIndex($schema->getTable($this->getTableName()))) {
            $this->addSql(sprintf('ALTER TABLE %s RENAME INDEX %s TO %s', $this->getTableName(), $this->getSearchIndexName(), $this->getIndexName()));
            $this->addSql(sprintf("UPDATE %slead_fields SET is_index = 0 WHERE object = 'lead' AND alias = 'last_active'", $this->prefix));

            return;
        }

        $query = sprintf(
            'ALTER TABLE %s ADD INDEX %s (last_active)',
            $this->getTableName(),
            $this->getIndexName()
        );

        $this->addSql($query);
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
}
