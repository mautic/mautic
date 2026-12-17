<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;
use Mautic\FormBundle\Entity\Submission;
use Mautic\LeadBundle\Entity\PointsChangeLog;

final class Version20261213180615 extends PreUpAssertionMigration
{
    private const TABLE_NAMES = [Submission::TABLE_NAME, PointsChangeLog::TABLE_NAME];

    private const COLUMN_NAME = 'ip_id';

    /**
     * Skips the migration when every ip_id column it covers already accepts NULL.
     */
    protected function preUpAssertions(): void
    {
        foreach (self::TABLE_NAMES as $tableName) {
            $this->skipAssertion(
                fn (Schema $schema): bool => !$this->isIpColumnRequired($schema, $tableName),
                $this->getPrefixedTableName($tableName).'.'.self::COLUMN_NAME.' already accepts NULL'
            );
        }
    }

    /**
     * Describes the migration.
     *
     * @return string the description shown in the migration list
     */
    public function getDescription(): string
    {
        return 'Let form_submissions.ip_id and lead_points_change_log.ip_id accept NULL on sites installed before Mautic 5.1';
    }

    /**
     * Lets each ip_id column that still rejects NULL accept it, with the least locking the server allows on a table with ON DELETE CASCADE keys.
     *
     * @param Schema $schema the current database schema
     */
    public function up(Schema $schema): void
    {
        foreach (self::TABLE_NAMES as $tableName) {
            if (!$this->isIpColumnRequired($schema, $tableName)) {
                continue;
            }

            $this->addSql(sprintf(
                'ALTER TABLE %s MODIFY %s %s DEFAULT NULL',
                $this->getPrefixedTableName($tableName),
                self::COLUMN_NAME,
                $this->getIpColumn($schema, $tableName)->getUnsigned() ? 'INT UNSIGNED' : 'INT'
            ));
        }
    }

    /**
     * Tells whether the table's ip_id column still rejects NULL.
     *
     * @param Schema $schema    the current database schema
     * @param string $tableName the table name without the prefix
     *
     * @return bool true when the column is NOT NULL
     */
    private function isIpColumnRequired(Schema $schema, string $tableName): bool
    {
        return $this->getIpColumn($schema, $tableName)->getNotnull();
    }

    /**
     * Returns the table's ip_id column.
     *
     * @param Schema $schema    the current database schema
     * @param string $tableName the table name without the prefix
     *
     * @return Column the ip_id column
     */
    private function getIpColumn(Schema $schema, string $tableName): Column
    {
        return $schema->getTable($this->getPrefixedTableName($tableName))->getColumn(self::COLUMN_NAME);
    }
}
