<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Doctrine\Helper;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Mautic\CoreBundle\Doctrine\Helper\ColumnSchemaHelper;
use Mautic\CoreBundle\Doctrine\Helper\TableSchemaHelper;
use PHPUnit\Framework\TestCase;

final class TableSchemaHelperTest extends TestCase
{
    public function testTheErrorOfAFailedDropIsNotReplacedByALaterOne(): void
    {
        $schemaManager = $this->createStub(AbstractSchemaManager::class);
        $schemaManager->method('tablesExist')->willReturn(true);
        $schemaManager->method('dropTable')->willThrowException(new DBALException('Lock wait timeout exceeded'));
        $schemaManager->method('createSchemaConfig')->willThrowException(new DBALException('Connection lost'));

        $connection = $this->createStub(Connection::class);
        $connection->method('createSchemaManager')->willReturn($schemaManager);

        $tableSchemaHelper = new TableSchemaHelper($connection, 'test_', $this->createStub(ColumnSchemaHelper::class));
        $tableSchemaHelper->deleteTable('form_results_1_contact');

        $this->expectExceptionObject(new DBALException('Lock wait timeout exceeded'));
        $tableSchemaHelper->executeChanges();
    }
}
