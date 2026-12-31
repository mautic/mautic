<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Field\Helper\IndexHelper;

final class Version20260915000000 extends PreUpAssertionMigration
{
    protected const TABLE_NAME = Lead::TABLE_NAME;

    protected function preUpAssertions(): void
    {
        $this->skipAssertion(
            fn (Schema $schema): bool => count($schema->getTable($this->getPrefixedTableName())->getIndexes()) >= IndexHelper::MAX_COUNT_ALLOWED
                || $this->hasEmailFirstIndex(),
            'A usable e-mail lookup index already exists or the table has reached its index limit'
        );
    }

    public function up(Schema $schema): void
    {
        // Never replace an unrelated, invisible or otherwise unusable index with this name.
        $this->abortIf(
            $schema->getTable($this->getPrefixedTableName())->hasIndex($this->getIndexName()),
            'The e-mail lookup index name is already in use by an unusable index'
        );
        $this->addSql(sprintf(
            'CREATE INDEX %s ON %s (email)',
            $this->connection->quoteIdentifier($this->getIndexName()),
            $this->connection->quoteIdentifier($this->getPrefixedTableName())
        ));
    }

    public function down(Schema $schema): void
    {
        // The name alone cannot prove whether this migration or an operator created the index.
        $this->throwIrreversibleMigrationException('E-mail lookup indexes are retained because their ownership cannot be inferred safely.');
    }

    private function hasEmailFirstIndex(): bool
    {
        // DBAL does not expose MySQL invisible / MariaDB ignored index state consistently.
        $indexes = $this->connection->fetchAllAssociative('SHOW INDEXES FROM '.$this->connection->quoteIdentifier($this->getPrefixedTableName()));
        $dynamic = array_map(strtolower(...), [$this->prefix.'email_search', $this->prefix.'unique_identifier_search']);
        foreach ($indexes as $index) {
            $index = array_change_key_case($index, CASE_LOWER);
            if (in_array(strtolower($index['key_name']), $dynamic, true)
                || 1 !== (int) $index['seq_in_index']
                || 'email' !== strtolower($index['column_name'] ?? '')
                || 'BTREE' !== strtoupper($index['index_type'])
                || (isset($index['visible']) && 'YES' !== strtoupper($index['visible']))
                || (isset($index['ignored']) && 'NO' !== strtoupper($index['ignored']))) {
                continue;
            }

            return true;
        }

        return false;
    }

    private function getIndexName(): string
    {
        return $this->prefix.'lead_email_lookup';
    }
}
