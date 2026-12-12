<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\SkipMigration;
use Doctrine\ORM\Mapping\ClassMetadata;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\Migrations\Version20261212023500;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class SegmentLookupIndexMigrationTest extends TestCase
{
    #[DataProvider('providePrefixes')]
    public function testIndexMigrationAndRollback(string $prefix): void
    {
        $migration = $this->createMigration($prefix);
        $schema = new Schema();
        $schema->createTable($prefix.'lead_lists_leads');
        $migration->preUp($schema);
        $migration->up($schema);
        $this->assertSame('CREATE INDEX '.$prefix.'segment_lookup ON '.$prefix.'lead_lists_leads (leadlist_id, manually_removed, lead_id)', $migration->getSql()[0]->getStatement());

        $rollback = $this->createMigration($prefix);
        $rollback->down($schema);
        $this->assertSame('DROP INDEX '.$prefix.'segment_lookup ON '.$prefix.'lead_lists_leads', $rollback->getSql()[0]->getStatement());
    }

    #[DataProvider('providePrefixes')]
    public function testExistingIndexSkips(string $prefix): void
    {
        $schema = new Schema();
        $table = $schema->createTable($prefix.'lead_lists_leads');
        foreach (['leadlist_id', 'manually_removed', 'lead_id'] as $name) {
            $table->addColumn($name, 'integer');
        }
        $table->addIndex(['leadlist_id', 'manually_removed', 'lead_id'], $prefix.'segment_lookup');
        $this->expectException(SkipMigration::class);
        $this->createMigration($prefix)->preUp($schema);
    }

    public function testFreshMetadataIncludesSameIndex(): void
    {
        $metadata = new ClassMetadata(ListLead::class);
        ListLead::loadMetadata($metadata);
        $this->assertSame(['leadlist_id', 'manually_removed', 'lead_id'], $metadata->table['indexes']['segment_lookup']['columns']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providePrefixes(): iterable
    {
        yield 'no prefix' => [''];
        yield 'prefix' => ['ss_'];
    }

    private function createMigration(string $prefix): Version20261212023500
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('createSchemaManager')->willReturn($this->createStub(AbstractSchemaManager::class));
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $migration = new Version20261212023500($connection, new NullLogger());
        $migration->setPrefix($prefix);

        return $migration;
    }
}
