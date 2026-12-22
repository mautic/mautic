<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\SkipMigration;
use Doctrine\Migrations\Query\Query;
use Mautic\Migrations\Version20261128232345;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261128232345Test extends TestCase
{
    /**
     * Checks that the migration drops the search index when the entity's index on last_active also exists.
     *
     * @param string $prefix the table prefix
     */
    #[DataProvider('prefixProvider')]
    public function testDropsTheSearchIndexWhenBothExist(string $prefix): void
    {
        $schema    = $this->createSchema($prefix, ["{$prefix}last_active" => ['last_active'], "{$prefix}last_active_search" => ['last_active']]);
        $migration = $this->createMigration($prefix);

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(
            [
                "ALTER TABLE {$prefix}leads DROP INDEX {$prefix}last_active_search",
                "UPDATE {$prefix}lead_fields SET is_index = 0 WHERE object = 'lead' AND alias = 'last_active'",
            ],
            $this->getStatements($migration)
        );
    }

    /**
     * Checks that the migration drops the search index and leaves the flag when the field's is_index flag is already off.
     */
    public function testDropsTheSearchIndexWhenTheFlagIsOff(): void
    {
        $schema    = $this->createSchema('', ['last_active' => ['last_active'], 'last_active_search' => ['last_active']]);
        $migration = $this->createMigration('', false);

        $migration->preUp($schema);
        $migration->up($schema);

        $this->assertSame(['ALTER TABLE leads DROP INDEX last_active_search'], $this->getStatements($migration));
    }

    /**
     * Checks that the migration renames the search index when it is the only index on last_active.
     *
     * @param string $prefix the table prefix
     */
    #[DataProvider('prefixProvider')]
    public function testRenamesTheSearchIndexWhenItIsTheOnlyOne(string $prefix): void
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
     * Checks that a rerun after a run that stopped between the index change and the flag update turns the flag off and leaves the index alone.
     *
     * @param string $prefix the table prefix
     */
    #[DataProvider('prefixProvider')]
    public function testTurnsTheFlagOffWhenARunStoppedAfterTheIndexChange(string $prefix): void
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
     * Checks that the migration is skipped when there is no search index to replace and no flag to turn off.
     *
     * @param array<string, list<string>> $indexes       the plain indexes of the table, by name
     * @param array<string, list<string>> $uniqueIndexes the unique indexes of the table, by name
     * @param bool                        $isIndexFlagOn whether the last_active field has is_index = 1
     */
    #[DataProvider('nothingToChangeProvider')]
    public function testSkipsWhenThereIsNothingToChange(array $indexes, array $uniqueIndexes, bool $isIndexFlagOn): void
    {
        $schema    = $this->createSchema('', $indexes, $uniqueIndexes);
        $migration = $this->createMigration('', $isIndexFlagOn);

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
     * Provides tables with no search index the migration may drop or rename, and no flag it may turn off.
     *
     * @return iterable<string, array{array<string, list<string>>, array<string, list<string>>, bool}>
     */
    public static function nothingToChangeProvider(): iterable
    {
        yield 'no index' => [[], [], true];
        yield 'index only, flag off' => [['last_active' => ['last_active']], [], false];
        yield 'search index on more columns' => [['last_active' => ['last_active'], 'last_active_search' => ['last_active', 'id']], [], true];
        yield 'unique search index' => [['last_active' => ['last_active']], ['last_active_search' => ['last_active']], true];
        yield 'index on more columns' => [['last_active' => ['last_active', 'id'], 'last_active_search' => ['last_active']], [], true];
    }

    /**
     * Creates the migration for a table prefix.
     *
     * @param string $prefix        the table prefix
     * @param bool   $isIndexFlagOn whether the last_active field has is_index = 1
     *
     * @return Version20261128232345 the migration
     */
    private function createMigration(string $prefix, bool $isIndexFlagOn = true): Version20261128232345
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('fetchOne')->willReturn($isIndexFlagOn ? '1' : '0');

        $migration = new Version20261128232345($connection, new NullLogger());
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

        foreach ($indexes as $name => $columns) {
            $table->addIndex($columns, $name);
        }

        foreach ($uniqueIndexes as $name => $columns) {
            $table->addUniqueIndex($columns, $name);
        }

        return $schema;
    }

    /**
     * Reads the SQL statements the migration queued.
     *
     * @param Version20261128232345 $migration the migration
     *
     * @return list<string> the statements, in order
     */
    private function getStatements(Version20261128232345 $migration): array
    {
        return array_values(array_map(static fn (Query $query): string => $query->getStatement(), $migration->getSql()));
    }
}
