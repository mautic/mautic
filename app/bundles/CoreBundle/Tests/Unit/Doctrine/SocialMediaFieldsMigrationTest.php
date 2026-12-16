<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\SkipMigration;
use Doctrine\Migrations\Query\Query;
use Mautic\CoreBundle\Doctrine\AbstractMauticMigration;
use Mautic\Migrations\Version20260629095751;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SocialMediaFieldsMigrationTest extends TestCase
{
    public function testMigrationUpdatesExistingSocialFields(): void
    {
        $schema = new Schema();
        $schema->createTable('lead_fields');
        $leadsTable = $schema->createTable('leads');

        foreach (['googleplus', 'foursquare', 'skype', 'twitter'] as $alias) {
            $leadsTable->addColumn($alias, 'string');
            $leadsTable->addIndex([$alias], "{$alias}_search");
        }

        $migration = $this->createMigration();
        $migration->preUp($schema);
        $migration->up($schema);

        $statements = array_map(
            static fn (Query $query): string => $query->getStatement(),
            $migration->getSql(),
        );
        $sql = implode("\n", $statements);

        $this->assertCount(14, $statements);
        $this->assertStringContainsString("DELETE FROM `lead_fields` WHERE `object` = 'lead' AND `alias` IN ('googleplus', 'foursquare', 'skype')", $sql);
        $this->assertStringContainsString("UPDATE `lead_fields` SET `label` = 'X'", $sql);

        foreach (['googleplus', 'foursquare', 'skype'] as $alias) {
            $this->assertContains("ALTER TABLE `leads` DROP INDEX `{$alias}_search`", $statements);
            $this->assertContains("ALTER TABLE `leads` DROP COLUMN `{$alias}`", $statements);
        }

        foreach (['tiktok' => 'TikTok', 'youtube' => 'YouTube'] as $alias => $label) {
            $this->assertStringContainsString("'{$label}',\n                '{$alias}'", $sql);
            $this->assertContains("ALTER TABLE `leads` ADD `{$alias}` VARCHAR(191) DEFAULT NULL", $statements);
            $this->assertContains("CREATE INDEX `{$alias}_search` ON `leads` (`{$alias}`)", $statements);
        }
    }

    public function testMigrationDoesNotDuplicateExistingColumnsAndIndexes(): void
    {
        $schema = new Schema();
        $schema->createTable('lead_fields');
        $leadsTable = $schema->createTable('leads');

        foreach (['tiktok', 'youtube'] as $alias) {
            $leadsTable->addColumn($alias, 'string');
            $leadsTable->addIndex([$alias], "prefix_{$alias}_search");
        }

        $migration = $this->createMigration();
        $migration->up($schema);

        $statements = array_map(
            static fn (Query $query): string => $query->getStatement(),
            $migration->getSql(),
        );

        $this->assertCount(4, $statements);
        $this->assertStringNotContainsString('ALTER TABLE', implode("\n", $statements));
        $this->assertStringNotContainsString('CREATE INDEX', implode("\n", $statements));
    }

    public function testMigrationIsSkippedWhenAllSocialFieldChangesAreInPlace(): void
    {
        $schema = new Schema();
        $schema->createTable('lead_fields');
        $leadsTable = $schema->createTable('leads');

        foreach (['tiktok', 'youtube'] as $alias) {
            $leadsTable->addColumn($alias, 'string');
            $leadsTable->addIndex([$alias], "{$alias}_search");
        }

        $connection = $this->createMock(Connection::class);
        $connection->method('createSchemaManager')->willReturn($this->createStub(AbstractSchemaManager::class));
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->expects($this->exactly(3))
            ->method('fetchOne')
            ->willReturnOnConsecutiveCalls(0, 0, 2);

        $migration = $this->createMigration($connection);

        $this->expectException(SkipMigration::class);
        $migration->preUp($schema);
    }

    private function createMigration(?Connection $connection = null): Version20260629095751
    {
        if (null === $connection) {
            $connection = $this->createStub(Connection::class);
            $connection->method('createSchemaManager')->willReturn($this->createStub(AbstractSchemaManager::class));
            $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
            $connection->method('fetchAllAssociative')->willReturn([]);
            $connection->method('fetchOne')->willReturn(false);
        }
        $migration = new Version20260629095751($connection, new NullLogger());

        $prefix = new \ReflectionProperty(AbstractMauticMigration::class, 'prefix');
        $prefix->setValue($migration, '');

        return $migration;
    }
}
