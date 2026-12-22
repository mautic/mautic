<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;

final class Version20261222120000 extends PreUpAssertionMigration
{
    /**
     * @var array<string, list<string>>
     */
    private const INDEXES = [
        'stat_email_id_date_read'   => ['email_id', 'date_read', 'is_read', 'list_id'],
        'stat_email_id_failed_sent' => ['email_id', 'is_failed', 'date_sent'],
        'stat_email_id_date_sent'   => ['email_id', 'date_sent'],
    ];

    protected function preUpAssertions(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            $indexName = $this->getIndexName($name);

            $this->skipAssertion(
                fn (Schema $schema): bool => $schema->getTable($this->getTableName())->hasIndex($indexName),
                sprintf('Index %s already exists', $indexName)
            );
        }
    }

    public function up(Schema $schema): void
    {
        $table    = $schema->getTable($this->getTableName());
        $additions = [];

        foreach (self::INDEXES as $name => $columns) {
            $indexName = $this->getIndexName($name);

            if (!$table->hasIndex($indexName)) {
                $additions[] = sprintf('ADD INDEX %s (%s)', $indexName, implode(', ', $columns));
            }
        }

        if ([] === $additions) {
            return;
        }

        $this->addSql(sprintf(
            'ALTER TABLE %s %s, ALGORITHM=INPLACE, LOCK=NONE',
            $this->getTableName(),
            implode(', ', $additions)
        ));
    }

    public function down(Schema $schema): void
    {
        $table   = $schema->getTable($this->getTableName());
        $removals = [];

        foreach (self::INDEXES as $name => $columns) {
            $indexName = $this->getIndexName($name);

            if ($table->hasIndex($indexName)) {
                $removals[] = sprintf('DROP INDEX %s', $indexName);
            }
        }

        if ([] === $removals) {
            return;
        }

        $this->addSql(sprintf('ALTER TABLE %s %s', $this->getTableName(), implode(', ', $removals)));
    }

    private function getTableName(): string
    {
        return "{$this->prefix}email_stats";
    }

    private function getIndexName(string $name): string
    {
        return "{$this->prefix}{$name}";
    }
}
