<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Entity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\ORM\AbstractQuery;
use Mautic\CoreBundle\Test\Doctrine\DBALMocker;
use Mautic\CoreBundle\Test\Doctrine\RepositoryConfiguratorTrait;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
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

    public function testNegatedGroupsDoNotSupplyOuterSegmentSourceContext(): void
    {
        $translator = $this->createStub(\Symfony\Contracts\Translation\TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => match ($id) {
            'mautic.lead.lead.searchcommand.list' => 'segment',
            'mautic.lead.lead.searchcommand.source' => 'segment_source',
            default => $id,
        });
        $this->repository->autowireCommonRepository($translator);
        $reflection = new \ReflectionClass(LeadRepository::class);
        $reflection->getProperty('searchSegmentIdsByAlias')->setValue($this->repository, ['a' => [10], 'b' => [20]]);
        $method = $reflection->getMethod('getSearchSegmentIdsByAlias');
        $filters = \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString('!(segment:a) segment_source:manually_removed OR segment:b');
        $this->assertSame(['a' => [10], 'b' => [20]], $method->invoke($this->repository, $filters));
        $this->assertSame(['b' => [20]], $method->invoke($this->repository, $filters, false));
        $paired = \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString('!(segment:a segment_source:manually_removed)');
        $this->assertSame(['a' => [10]], $method->invoke($this->repository, $paired));
        $this->assertSame([], $method->invoke($this->repository, $paired, false));
    }

    public function testNegatedOrGroupRetainsItsOwnSegmentSourceContext(): void
    {
        $translator = $this->createStub(\Symfony\Contracts\Translation\TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => match ($id) {
            'mautic.lead.lead.searchcommand.list' => 'segment',
            'mautic.lead.lead.searchcommand.source' => 'segment_source',
            default => $id,
        });
        $this->repository->autowireCommonRepository($translator);
        $reflection = new \ReflectionClass(LeadRepository::class);
        $reflection->getProperty('searchSegmentIdsByAlias')->setValue($this->repository, ['a' => [10]]);
        $reflection->getProperty('activeSearchSegmentIds')->setValue($this->repository, []);
        $filters = \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString('!(segment:a OR segment_source:manually_removed)');
        $reflection->getMethod('prepareSegmentSourceBranches')->invoke($this->repository, $filters);
        $this->assertSame([[10]], array_values($reflection->getProperty('sourceSegmentIds')->getValue($this->repository)));
        $reflection->getProperty('searchSegmentIdsByAlias')->setValue($this->repository, ['a' => [10], 'missing' => [0]]);
        $reflection->getProperty('sourceSegmentIds')->setValue($this->repository, []);
        $filters = \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString('!(segment:(a OR missing) OR segment_source:manually_removed)');
        $reflection->getMethod('prepareSegmentSourceBranches')->invoke($this->repository, $filters);
        $this->assertSame([[10, 0]], array_values($reflection->getProperty('sourceSegmentIds')->getValue($this->repository)));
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
}
