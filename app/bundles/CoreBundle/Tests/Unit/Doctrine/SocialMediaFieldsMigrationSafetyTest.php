<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\AbstractMauticMigration;
use Mautic\Migrations\Version20260629095751;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;
use RuntimeException;

final class SocialMediaFieldsMigrationSafetyTest extends TestCase
{
    public function testUnrelatedFieldWithRemovedAliasStopsMigration(): void
    {
        $connection = $this->createConnection();
        $connection->method('fetchAllAssociative')->willReturn([
            ['alias' => 'skype', 'type' => 'boolean', 'field_group' => 'personal'],
        ]);

        $migration = $this->createMigration($connection);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains("Contact field 'skype' differs from the default social field");
        $migration->up($this->createSchema());
    }

    public function testRepurposedSocialTextFieldStopsMigration(): void
    {
        $connection = $this->createConnection();
        $connection->method('fetchAllAssociative')->willReturn([
            ['alias' => 'skype', 'label' => 'Custom VOIP', 'type' => 'text', 'field_group' => 'social'],
        ]);

        $migration = $this->createMigration($connection);

        try {
            $migration->up($this->createSchema());
            $this->fail('Expected the migration to reject the repurposed field.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString("Contact field 'skype' has a custom label", $exception->getMessage());
            $this->assertSame([], $migration->getSql());
        }
    }

    public function testSegmentUsingRemovedFieldStopsMigration(): void
    {
        $connection = $this->createConnection();
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static fn (string $sql, array $params = []): array => str_contains($sql, '`filters` LIKE') && str_contains($params[0], 'skype')
                ? [['id' => 42, 'filters' => serialize([['field' => 'skype', 'object' => 'lead']])]]
                : []
        );

        $migration = $this->createMigration($connection);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains("Segment 42 filters on contact field 'skype'");
        $migration->up($this->createSchema());
    }

    public function testCompanySegmentUsingSameAliasDoesNotBlockMigration(): void
    {
        $connection = $this->createConnection();
        $connection->method('fetchAllAssociative')->willReturnCallback(
            static fn (string $sql, array $params = []): array => str_contains($sql, '`filters` LIKE') && str_contains($params[0], 'skype')
                ? [['id' => 42, 'filters' => serialize([['field' => 'skype', 'object' => 'company']])]]
                : []
        );

        $migration = $this->createMigration($connection);
        $migration->up($this->createSchema());

        $this->assertNotEmpty($migration->getSql());
    }

    public function testExistingIndexIsNotCreatedAgain(): void
    {
        $connection = $this->createConnection();
        $connection->method('fetchAllAssociative')->willReturn([]);
        $connection->method('fetchOne')->willReturn(false);

        $schema     = $this->createSchema();
        $leadsTable = $schema->getTable('leads');
        $leadsTable->addColumn('tiktok', 'string');
        $leadsTable->addIndex(['tiktok'], 'existing_tiktok_index');

        $migration = $this->createMigration($connection);
        $migration->up($schema);

        foreach ($migration->getSql() as $query) {
            $this->assertStringNotContainsString('CREATE INDEX `tiktok_search`', $query->getStatement());
            if (str_contains($query->getStatement(), "'tiktok'")) {
                $this->assertStringContainsString("WHERE `object` = 'lead' AND `alias` = 'tiktok'", $query->getStatement());
            }
        }
    }

    public function testExistingNewFieldsDoNotSkipRemovalOfOldFields(): void
    {
        $connection = $this->createConnection();
        $connection->method('fetchOne')->willReturnOnConsecutiveCalls(0, 1);

        $schema     = $this->createSchema();
        $leadsTable = $schema->getTable('leads');
        foreach (['tiktok', 'youtube'] as $alias) {
            $leadsTable->addColumn($alias, 'string');
            $leadsTable->addIndex([$alias], "{$alias}_search");
        }

        $migration = $this->createMigration($connection);
        $migration->preUp($schema);

        $this->assertSame([], $migration->getSql());
    }

    private function createConnection(): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('createSchemaManager')->willReturn($this->createStub(AbstractSchemaManager::class));
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());

        return $connection;
    }

    private function createSchema(): Schema
    {
        $schema = new Schema();
        $schema->createTable('lead_fields');
        $schema->createTable('leads');

        return $schema;
    }

    private function createMigration(Connection $connection): Version20260629095751
    {
        $migration = new Version20260629095751($connection, new NullLogger());
        new ReflectionProperty(AbstractMauticMigration::class, 'prefix')->setValue($migration, '');

        return $migration;
    }
}
