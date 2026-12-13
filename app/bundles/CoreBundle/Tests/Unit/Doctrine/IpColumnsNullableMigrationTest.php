<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\SkipMigration;
use Doctrine\Migrations\Query\Query;
use Mautic\Migrations\Version20261213180615;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class IpColumnsNullableMigrationTest extends TestCase
{
    /**
     * Checks that both NOT NULL ip_id columns are made nullable without locking the tables.
     */
    public function testMakesBothRequiredIpColumnsNullableWithoutLockingTheTables(): void
    {
        $migration = $this->createMigration();
        $schema    = $this->createSchema();

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            [
                'ALTER TABLE form_submissions MODIFY ip_id INT UNSIGNED DEFAULT NULL, ALGORITHM=INPLACE, LOCK=NONE',
                'ALTER TABLE lead_points_change_log MODIFY ip_id INT UNSIGNED DEFAULT NULL, ALGORITHM=INPLACE, LOCK=NONE',
            ],
            $this->getStatements($migration)
        );
    }

    /**
     * Checks that a signed ip_id column stays signed, so it still matches ip_addresses.id.
     */
    public function testKeepsASignedIpColumnSigned(): void
    {
        $migration = $this->createMigration();
        $schema    = $this->createSchema('', false);

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            [
                'ALTER TABLE form_submissions MODIFY ip_id INT DEFAULT NULL, ALGORITHM=INPLACE, LOCK=NONE',
                'ALTER TABLE lead_points_change_log MODIFY ip_id INT DEFAULT NULL, ALGORITHM=INPLACE, LOCK=NONE',
            ],
            $this->getStatements($migration)
        );
    }

    /**
     * Checks that the table prefix is applied to both tables.
     */
    public function testUsesTheTablePrefix(): void
    {
        $migration = $this->createMigration('mautic_');
        $schema    = $this->createSchema('mautic_');

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            [
                'ALTER TABLE mautic_form_submissions MODIFY ip_id INT UNSIGNED DEFAULT NULL, ALGORITHM=INPLACE, LOCK=NONE',
                'ALTER TABLE mautic_lead_points_change_log MODIFY ip_id INT UNSIGNED DEFAULT NULL, ALGORITHM=INPLACE, LOCK=NONE',
            ],
            $this->getStatements($migration)
        );
    }

    /**
     * Checks that only the ip_id column that still rejects NULL is changed.
     */
    public function testChangesOnlyTheIpColumnThatStillRejectsNull(): void
    {
        $migration = $this->createMigration();
        $schema    = $this->createSchema('', true, ['form_submissions']);

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            ['ALTER TABLE lead_points_change_log MODIFY ip_id INT UNSIGNED DEFAULT NULL, ALGORITHM=INPLACE, LOCK=NONE'],
            $this->getStatements($migration)
        );
    }

    /**
     * Checks that the migration is skipped when both ip_id columns already accept NULL.
     */
    public function testSkipsWhenBothIpColumnsAcceptNull(): void
    {
        $migration = $this->createMigration();
        $schema    = $this->createSchema('', true, ['form_submissions', 'lead_points_change_log']);

        $this->expectException(SkipMigration::class);

        $migration->preUp($schema);
    }

    /**
     * Builds the form_submissions and lead_points_change_log tables with their ip_id columns.
     *
     * @param string   $prefix             the table prefix
     * @param bool     $isUnsigned         whether the ip_id columns are unsigned
     * @param string[] $nullableTableNames the tables whose ip_id column already accepts NULL
     *
     * @return Schema the schema holding both tables
     */
    private function createSchema(string $prefix = '', bool $isUnsigned = true, array $nullableTableNames = []): Schema
    {
        $schema = new Schema();

        foreach (['form_submissions', 'lead_points_change_log'] as $tableName) {
            $table = $schema->createTable($prefix.$tableName);
            $table->addColumn('id', 'integer', ['unsigned' => true]);
            $table->addColumn('ip_id', 'integer', [
                'unsigned' => $isUnsigned,
                'notnull'  => !in_array($tableName, $nullableTableNames, true),
            ]);
            $table->setPrimaryKey(['id']);
        }

        return $schema;
    }

    /**
     * Returns the SQL statements the migration queued.
     *
     * @param Version20261213180615 $migration the migration after up()
     *
     * @return string[] the statements in order
     */
    private function getStatements(Version20261213180615 $migration): array
    {
        return array_map(static fn (Query $query): string => $query->getStatement(), $migration->getSql());
    }

    /**
     * Creates the migration with a stubbed connection.
     *
     * @param string $prefix the table prefix
     *
     * @return Version20261213180615 the migration under test
     */
    private function createMigration(string $prefix = ''): Version20261213180615
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());

        $migration = new Version20261213180615($connection, new NullLogger());
        $migration->setPrefix($prefix);

        return $migration;
    }
}
