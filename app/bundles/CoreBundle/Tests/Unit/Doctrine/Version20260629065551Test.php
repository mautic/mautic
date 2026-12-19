<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\SkipMigration;
use Doctrine\Migrations\Query\Query;
use Mautic\LeadBundle\Field\Helper\IndexHelper;
use Mautic\Migrations\Version20260629065551;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20260629065551Test extends TestCase
{
    /**
     * Checks that the migration adds the index when the table has no index on last_active and the field's is_index flag is off.
     *
     * @param string $prefix the table prefix
     */
    #[DataProvider('prefixProvider')]
    public function testAddsTheIndexWhenThereIsNone(string $prefix): void
    {
        $schema    = $this->createSchema($prefix, []);
        $migration = $this->createMigration($prefix, false);

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            ["ALTER TABLE {$prefix}leads ADD INDEX {$prefix}last_active (last_active)"],
            $this->getStatements($migration)
        );
    }

    /**
     * Checks that the migration adds the index and turns the flag off when the table has no index on last_active but the flag is on.
     *
     * @param string $prefix the table prefix
     */
    #[DataProvider('prefixProvider')]
    public function testAddsTheIndexAndTurnsTheFlagOff(string $prefix): void
    {
        $schema    = $this->createSchema($prefix, []);
        $migration = $this->createMigration($prefix);

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            [
                "ALTER TABLE {$prefix}leads ADD INDEX {$prefix}last_active (last_active)",
                "UPDATE {$prefix}lead_fields SET is_index = 0 WHERE object = 'lead' AND alias = 'last_active'",
            ],
            $this->getStatements($migration)
        );
    }

    /**
     * Checks that the migration renames the search index older installs built on last_active, instead of building a second index.
     *
     * @param string $prefix the table prefix
     */
    #[DataProvider('prefixProvider')]
    public function testRenamesTheSearchIndex(string $prefix): void
    {
        $schema    = $this->createSchema($prefix, ["{$prefix}last_active_search" => ['last_active']]);
        $migration = $this->createMigration($prefix);

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            [
                "ALTER TABLE {$prefix}leads RENAME INDEX {$prefix}last_active_search TO {$prefix}last_active",
                "UPDATE {$prefix}lead_fields SET is_index = 0 WHERE object = 'lead' AND alias = 'last_active'",
            ],
            $this->getStatements($migration)
        );
    }

    /**
     * Checks that the migration still renames the search index when the table is at the index limit, since a rename adds no index.
     */
    public function testRenamesTheSearchIndexAtTheIndexLimit(): void
    {
        $indexes   = ['last_active_search' => ['last_active']] + $this->createFieldIndexes(IndexHelper::MAX_COUNT_ALLOWED - 1);
        $schema    = $this->createSchema('', $indexes);
        $migration = $this->createMigration('');

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            [
                'ALTER TABLE leads RENAME INDEX last_active_search TO last_active',
                "UPDATE lead_fields SET is_index = 0 WHERE object = 'lead' AND alias = 'last_active'",
            ],
            $this->getStatements($migration)
        );
    }

    /**
     * Checks that a rerun after a run that stopped between the rename and the flag update turns the flag off and leaves the index alone.
     *
     * @param string $prefix the table prefix
     */
    #[DataProvider('prefixProvider')]
    public function testTurnsTheFlagOffWhenARunStoppedAfterTheRename(string $prefix): void
    {
        $schema    = $this->createSchema($prefix, ["{$prefix}last_active" => ['last_active']]);
        $migration = $this->createMigration($prefix);

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            ["UPDATE {$prefix}lead_fields SET is_index = 0 WHERE object = 'lead' AND alias = 'last_active'"],
            $this->getStatements($migration)
        );
    }

    /**
     * Checks that the migration adds its own index and leaves the flag when the search index is not a plain index on last_active alone.
     *
     * @param array<string, list<string>> $indexes       the plain indexes of the table, by name
     * @param array<string, list<string>> $uniqueIndexes the unique indexes of the table, by name
     */
    #[DataProvider('otherSearchIndexProvider')]
    public function testAddsTheIndexWhenTheSearchIndexIsDifferent(array $indexes, array $uniqueIndexes): void
    {
        $schema    = $this->createSchema('', $indexes, $uniqueIndexes);
        $migration = $this->createMigration('');

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(['ALTER TABLE leads ADD INDEX last_active (last_active)'], $this->getStatements($migration));
    }

    /**
     * Checks that the migration is skipped when the index already exists and the flag needs no change.
     *
     * @param array<string, list<string>> $indexes       the plain indexes of the table, by name
     * @param bool                        $isIndexFlagOn whether the last_active field has is_index = 1
     */
    #[DataProvider('nothingToChangeProvider')]
    public function testSkipsWhenThereIsNothingToChange(array $indexes, bool $isIndexFlagOn): void
    {
        $schema    = $this->createSchema('', $indexes);
        $migration = $this->createMigration('', $isIndexFlagOn);

        $this->expectException(SkipMigration::class);
        $migration->preUp($schema);
    }

    /**
     * Checks that the migration is skipped when the table is at the index limit and has no search index to rename.
     */
    public function testSkipsAtTheIndexLimitWithoutTheSearchIndex(): void
    {
        $schema    = $this->createSchema('', $this->createFieldIndexes(IndexHelper::MAX_COUNT_ALLOWED));
        $migration = $this->createMigration('');

        $this->expectException(SkipMigration::class);
        $migration->preUp($schema);
    }

    /**
     * Provides the table prefixes to run the migration with.
     *
     * @return iterable<string, array{string}>
     */
    public static function prefixProvider(): iterable
    {
        yield 'no prefix' => [''];
        yield 'prefix' => ['mautic_'];
    }

    /**
     * Provides search indexes the migration must not rename.
     *
     * @return iterable<string, array{array<string, list<string>>, array<string, list<string>>}>
     */
    public static function otherSearchIndexProvider(): iterable
    {
        yield 'search index on more columns' => [['last_active_search' => ['last_active', 'id']], []];
        yield 'unique search index' => [[], ['last_active_search' => ['last_active']]];
    }

    /**
     * Provides tables that already have the index, with a flag the migration must not change.
     *
     * @return iterable<string, array{array<string, list<string>>, bool}>
     */
    public static function nothingToChangeProvider(): iterable
    {
        yield 'index only, flag off' => [['last_active' => ['last_active']], false];
        yield 'index and search index' => [['last_active' => ['last_active'], 'last_active_search' => ['last_active']], true];
        yield 'index on more columns' => [['last_active' => ['last_active', 'id']], true];
    }

    /**
     * Creates the migration for a table prefix.
     *
     * @param string $prefix        the table prefix
     * @param bool   $isIndexFlagOn whether the last_active field has is_index = 1
     *
     * @return Version20260629065551 the migration
     */
    private function createMigration(string $prefix, bool $isIndexFlagOn = true): Version20260629065551
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('fetchOne')->willReturn($isIndexFlagOn ? '1' : '0');

        $migration = new Version20260629065551($connection, new NullLogger());
        $migration->setPrefix($prefix);

        return $migration;
    }

    /**
     * Creates a schema with a contacts table and the given indexes.
     *
     * @param string                      $prefix        the table prefix
     * @param array<string, list<string>> $indexes       the plain indexes of the table, by name
     * @param array<string, list<string>> $uniqueIndexes the unique indexes of the table, by name
     *
     * @return Schema the schema
     */
    private function createSchema(string $prefix, array $indexes, array $uniqueIndexes = []): Schema
    {
        $schema = new Schema();
        $table  = $schema->createTable("{$prefix}leads");
        $table->addColumn('id', 'integer');
        $table->addColumn('last_active', 'datetime', ['notnull' => false]);

        foreach (array_merge($indexes, $uniqueIndexes) as $columns) {
            foreach ($columns as $column) {
                if (!$table->hasColumn($column)) {
                    $table->addColumn($column, 'string', ['notnull' => false]);
                }
            }
        }

        foreach ($indexes as $name => $columns) {
            $table->addIndex($columns, $name);
        }

        foreach ($uniqueIndexes as $name => $columns) {
            $table->addUniqueIndex($columns, $name);
        }

        return $schema;
    }

    /**
     * Creates search indexes on custom fields, to fill the table up to a number of indexes.
     *
     * @param int $count how many indexes to create
     *
     * @return array<string, list<string>> the indexes, by name
     */
    private function createFieldIndexes(int $count): array
    {
        $indexes = [];
        for ($i = 1; $i <= $count; ++$i) {
            $indexes["field{$i}_search"] = ["field{$i}"];
        }

        return $indexes;
    }

    /**
     * Reads the SQL statements the migration queued.
     *
     * @param Version20260629065551 $migration the migration
     *
     * @return list<string> the statements, in order
     */
    private function getStatements(Version20260629065551 $migration): array
    {
        return array_values(array_map(static fn (Query $query): string => $query->getStatement(), $migration->getSql()));
    }
}
