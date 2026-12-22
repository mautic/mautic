<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Functional\Doctrine\Helper;

use Doctrine\DBAL\Exception as DBALException;
use Mautic\CoreBundle\Doctrine\Helper\TableSchemaHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;

final class TableSchemaHelperFunctionalTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    public function testFailedChangesAreNotRunAgainWithTheNextOnes(): void
    {
        $tableSchemaHelper = self::getContainer()->get(TableSchemaHelper::class);
        $this->createTable('schema_helper_first');
        $this->createTable('schema_helper_next');

        $tableSchemaHelper->deleteTable('schema_helper_first');
        $this->connection->executeStatement('DROP TABLE '.MAUTIC_TABLE_PREFIX.'schema_helper_first');

        try {
            $tableSchemaHelper->executeChanges();
            $this->fail('Dropping a table that is gone fails');
        } catch (DBALException) {
        }

        $tableSchemaHelper->deleteTable('schema_helper_next')->executeChanges();

        $this->assertFalse($this->connection->createSchemaManager()->tablesExist([MAUTIC_TABLE_PREFIX.'schema_helper_next']));
    }

    private function createTable(string $table): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS '.MAUTIC_TABLE_PREFIX.$table);
        $this->connection->executeStatement('CREATE TABLE '.MAUTIC_TABLE_PREFIX.$table.' (id INT NOT NULL PRIMARY KEY)');
    }
}
