<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;

final class Version20261222120000 extends PreUpAssertionMigration
{
    /**
     * @var array<string, list<string>>
     */
    private const INDEXES = [
        'stat_email_id_date_read'   => ['email_id', 'date_read', 'is_read', 'list_id'],
        'stat_email_id_failed_sent' => ['email_id', 'is_failed', 'date_sent', 'list_id'],
    ];

    private const REPLACED_INDEX       = 'stat_email_failed_search';
    private const REPLACED_OLD_COLUMNS = ['is_failed'];
    private const REPLACED_NEW_COLUMNS = ['is_failed', 'date_sent'];

    protected function preUpAssertions(): void
    {
        foreach (self::INDEXES as $name => $columns) {
            $indexName = $this->getIndexName($name);

            $this->skipAssertion(
                fn (Schema $schema): bool => $this->hasIndexWithColumns($schema, $indexName, $columns),
                sprintf('Index %s (%s) already exists', $indexName, implode(', ', $columns))
            );
        }

        $replacedName = $this->getIndexName(self::REPLACED_INDEX);
        $this->skipAssertion(
            fn (Schema $schema): bool => $this->hasIndexWithColumns(
                $schema,
                $replacedName,
                self::REPLACED_NEW_COLUMNS
            ),
            sprintf('Index %s (%s) already exists', $replacedName, implode(', ', self::REPLACED_NEW_COLUMNS))
        );
    }

    public function up(Schema $schema): void
    {
        $table   = $schema->getTable($this->getTableName());
        $changes = [];

        foreach (self::INDEXES as $name => $columns) {
            $indexName = $this->getIndexName($name);

            if (!$table->hasIndex($indexName)) {
                $changes[] = sprintf('ADD INDEX %s (%s)', $indexName, implode(', ', $columns));
            } elseif (!$this->indexHasColumns($table->getIndex($indexName), $columns)) {
                $changes[] = sprintf(
                    'DROP INDEX %s, ADD INDEX %s (%s)',
                    $indexName,
                    $indexName,
                    implode(', ', $columns)
                );
            }
        }

        $replacedName = $this->getIndexName(self::REPLACED_INDEX);
        if (!$table->hasIndex($replacedName)) {
            $changes[] = sprintf(
                'ADD INDEX %s (%s)',
                $replacedName,
                implode(', ', self::REPLACED_NEW_COLUMNS)
            );
        } elseif (!$this->indexHasColumns($table->getIndex($replacedName), self::REPLACED_NEW_COLUMNS)) {
            $changes[] = sprintf(
                'DROP INDEX %s, ADD INDEX %s (%s)',
                $replacedName,
                $replacedName,
                implode(', ', self::REPLACED_NEW_COLUMNS)
            );
        }

        if ([] === $changes) {
            return;
        }

        $this->addSql(sprintf(
            'ALTER TABLE %s %s, ALGORITHM=INPLACE, LOCK=NONE',
            $this->getTableName(),
            implode(', ', $changes)
        ));
    }

    public function down(Schema $schema): void
    {
        $table   = $schema->getTable($this->getTableName());
        $changes = [];

        foreach (array_keys(self::INDEXES) as $name) {
            $indexName = $this->getIndexName($name);

            if ($table->hasIndex($indexName)) {
                $changes[] = sprintf('DROP INDEX %s', $indexName);
            }
        }

        $replacedName = $this->getIndexName(self::REPLACED_INDEX);
        if ($this->hasIndexWithColumns($schema, $replacedName, self::REPLACED_NEW_COLUMNS)) {
            $changes[] = sprintf(
                'DROP INDEX %s, ADD INDEX %s (%s)',
                $replacedName,
                $replacedName,
                implode(', ', self::REPLACED_OLD_COLUMNS)
            );
        }

        if ([] === $changes) {
            return;
        }

        $this->addSql(sprintf(
            'ALTER TABLE %s %s, ALGORITHM=INPLACE, LOCK=NONE',
            $this->getTableName(),
            implode(', ', $changes)
        ));
    }

    private function getTableName(): string
    {
        return "{$this->prefix}email_stats";
    }

    private function getIndexName(string $name): string
    {
        return "{$this->prefix}{$name}";
    }

    /**
     * @param list<string> $columns
     */
    private function hasIndexWithColumns(Schema $schema, string $indexName, array $columns): bool
    {
        $table = $schema->getTable($this->getTableName());

        return $table->hasIndex($indexName) && $this->indexHasColumns($table->getIndex($indexName), $columns);
    }

    /**
     * @param list<string> $columns
     */
    private function indexHasColumns(Index $index, array $columns): bool
    {
        return $index->getColumns() === $columns;
    }
}
