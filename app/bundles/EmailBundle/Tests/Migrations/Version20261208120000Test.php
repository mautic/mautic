<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Migrations;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\Exception\SkipMigration;
use Mautic\Migrations\Version20261208120000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class Version20261208120000Test extends TestCase
{
    public function testUpAddsANullableColumnWithoutAnIndex(): void
    {
        $schema = $this->schema();
        $table  = $schema->getTable('test_email_stats');
        $indexes = array_keys($table->getIndexes());

        $this->migration()->up($schema);

        $column = $table->getColumn('date_handover');
        $this->assertSame(Types::DATETIME_MUTABLE, Type::getTypeRegistry()->lookupName($column->getType()));
        $this->assertFalse($column->getNotnull());
        $this->assertNull($column->getDefault());
        $this->assertSame($indexes, array_keys($table->getIndexes()));
    }

    public function testUpAgainLeavesTheColumnInPlace(): void
    {
        $schema = $this->schema();
        $migration = $this->migration();
        $migration->up($schema);
        $migration->up($schema);

        $this->assertTrue($schema->getTable('test_email_stats')->hasColumn('date_handover'));
    }

    public function testPreUpSkipsWhenTheColumnExists(): void
    {
        $schema = $this->schema();
        $schema->getTable('test_email_stats')->addColumn('date_handover', Types::DATETIME_MUTABLE);

        $this->expectException(SkipMigration::class);

        $this->migration()->preUp($schema);
    }

    public function testPreUpRunsWhenTheColumnIsMissing(): void
    {
        $schema = $this->schema();

        $this->migration()->preUp($schema);

        $this->assertFalse($schema->getTable('test_email_stats')->hasColumn('date_handover'));
    }

    public function testDownDropsTheColumnAndCanRunAgain(): void
    {
        $schema = $this->schema();
        $migration = $this->migration();
        $migration->up($schema);
        $migration->down($schema);
        $migration->down($schema);

        $this->assertFalse($schema->getTable('test_email_stats')->hasColumn('date_handover'));
    }

    private function migration(): Version20261208120000
    {
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);

        $migration = new Version20261208120000($connection, new NullLogger());
        $migration->setPrefix('test_');

        return $migration;
    }

    private function schema(): Schema
    {
        $schema = new Schema();
        $table  = $schema->createTable('test_email_stats');
        $table->addColumn('id', Types::BIGINT);
        $table->addColumn('tracking_hash', Types::STRING);
        $table->addIndex(['tracking_hash'], 'stat_email_hash_search');

        return $schema;
    }
}
