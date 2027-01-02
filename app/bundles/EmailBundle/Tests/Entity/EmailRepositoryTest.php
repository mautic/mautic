<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Entity;

use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Result;
use Mautic\CoreBundle\Test\Doctrine\RepositoryConfiguratorTrait;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\EmailRepository;
use Mautic\LeadBundle\Entity\DoNotContact;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EmailRepositoryTest extends TestCase
{
    use RepositoryConfiguratorTrait;

    private EmailRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = $this->configureRepository(Email::class);
        $this->connection->method('createQueryBuilder')->willReturnCallback(fn (): QueryBuilder => new QueryBuilder($this->connection));

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn (string $id): string => match ($id) {
            'mautic.email.email.searchcommand.isexpired' => 'is:expired',
            'mautic.email.email.searchcommand.ispending' => 'is:pending',
            'mautic.core.searchcommand.name'              => 'name',
            'mautic.email.email.searchcommand.subject'    => 'subject',
            default                                       => $id,
        });
        $this->repo->autowireCommonRepository($translator);

        $this->repo->autowireDispatcher($this->createStub(EventDispatcherInterface::class));
    }

    /**
     * @param int[] $variantIds
     * @param int[] $excludedListIds
     */
    #[DataProvider('dataGetEmailPendingQueryForCount')]
    public function testGetEmailPendingQueryForCount(?array $variantIds, bool $countWithMaxMin, array $excludedListIds, string $expectedQuery): void
    {
        $this->mockExcludedListIds($excludedListIds);

        $emailId         = 5;
        $listIds         = [22, 33];
        $countOnly       = true;
        $limit           = null;
        $minContactId    = null;
        $maxContactId    = null;

        $query = $this->repo->getEmailPendingQuery(
            $emailId,
            $variantIds,
            $listIds,
            $countOnly,
            $limit,
            $minContactId,
            $maxContactId,
            $countWithMaxMin
        );

        $this->assertEquals($this->replaceQueryPrefix($expectedQuery), $query->getSql());

        if ($variantIds) {
            $variantIds[] = $emailId;
        }
        $params = [
            'listIds'           => $listIds,
            'variantIds'        => $variantIds,
            'excludedListIds'   => $excludedListIds,
        ];

        $params = array_filter($params);
        $this->assertEquals($params, $query->getParameters());
    }

    /**
     * @return iterable<mixed[]>
     */
    public static function dataGetEmailPendingQueryForCount(): iterable
    {
        yield [null, false, [], "SELECT count(*) as count FROM {prefix}leads l WHERE (l.id NOT IN (SELECT dnc.lead_id FROM {prefix}lead_donotcontact dnc WHERE (dnc.lead_id = l.id) AND (dnc.channel = 'email'))) AND (NOT EXISTS (SELECT null FROM {prefix}email_stats stat WHERE (stat.lead_id = l.id) AND (stat.lead_id IS NOT NULL) AND (stat.email_id = 5))) AND (l.id NOT IN (SELECT mq.lead_id FROM {prefix}message_queue mq WHERE (mq.lead_id = l.id) AND (mq.status <> 'sent') AND (mq.channel = 'email') AND (mq.channel_id = 5))) AND (l.id IN (SELECT ll.lead_id FROM {prefix}lead_lists_leads ll WHERE (ll.lead_id = l.id) AND (ll.leadlist_id IN (:listIds)) AND (ll.manually_removed = 0))) AND (l.id NOT IN (SELECT lc.lead_id FROM {prefix}lead_categories lc INNER JOIN {prefix}emails e ON e.category_id = lc.category_id WHERE (e.id = 5) AND (lc.manually_removed = 1))) AND ((l.email IS NOT NULL) AND (l.email <> ''))"];
        yield [[6], false, [16], "SELECT count(*) as count FROM {prefix}leads l WHERE (l.id NOT IN (SELECT dnc.lead_id FROM {prefix}lead_donotcontact dnc WHERE (dnc.lead_id = l.id) AND (dnc.channel = 'email'))) AND (NOT EXISTS (SELECT null FROM {prefix}email_stats stat WHERE (stat.lead_id = l.id) AND (stat.lead_id IS NOT NULL) AND (stat.email_id IN (:variantIds)))) AND (l.id NOT IN (SELECT mq.lead_id FROM {prefix}message_queue mq WHERE (mq.lead_id = l.id) AND (mq.status <> 'sent') AND (mq.channel = 'email') AND (mq.channel_id IN (:variantIds)))) AND (l.id IN (SELECT ll.lead_id FROM {prefix}lead_lists_leads ll WHERE (ll.lead_id = l.id) AND (ll.leadlist_id IN (:listIds)) AND (ll.manually_removed = 0))) AND (l.id NOT IN (SELECT ll.lead_id FROM {prefix}lead_lists_leads ll FORCE INDEX (`PRIMARY`) WHERE ll.leadlist_id IN (:excludedListIds))) AND (l.id NOT IN (SELECT lc.lead_id FROM {prefix}lead_categories lc INNER JOIN {prefix}emails e ON e.category_id = lc.category_id WHERE (e.id = 5) AND (lc.manually_removed = 1))) AND ((l.email IS NOT NULL) AND (l.email <> ''))"];
        yield [null, true, [9, 7], "SELECT count(*) as count, MIN(l.id) as min_id, MAX(l.id) as max_id FROM {prefix}leads l WHERE (l.id NOT IN (SELECT dnc.lead_id FROM {prefix}lead_donotcontact dnc WHERE (dnc.lead_id = l.id) AND (dnc.channel = 'email'))) AND (NOT EXISTS (SELECT null FROM {prefix}email_stats stat WHERE (stat.lead_id = l.id) AND (stat.lead_id IS NOT NULL) AND (stat.email_id = 5))) AND (l.id NOT IN (SELECT mq.lead_id FROM {prefix}message_queue mq WHERE (mq.lead_id = l.id) AND (mq.status <> 'sent') AND (mq.channel = 'email') AND (mq.channel_id = 5))) AND (l.id IN (SELECT ll.lead_id FROM {prefix}lead_lists_leads ll WHERE (ll.lead_id = l.id) AND (ll.leadlist_id IN (:listIds)) AND (ll.manually_removed = 0))) AND (l.id NOT IN (SELECT ll.lead_id FROM {prefix}lead_lists_leads ll FORCE INDEX (`PRIMARY`) WHERE ll.leadlist_id IN (:excludedListIds))) AND (l.id NOT IN (SELECT lc.lead_id FROM {prefix}lead_categories lc INNER JOIN {prefix}emails e ON e.category_id = lc.category_id WHERE (e.id = 5) AND (lc.manually_removed = 1))) AND ((l.email IS NOT NULL) AND (l.email <> ''))"];
    }

    /**
     * @param int[] $excludedListIds
     */
    #[DataProvider('dataGetEmailPendingQueryForMaxMinIdCountWithMaxMinIdsDefined')]
    public function testGetEmailPendingQueryForMaxMinIdCountWithMaxMinIdsDefined(array $excludedListIds, string $expectedQuery): void
    {
        $this->mockExcludedListIds($excludedListIds);

        $emailId         = 5;
        $variantIds      = null;
        $listIds         = [22, 33];
        $countOnly       = true;
        $limit           = null;
        $minContactId    = 10;
        $maxContactId    = 1000;
        $countWithMaxMin = true;

        $query = $this->repo->getEmailPendingQuery(
            $emailId,
            $variantIds,
            $listIds,
            $countOnly,
            $limit,
            $minContactId,
            $maxContactId,
            $countWithMaxMin
        );

        $expectedParams = [
            'minContactId' => 10,
            'maxContactId' => 1000,
            'listIds'      => $listIds,
        ];

        if ([] !== $excludedListIds) {
            $expectedParams['excludedListIds'] = $excludedListIds;
        }

        $this->assertEquals($this->replaceQueryPrefix($expectedQuery), $query->getSql());
        $this->assertEquals($expectedParams, $query->getParameters());
    }

    /**
     * @return iterable<mixed[]>
     */
    public static function dataGetEmailPendingQueryForMaxMinIdCountWithMaxMinIdsDefined(): iterable
    {
        yield [[], "SELECT count(*) as count, MIN(l.id) as min_id, MAX(l.id) as max_id FROM {prefix}leads l WHERE (l.id NOT IN (SELECT dnc.lead_id FROM {prefix}lead_donotcontact dnc WHERE (dnc.lead_id = l.id) AND (dnc.channel = 'email'))) AND (NOT EXISTS (SELECT null FROM {prefix}email_stats stat WHERE (stat.lead_id = l.id) AND (stat.lead_id IS NOT NULL) AND (stat.email_id = 5))) AND (l.id NOT IN (SELECT mq.lead_id FROM {prefix}message_queue mq WHERE (mq.lead_id = l.id) AND (mq.status <> 'sent') AND (mq.channel = 'email') AND (mq.channel_id = 5))) AND (l.id IN (SELECT ll.lead_id FROM {prefix}lead_lists_leads ll WHERE (ll.lead_id = l.id) AND (ll.leadlist_id IN (:listIds)) AND (ll.manually_removed = 0))) AND (l.id NOT IN (SELECT lc.lead_id FROM {prefix}lead_categories lc INNER JOIN {prefix}emails e ON e.category_id = lc.category_id WHERE (e.id = 5) AND (lc.manually_removed = 1))) AND (l.id >= :minContactId) AND (l.id <= :maxContactId) AND ((l.email IS NOT NULL) AND (l.email <> ''))"];
        yield [[96, 98, 103], "SELECT count(*) as count, MIN(l.id) as min_id, MAX(l.id) as max_id FROM {prefix}leads l WHERE (l.id NOT IN (SELECT dnc.lead_id FROM {prefix}lead_donotcontact dnc WHERE (dnc.lead_id = l.id) AND (dnc.channel = 'email'))) AND (NOT EXISTS (SELECT null FROM {prefix}email_stats stat WHERE (stat.lead_id = l.id) AND (stat.lead_id IS NOT NULL) AND (stat.email_id = 5))) AND (l.id NOT IN (SELECT mq.lead_id FROM {prefix}message_queue mq WHERE (mq.lead_id = l.id) AND (mq.status <> 'sent') AND (mq.channel = 'email') AND (mq.channel_id = 5))) AND (l.id IN (SELECT ll.lead_id FROM {prefix}lead_lists_leads ll WHERE (ll.lead_id = l.id) AND (ll.leadlist_id IN (:listIds)) AND (ll.manually_removed = 0))) AND (l.id NOT IN (SELECT ll.lead_id FROM {prefix}lead_lists_leads ll FORCE INDEX (`PRIMARY`) WHERE ll.leadlist_id IN (:excludedListIds))) AND (l.id NOT IN (SELECT lc.lead_id FROM {prefix}lead_categories lc INNER JOIN {prefix}emails e ON e.category_id = lc.category_id WHERE (e.id = 5) AND (lc.manually_removed = 1))) AND (l.id >= :minContactId) AND (l.id <= :maxContactId) AND ((l.email IS NOT NULL) AND (l.email <> ''))"];
    }

    /**
     * @param string[] $expectedOrder
     */
    #[DataProvider('provideLimits')]
    public function testGetEmailPendingQueryWithLimitIsOrderedByContactId(bool $countOnly, ?int $limit, array $expectedOrder): void
    {
        $this->mockExcludedListIds([]);

        $query = $this->repo->getEmailPendingQuery(5, null, [22], $countOnly, $limit);

        $this->assertSame($limit, $query->getMaxResults());
        $this->assertSame($expectedOrder, $query->getQueryPart('orderBy'));
    }

    /**
     * @return iterable<string, array{bool, ?int, string[]}>
     */
    public static function provideLimits(): iterable
    {
        yield 'contacts with a limit' => [false, 50, ['l.id ASC']];
        yield 'contacts without a limit' => [false, null, []];
        yield 'count with a limit' => [true, 50, []];
    }

    public function testGetUniqueCliks(): void
    {
        $queryBuilder = $this->createMock(QueryBuilder::class);

        $queryBuilder->expects($this->once())
            ->method('select')
            ->with('SUM( tr.unique_hits) as `unique_clicks`')
            ->willReturnSelf();

        $resultMock = $this->createMock(Result::class);
        $queryBuilder->expects($this->once())
            ->method('executeQuery')
            ->willReturn($resultMock);

        $resultMock->expects($this->once())
            ->method('fetchOne')
            ->willReturn(10);

        $repository = $this->getMockBuilder(EmailRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addTrackableTablesForEmailStats'])
            ->getMock();

        $result = $repository->getUniqueClicks($queryBuilder);

        $this->assertEquals(10, $result);
    }

    public function testGetUnsubscribedCount(): void
    {
        $queryBuilder = $this->createMock(QueryBuilder::class);

        $queryBuilder->expects($this->once())
            ->method('resetQueryParts')
            ->with(['join'])
            ->willReturnSelf();

        $queryBuilder->expects($this->once())
            ->method('select')
            ->with('e.id as email_id, dnc.lead_id')
            ->willReturnSelf();

        $queryBuilder->expects($this->once())
            ->method('andWhere')
            ->with('dnc.reason='.DoNotContact::UNSUBSCRIBED)
            ->willReturnSelf();

        $resultMock = $this->createMock(Result::class);
        $queryBuilder->expects($this->once())
            ->method('executeQuery')
            ->willReturn($resultMock);

        $resultMock->expects($this->once())
            ->method('rowCount')
            ->willReturn(5);

        $repository = $this->getMockBuilder(EmailRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addDNCTableForEmails'])
            ->getMock();

        $result = $repository->getUnsubscribedCount($queryBuilder);

        $this->assertEquals(5, $result);
    }

    public function testGetSentReadNotReadCount(): void
    {
        $queryBuilder = $this->createMock(QueryBuilder::class);

        $queryBuilder->expects($this->once())
            ->method('resetQueryPart')
            ->with('groupBy')
            ->willReturnSelf();

        $queryBuilder->expects($this->once())
            ->method('resetQueryParts')
            ->with(['join'])
            ->willReturnSelf();

        $queryBuilder->expects($this->once())
            ->method('select')
            ->with('SUM( e.sent_count) as sent_count, SUM( e.read_count) as read_count')
            ->willReturnSelf();

        $resultMock = $this->createMock(Result::class);
        $queryBuilder->expects($this->once())
            ->method('executeQuery')
            ->willReturn($resultMock);

        $resultMock->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn([
                'sent_count' => '100',
                'read_count' => '60',
            ]);

        $result = $this->repo->getSentReadNotReadCount($queryBuilder);

        $this->assertSame([
            'sent_count' => 100,
            'read_count' => 60,
            'not_read'   => 40,
        ], $result);
    }

    public function testGetSentReadNotReadCountEmptyResults(): void
    {
        $queryBuilder = $this->createMock(QueryBuilder::class);

        $queryBuilder->expects($this->once())
            ->method('resetQueryPart')
            ->with('groupBy')
            ->willReturnSelf();

        $queryBuilder->expects($this->once())
            ->method('resetQueryParts')
            ->with(['join'])
            ->willReturnSelf();

        $queryBuilder->expects($this->once())
            ->method('select')
            ->with('SUM( e.sent_count) as sent_count, SUM( e.read_count) as read_count')
            ->willReturnSelf();

        $resultMock = $this->createMock(Result::class);
        $queryBuilder->expects($this->once())
            ->method('executeQuery')
            ->willReturn($resultMock);

        $resultMock->expects($this->once())
            ->method('fetchAssociative')
            ->willReturn(false);

        $result = $this->repo->getSentReadNotReadCount($queryBuilder);

        $this->assertSame([
            'read_count' => 0,
            'sent_count' => 0,
            'not_read'   => 0,
        ], $result);
    }

    /**
     * @param int[] $excludedListIds
     */
    private function mockExcludedListIds(array $excludedListIds): void
    {
        $this->result->method('fetchFirstColumn')
            ->willReturn($excludedListIds);
    }

    private function replaceQueryPrefix(string $query): string
    {
        return str_replace('{prefix}', MAUTIC_TABLE_PREFIX, $query);
    }

    public function testAddSearchCommandWhereClauseHandlesExpirationFilters(): void
    {
        $qb     = $this->connection->createQueryBuilder();
        $filter = (object) ['command' => 'is:expired', 'string' => '', 'not' => false, 'strict' => false];

        $method = new \ReflectionMethod(EmailRepository::class, 'addSearchCommandWhereClause');

        [$expr, $params] = $method->invoke($this->repo, $qb, $filter);

        $this->assertSame('(e.isPublished = :par1 AND e.publishDown IS NOT NULL AND e.publishDown <> \'\' AND e.publishDown < CURRENT_TIMESTAMP())', (string) $expr);
        $this->assertSame(['par1' => true], $params);
    }

    public function testAddSearchCommandWhereClauseHandlesPendingFilters(): void
    {
        $qb     = $this->connection->createQueryBuilder();
        $filter = (object) ['command' => 'is:pending', 'string' => '', 'not' => false, 'strict' => false];

        $method = new \ReflectionMethod(EmailRepository::class, 'addSearchCommandWhereClause');

        [$expr, $params] = $method->invoke($this->repo, $qb, $filter);

        $this->assertSame('(e.isPublished = :par1 AND e.publishUp IS NOT NULL AND e.publishUp <> \'\' AND e.publishUp > CURRENT_TIMESTAMP())', (string) $expr);
        $this->assertSame(['par1' => true], $params);
    }

    public function testGetSearchCommandsContainsExpirationFilters(): void
    {
        $commands = $this->repo->getSearchCommands();
        $this->assertContains('mautic.email.email.searchcommand.isexpired', $commands);
        $this->assertContains('mautic.email.email.searchcommand.ispending', $commands);
        $this->assertContains('mautic.core.searchcommand.name', $commands);
        $this->assertContains('mautic.email.email.searchcommand.subject', $commands);
    }

    public function testAddSearchCommandWhereClauseHandlesEmailTypeFilters(): void
    {
        $method = new \ReflectionMethod(EmailRepository::class, 'addSearchCommandWhereClause');

        $qb     = $this->connection->createQueryBuilder();
        $filter = (object) ['command' => 'mautic.email.email.searchcommand.triggered', 'string' => '', 'not' => false, 'strict' => false];

        [$expr, $params] = $method->invoke($this->repo, $qb, $filter);

        $this->assertStringStartsWith('e.emailType = :', (string) $expr);
        $this->assertSame('template', array_values($params)[0]);

        $qb     = $this->connection->createQueryBuilder();
        $filter = (object) ['command' => 'mautic.email.email.searchcommand.segment', 'string' => '', 'not' => false, 'strict' => false];

        [$expr, $params] = $method->invoke($this->repo, $qb, $filter);

        $this->assertStringStartsWith('e.emailType = :', (string) $expr);
        $this->assertSame('list', array_values($params)[0]);

        $commands = $this->repo->getSearchCommands();
        $this->assertContains('mautic.email.email.searchcommand.triggered', $commands);
        $this->assertContains('mautic.email.email.searchcommand.segment', $commands);
    }

    public function testAddSearchCommandWhereClauseHandlesNameFilter(): void
    {
        $qb     = $this->connection->createQueryBuilder();
        $filter = (object) ['command' => 'name', 'string' => 'Newsletter', 'not' => false, 'strict' => false];

        $method = new \ReflectionMethod(EmailRepository::class, 'addSearchCommandWhereClause');

        [$expr, $params] = $method->invoke($this->repo, $qb, $filter);

        $this->assertStringContainsString('e.name', (string) $expr);
        $this->assertCount(1, $params);
    }

    public function testAddSearchCommandWhereClauseHandlesSubjectFilter(): void
    {
        $qb     = $this->connection->createQueryBuilder();
        $filter = (object) ['command' => 'subject', 'string' => 'Welcome', 'not' => false, 'strict' => false];

        $method = new \ReflectionMethod(EmailRepository::class, 'addSearchCommandWhereClause');

        [$expr, $params] = $method->invoke($this->repo, $qb, $filter);

        $this->assertStringContainsString('e.subject', (string) $expr);
        $this->assertCount(1, $params);
    }
}
