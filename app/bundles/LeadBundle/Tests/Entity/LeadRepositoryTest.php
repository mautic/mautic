<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Entity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\UnitOfWork;
use Mautic\CoreBundle\Test\Doctrine\DBALMocker;
use Mautic\CoreBundle\Test\Doctrine\RepositoryConfiguratorTrait;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;

final class LeadRepositoryTest extends \PHPUnit\Framework\TestCase
{
    use RepositoryConfiguratorTrait;

    private LeadRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = $this->configureRepository(Lead::class);
    }

    public function testBooleanWithPrepareDbalFieldsForSave(): void
    {
        $trait  = $this->createStub(LeadRepository::class);
        $fields = [
            'true'   => true,
            'false'  => false,
            'string' => 'blah',
        ];

        $reflection = new \ReflectionObject($trait);
        $method     = $reflection->getMethod('prepareDbalFieldsForSave');
        $method->invokeArgs($trait, [&$fields]);

        $this->assertSame(1, $fields['true']);
        $this->assertSame(0, $fields['false']);
        $this->assertSame('blah', $fields['string']);
    }

    /**
     * Ensure that the emails are bound separately as parameters according to
     * https://www.doctrine-project.org/projects/doctrine-orm/en/2.6/reference/query-builder.html#line-number-0a267d5a2c69797a7656aae33fcc140d16b0a566-72.
     */
    public function testBuildQueryForGetLeadsByFieldValue(): void
    {
        $dbalMock = new DBALMocker($this);

        $mock = $this->getMockBuilder(LeadRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getEntityManager'])
            ->getMock();

        $mock->method('getEntityManager')
            ->willReturn($dbalMock->getMockEm());

        $reflection = new \ReflectionClass(LeadRepository::class);
        $refMethod  = $reflection->getMethod('buildQueryForGetLeadsByFieldValue');

        $refMethod->invoke($mock, 'email', ['test@example.com', 'test2@example.com']);

        $parameters = $dbalMock->getQueryPart('parameters');

        $this->assertCount(2, $parameters, 'There should be two parameters bound because that\'s the number of emails we passed into the method.');
    }

    public function testBuildQueryForGetLeadsByFieldValueQuotesFieldIdentifier(): void
    {
        $dbalMock = new DBALMocker($this);

        $repository = $this->getMockBuilder(LeadRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getEntityManager'])
            ->getMock();

        $repository->method('getEntityManager')->willReturn($dbalMock->getMockEm());

        $reflection = new \ReflectionClass(LeadRepository::class);
        $method     = $reflection->getMethod('buildQueryForGetLeadsByFieldValue');
        $method->invoke($repository, 'email OR 1=1-- -', 'a');

        $where = $dbalMock->getQueryPart('where');

        $this->assertSame('`l`.`email OR 1=1-- -` = :search', (string) $where[0][0]);
    }

    /**
     * Ensure that the array_combine return value matches the old style.
     */
    public function testGetLeadsByFieldValueArrayMapReturn(): void
    {
        /** @var MockObject&LeadRepository $repository */
        $repository = $this->getMockBuilder(LeadRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getEntities', 'buildQueryForGetLeadsByFieldValue'])
            ->getMock();

        $contact = new Lead();
        $contact->setEmail('test@example.com');

        $contact2 = new Lead();
        $contact2->setEmail('test2@example.com');

        $entities = [$contact, $contact2];

        $repository->method('getEntities')->willReturn($entities);
        $repository->method('buildQueryForGetLeadsByFieldValue')->willReturn(null);

        $contacts = $repository->getLeadsByFieldValue('email', ['test@example.com', 'test2@example.com']);

        $this->assertSame($entities, $contacts, 'When getting leads without indexing by column, it should match the expected result.');

        $contacts = $repository->getLeadsByFieldValue('email', ['test@example.com', 'test2@example.com'], null, true);
        $expected = ['test@example.com', 'test2@example.com'];

        $this->assertSame($expected, array_keys($contacts), 'When getting leads with indexing by column, it should match the expected result.');
    }

    /**
     * Ensure that we will join each table with the same alias only once.
     */
    public function testApplySearchQueryRelationshipJoinOnlyOnce(): void
    {
        $queryBuilder = new QueryBuilder($this->connection);
        $queryBuilder->select('*')->from(MAUTIC_TABLE_PREFIX.'table_a');
        $tableB = [
            'alias'      => 'alias_b',
            'from_alias' => MAUTIC_TABLE_PREFIX.'table_a',
            'table'      => 'table_b',
            'condition'  => 'condition_b',
        ];
        $tableC = [
            'alias'      => 'alias_c',
            'from_alias' => MAUTIC_TABLE_PREFIX.'table_a',
            'table'      => 'table_c',
            'condition'  => 'condition_c',
        ];

        $this->repository->applySearchQueryRelationship(
            $queryBuilder,
            [$tableB, $tableC, $tableB], // Sending 2 table B here.
            true
        );

        $this->assertSame('SELECT * FROM '.MAUTIC_TABLE_PREFIX.'table_a INNER JOIN '.MAUTIC_TABLE_PREFIX.'table_b alias_b ON condition_b INNER JOIN '.MAUTIC_TABLE_PREFIX.'table_c alias_c ON condition_c GROUP BY l.id', $queryBuilder->getSQL());
    }

    public function testGetContactIdsByEmails(): void
    {
        $emails = [
            'somebody1@anywhere.com',
            'somebody2@anywhere.com',
        ];

        $query = $this->createMock(AbstractQuery::class);
        $query->expects($this->once())
            ->method('setParameter')
            ->with('emails', $emails, ArrayParameterType::STRING)
            ->willReturn($query);
        $query->expects($this->once())
            ->method('getArrayResult')
            ->willReturn([
                0 => [
                    'id' => '1',
                ],
                1 => [
                    'id' => '2',
                ],
            ]);

        $this->entityManager->expects($this->once())
            ->method('createQuery')
            ->willReturn($query);

        $this->assertSame([1, 2], $this->repository->getContactIdsByEmails($emails));
    }

    public function testGetUniqueIdentifiersOperator(): void
    {
        $this->repository->setUniqueIdentifiersOperator(CompositeExpression::TYPE_AND);

        $reflection = new \ReflectionClass(LeadRepository::class);
        $refMethod  = $reflection->getMethod('getUniqueIdentifiersWherePart');

        $this->assertEquals('andWhere', $refMethod->invoke($this->repository));

        $this->repository->setUniqueIdentifiersOperator(CompositeExpression::TYPE_OR);

        $this->assertEquals('orWhere', $refMethod->invoke($this->repository));
    }

    public function testUpdateLastActiveWithId(): void
    {
        $this->entityManager->expects($this->once())
            ->method('getConnection')
            ->willReturn($this->connection);

        $this->repository->updateLastActive(1);
    }

    public function testUpdateLastActiveWithNoId(): void
    {
        $this->entityManager->expects($this->never())
            ->method('getConnection')
            ->willReturn($this->connection);

        $this->repository->updateLastActive(null); // @phpstan-ignore-line this tests if we provide null instead which actually happens.
    }

    #[TestWith([true], 'save with a flush')]
    #[TestWith([false], 'save without a flush')]
    public function testPointsAreAddedAgainAfterADeadlock(bool $isFlushed): void
    {
        $this->connection->expects($this->exactly(2))
            ->method('executeStatement')
            ->willReturnOnConsecutiveCalls($this->throwException(self::createDeadlockException()), 1);
        $this->result->method('fetchOne')->willReturn('15');
        $this->entityManager->expects($this->exactly((int) $isFlushed))->method('flush');

        $this->assertSame(15, $this->savePoints($isFlushed)->getPoints());
    }

    #[DataProvider('failedPointsQueryProvider')]
    public function testFailedPointsQueryIsNotHidden(DriverException $exception, bool $isFlushed, bool $isCalledInTransaction, int $expectedQueryCount): void
    {
        $this->connection->expects($this->exactly($expectedQueryCount))
            ->method('executeStatement')
            ->willThrowException($exception);
        $this->entityManager->expects($this->never())->method('flush');

        $this->expectExceptionObject($exception);

        $this->savePoints($isFlushed, $isCalledInTransaction);
    }

    /**
     * @return iterable<string, array{DriverException, bool, bool, int}>
     */
    public static function failedPointsQueryProvider(): iterable
    {
        foreach (['with a flush' => true, 'without a flush' => false] as $label => $isFlushed) {
            yield 'deadlock in a transaction, which the database has rolled back, '.$label => [self::createDeadlockException(), $isFlushed, true, 1];
            yield 'deadlock that is still there after 4 tries, '.$label => [self::createDeadlockException(), $isFlushed, false, 4];
            yield 'lock that is not released in time, '.$label => [new LockWaitTimeoutException(self::createDriverError('Lock wait timeout exceeded', 1205), null), $isFlushed, false, 1];
        }
    }

    public function testDeadlockOfTheFlushIsNotRetried(): void
    {
        $exception = self::createDeadlockException();
        $this->connection->expects($this->once())->method('executeStatement')->willReturn(1);
        $this->entityManager->expects($this->once())->method('flush')->willThrowException($exception);
        $this->entityManager->method('isOpen')->willReturn(false);

        $this->expectExceptionObject($exception);

        $this->savePoints(true);
    }

    /**
     * Adds 10 points to a contact and saves it.
     */
    private function savePoints(bool $isFlushed, bool $isCalledInTransaction = false): Lead
    {
        $isTransactionActive = $isCalledInTransaction;
        $this->connection->method('isTransactionActive')->willReturnCallback(static function () use (&$isTransactionActive): bool {
            return $isTransactionActive;
        });
        $this->connection->method('transactional')->willReturnCallback(function (\Closure $savePoints) use (&$isTransactionActive, $isCalledInTransaction): mixed {
            $isTransactionActive = true;

            try {
                return $savePoints($this->connection);
            } finally {
                $isTransactionActive = $isCalledInTransaction;
            }
        });
        $this->connection->method('createQueryBuilder')->willReturnCallback(fn (): QueryBuilder => new QueryBuilder($this->connection));
        $this->entityManager->method('isOpen')->willReturn(true);
        $this->entityManager->method('contains')->willReturn(true);
        $this->entityManager->method('getUnitOfWork')->willReturn($this->createStub(UnitOfWork::class));
        $this->classMetadata->name = Lead::class;

        $contact = new Lead();
        $contact->setId(1);
        $contact->adjustPoints(10);
        (new LeadRepository($this->managerRegistry))->saveEntity($contact, $isFlushed);

        return $contact;
    }

    private static function createDeadlockException(): DeadlockException
    {
        return new DeadlockException(self::createDriverError('Deadlock found when trying to get lock', 1213), null);
    }

    private static function createDriverError(string $message, int $code): AbstractException
    {
        return new class($message, null, $code) extends AbstractException {};
    }
}
