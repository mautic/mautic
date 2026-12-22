<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Field\Helper;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Statement;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Mautic\LeadBundle\Field\Helper\IndexHelper;
use PHPUnit\Framework\Attributes\DataProvider;

final class IndexHelperTest extends \PHPUnit\Framework\TestCase
{
    #[DataProvider('provideIndexCounts')]
    public function testGetIndexCountAndColumns(int $indexCount, bool $isNewIndexAllowed): void
    {
        $indexes = [
            ['Key_name' => 'PRIMARY', 'Column_name' => 'id'],
            ['Key_name' => 'contact_name', 'Column_name' => 'lastname'],
            ['Key_name' => 'contact_name', 'Column_name' => 'firstname'],
            ['Key_name' => 'email_search', 'Column_name' => 'email'],
        ];
        $expectedColumns = ['id', 'lastname', 'firstname', 'email'];

        for ($i = 3; $i < $indexCount; ++$i) {
            $indexes[]         = ['Key_name' => "custom_field_{$i}_search", 'Column_name' => "custom_field_{$i}"];
            $expectedColumns[] = "custom_field_{$i}";
        }

        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn($indexes);
        $statement = $this->createStub(Statement::class);
        $statement->method('executeQuery')->willReturn($result);
        $connection = $this->createStub(Connection::class);
        $connection->method('prepare')->willReturn($statement);
        $metadata = $this->createStub(ClassMetadata::class);
        $metadata->method('getTableName')->willReturn('leads');
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn($metadata);
        $entityManager->method('getConnection')->willReturn($connection);

        $helper = new IndexHelper($entityManager);
        $this->assertSame($expectedColumns, $helper->getIndexedColumnNames());
        $this->assertSame($indexCount, $helper->getIndexCount());
        $this->assertSame($isNewIndexAllowed, $helper->isNewIndexAllowed());
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function provideIndexCounts(): iterable
    {
        yield 'composite index counts once' => [3, true];
        yield 'one slot left' => [63, true];
        yield 'no slots left' => [64, false];
    }
}
