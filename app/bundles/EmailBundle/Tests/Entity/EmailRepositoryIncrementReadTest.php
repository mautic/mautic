<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Entity;

use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\Query\QueryBuilder;
use Mautic\CoreBundle\Test\Doctrine\RepositoryConfiguratorTrait;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\EmailRepository;

final class EmailRepositoryIncrementReadTest extends \PHPUnit\Framework\TestCase
{
    use RepositoryConfiguratorTrait;

    private QueryBuilder $queryBuilder;

    /**
     * @var EmailRepository|object
     */
    private $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo             = $this->configureRepository(Email::class);
        $this->queryBuilder     = new QueryBuilder($this->connection);
        $subQueryBuilder        = new QueryBuilder($this->connection);
        $this->connection->method('createQueryBuilder')->willReturnOnConsecutiveCalls(
            $this->queryBuilder,
            $subQueryBuilder
        );
    }

    public function testIncrementRead(): void
    {
        $this->connection
            ->expects($this->exactly(1))
            ->method('executeStatement')
            ->willReturn(1);

        $this->repo->incrementRead(11, '21');
        $generatedSql = $this->queryBuilder->getSQL();

        // Assert that the generated SQL matches our expectations
        $expectedSql = 'UPDATE test_emails e SET read_count = read_count + 1 WHERE (e.id = :emailId) AND (e.id NOT IN (SELECT es.email_id FROM test_email_stats es WHERE (es.id = :statId) AND (es.is_read = 1)))';
        $this->assertEquals($expectedSql, $generatedSql);
    }

    public function testIncrementReadWithVariant(): void
    {
        $this->connection
            ->expects($this->exactly(1))
            ->method('executeStatement')
            ->willReturn(1);

        $this->repo->incrementRead(11, '21', true);
        $generatedSql = $this->queryBuilder->getSQL();

        // Assert that the generated SQL matches our expectations
        $expectedSql = 'UPDATE test_emails e SET read_count = read_count + 1, variant_read_count = variant_read_count + 1 WHERE (e.id = :emailId) AND (e.id NOT IN (SELECT es.email_id FROM test_email_stats es WHERE (es.id = :statId) AND (es.is_read = 1)))';
        $this->assertEquals($expectedSql, $generatedSql);
    }

    public function testUpCountWithTwoErrors(): void
    {
        $this->connection
            ->expects($this->exactly(3))
            ->method('executeStatement')
                ->willReturnOnConsecutiveCalls(
                    $this->throwException(new DBALException()),
                    $this->throwException(new DBALException()),
                    1
                );

        $this->repo->incrementRead(45, '616');
    }

    public function testUpCountWithFourErrors(): void
    {
        $this->connection
            ->expects($this->exactly(3))
            ->method('executeStatement')
            ->willThrowException(new DBALException());

        $this->expectException(DBALException::class);
        $this->repo->incrementRead(45, '616');
    }

    /**
     * The read count update has no check on the stat.
     */
    public function testIncrementReadCount(): void
    {
        $this->connection
            ->expects($this->once())
            ->method('executeStatement')
            ->willReturn(1);

        $this->repo->incrementReadCount(11);

        $this->assertSame('UPDATE test_emails SET read_count = read_count + 1 WHERE id = :emailId', $this->queryBuilder->getSQL());
        $this->assertSame(['emailId' => 11], $this->queryBuilder->getParameters());
    }

    /**
     * A variant also gets its variant read count updated.
     */
    public function testIncrementReadCountWithVariant(): void
    {
        $this->connection
            ->expects($this->once())
            ->method('executeStatement')
            ->willReturn(1);

        $this->repo->incrementReadCount(11, true);

        $this->assertSame('UPDATE test_emails SET read_count = read_count + 1, variant_read_count = variant_read_count + 1 WHERE id = :emailId', $this->queryBuilder->getSQL());
    }

    /**
     * The update is tried once and its error is thrown, because it runs inside the transaction that marks the stat read.
     */
    public function testIncrementReadCountThrowsOnItsFirstFailure(): void
    {
        $this->connection
            ->expects($this->once())
            ->method('executeStatement')
            ->willThrowException(new DBALException());

        $this->expectException(DBALException::class);
        $this->repo->incrementReadCount(45);
    }
}
