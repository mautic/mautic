<?php

declare(strict_types=1);

namespace Mautic\ReportBundle\Tests\Builder;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Doctrine\DBAL\Query\Expression\ExpressionBuilder;
use Mautic\ChannelBundle\Helper\ChannelListHelper;
use Mautic\CoreBundle\Doctrine\Query\QueryBuilder;
use Mautic\CoreBundle\Test\Doctrine\MockedConnectionTrait;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\ReportBundle\Builder\MauticReportBuilder;
use Mautic\ReportBundle\Entity\Report;
use Mautic\ReportBundle\Event\ReportFilterConditionEvent;
use Mautic\ReportBundle\Event\ReportGeneratorEvent;
use Mautic\ReportBundle\Helper\RelativeDateHelper;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[AllowMockObjectsWithoutExpectations]
final class MauticReportBuilderTest extends TestCase
{
    use MockedConnectionTrait;

    /**
     * @var MockObject|Connection
     */
    private MockObject $connection;

    private ChannelListHelper $channelListHelper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection          = $this->getMockedConnection();
        $this->channelListHelper   = new ChannelListHelper($this->createStub(EventDispatcher::class), $this->createStub(Translator::class));

        $this->connection->method('createQueryBuilder')->willReturnOnConsecutiveCalls(
            new QueryBuilder($this->connection),
            new QueryBuilder($this->connection),
            new QueryBuilder($this->connection),
        );
        $this->connection->method('createExpressionBuilder')->willReturn(new ExpressionBuilder($this->connection));
        $this->connection->method('quote')->willReturnMap([['', "''"]]);
    }

    public function testColumnSanitization(): void
    {
        $report = new Report();
        $report->setColumns(['a.b', 'b.c']);
        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => ['a.b' => [], 'b.c' => []],
        ]);
        $this->assertSame('SELECT `a`.`b`, `b`.`c`', $query->getSql());
    }

    public function testFiltersWithEmptyAndNotEmptyDateTypes(): void
    {
        $report = $this->buildReportWithFilters([
            $this->buildFilter('a.emptyDate', 'empty'),
            $this->buildFilter('a.notEmptyDate', 'notEmpty'),
            $this->buildFilter('a.emptyDateTime', 'empty'),
            $this->buildFilter('a.notEmptyDateTime', 'notEmpty'),
            $this->buildFilter('a.emptyString', 'empty'),
            $this->buildFilter('a.notEmptyString', 'notEmpty'),
        ]);
        $query = $this->buildQueryWithFilters($report, [
            'a.emptyDate'        => $this->buildFilterDefinition('Empty date', 'date', 'emptyDate'),
            'a.notEmptyDate'     => $this->buildFilterDefinition('Not empty date', 'date', 'notEmptyDate'),
            'a.emptyDateTime'    => $this->buildFilterDefinition('Empty date time', 'datetime', 'emptyDateTime'),
            'a.notEmptyDateTime' => $this->buildFilterDefinition('Not empty date time', 'datetime', 'notEmptyDateTime'),
            'a.emptyString'      => $this->buildFilterDefinition('Empty string', 'string', 'emptyString'),
            'a.notEmptyString'   => $this->buildFilterDefinition('Not empty string', 'string', 'notEmptyString'),
        ]);
        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT
                `a`.`someField`
            WHERE
                (a.emptyDate IS NULL)
                AND (a.notEmptyDate IS NOT NULL)
                AND (a.emptyDateTime IS NULL)
                AND (a.notEmptyDateTime IS NOT NULL)
                AND ((a.emptyString IS NULL) OR (a.emptyString = ''))
                AND (a.notEmptyString IS NOT NULL) AND (a.notEmptyString <> '')
        ")), $query->getSql());
    }

    public function testFiltersWithEmptyAndNotEmptyDateTypes2(): void
    {
        $report = new Report();
        $report->setColumns(['a.someField']);
        $report->setFilters([
            [
                'column'    => 'a.notEqualString',
                'glue'      => 'and',
                'value'     => '',
                'condition' => 'neq',
            ],
        ]);
        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => ['a.someField' => []],
            'filters' => [
                'a.notEqualString' => [
                    'label' => 'Not equal string',
                    'type'  => 'string',
                    'alias' => 'notEqualString',
                ],
            ],
        ]);
        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `a`.`someField` WHERE (a.notEqualString IS NULL) OR (a.notEqualString <> :i0canotEqualString)
        ')), $query->getSql());
    }

    public function testEmptyOrFilterValueDoesNotCreateEmptyOrGroup(): void
    {
        $report = $this->buildReportWithFilters([
            $this->buildFilter('a.isPublished', 'eq', '1'),
            $this->buildFilter('a.name', 'contains', '', 'or'),
        ]);
        $query = $this->buildQueryWithFilters($report, $this->buildPublishedAndNameFilterDefinitions());

        $this->assertSame('SELECT `a`.`someField` WHERE a.isPublished = :i0caisPublished', $query->getSql());
    }

    public function testOrFiltersKeepRemainingAndGroup(): void
    {
        $report = $this->buildReportWithFilters([
            $this->buildFilter('a.isPublished', 'eq', '1'),
            $this->buildFilter('a.name', 'contains', 'John', 'or'),
            $this->buildFilter('a.email', 'contains', 'example.com'),
        ]);
        $query = $this->buildQueryWithFilters($report, [
            'a.isPublished' => $this->buildFilterDefinition('Is published', 'bool', 'isPublished'),
            'a.name'        => $this->buildFilterDefinition('Name', 'string', 'name'),
            'a.email'       => $this->buildFilterDefinition('Email', 'email', 'email'),
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `a`.`someField` WHERE (a.isPublished = :i0caisPublished) OR ((a.name LIKE :i1caname) AND (a.email LIKE :i2caemail))
        ')), $query->getSql());
    }

    public function testSingleOrGroupIsAppliedWithoutExtraOrExpression(): void
    {
        $report = $this->buildReportWithFilters([
            $this->buildFilter('a.isPublished', 'eq', '1'),
            $this->buildFilter('a.reset', 'eq', '2', 'or'),
        ]);
        $query = $this->buildQueryWithFilters($report, [
            'a.isPublished' => $this->buildFilterDefinition('Is published', 'bool', 'isPublished'),
            'a.reset'       => $this->buildFilterDefinition('Reset', 'bool', 'reset'),
        ]);

        $this->assertSame('SELECT `a`.`someField` WHERE a.isPublished = :i0caisPublished', $query->getSql());
    }

    public function testRelativeDateFiltersAreResolvedWhenParametersAreBound(): void
    {
        $report = $this->buildReportWithFilters([
            $this->buildFilter('a.createdAt', 'gte', '-2 days 12:34:56'),
            $this->buildFilter('a.publishDate', 'lt', '+1week'),
            $this->buildFilter('a.updatedAt', 'lte', 'today'),
            $this->buildFilter('a.name', 'contains', 'today'),
        ]);
        $query = $this->buildQueryWithFilters($report, [
            'a.createdAt'   => $this->buildFilterDefinition('Created at', 'datetime', 'createdAt'),
            'a.publishDate' => $this->buildFilterDefinition('Publish date', 'date', 'publishDate'),
            'a.updatedAt'   => $this->buildFilterDefinition('Updated at', 'datetime', 'updatedAt'),
            'a.name'        => $this->buildFilterDefinition('Name', 'string', 'name'),
        ]);

        $this->assertSame(
            RelativeDateHelper::resolveInstant('-2 days 12:34:56', false),
            $query->getParameters()['i0cacreatedAt']
        );
        $this->assertSame(
            RelativeDateHelper::resolveRange('+1week', true)['start'],
            $query->getParameters()['i1capublishDate']
        );
        $this->assertSame(
            RelativeDateHelper::resolveRange('today', false)['end'],
            $query->getParameters()['i2caupdatedAt']
        );
        $this->assertSame('%today%', $query->getParameters()['i3caname']);
    }

    public function testRelativeDatetimeEqualityUsesTheWholePeriod(): void
    {
        $report                      = $this->buildReportWithFilters([$this->buildFilter('a.createdAt', 'eq', 'this week')]);
        $filterDefinition            = $this->buildFilterDefinition('Created at', 'datetime', 'createdAt');
        $filterDefinition['formula'] = 'DATE(a.createdAt)';
        $query                       = $this->buildQueryWithFilters($report, [
            'a.createdAt' => $filterDefinition,
        ]);
        $range = RelativeDateHelper::resolveRange('this week', false);

        $this->assertSame(
            'SELECT `a`.`someField` WHERE (DATE(a.createdAt) >= :i0cacreatedAtStart) AND (DATE(a.createdAt) <= :i0cacreatedAtEnd)',
            $query->getSQL()
        );
        $this->assertSame($range['start'], $query->getParameters()['i0cacreatedAtStart']);
        $this->assertSame($range['end'], $query->getParameters()['i0cacreatedAtEnd']);
    }

    public function testRelativeDatetimeInequalityExcludesTheWholePeriod(): void
    {
        $report = $this->buildReportWithFilters([$this->buildFilter('a.createdAt', 'neq', 'today')]);
        $query  = $this->buildQueryWithFilters($report, [
            'a.createdAt' => $this->buildFilterDefinition('Created at', 'datetime', 'createdAt'),
        ]);

        $this->assertSame(
            'SELECT `a`.`someField` WHERE (a.createdAt IS NULL) OR (a.createdAt < :i0cacreatedAtStart) OR (a.createdAt > :i0cacreatedAtEnd)',
            $query->getSQL()
        );
    }

    #[DataProvider('provideAnniversaryOperators')]
    public function testRelativeAnniversaryPreservesOperator(string $condition, string $sqlOperator): void
    {
        $report = $this->buildReportWithFilters([$this->buildFilter('a.createdAt', $condition, 'birthday +2days')]);
        $query  = $this->buildQueryWithFilters($report, [
            'a.createdAt' => $this->buildFilterDefinition('Created at', 'datetime', 'createdAt'),
        ]);

        $this->assertStringContainsString("DATE_FORMAT(a.createdAt, '%m-%d') {$sqlOperator} :i0cacreatedAt", $query->getSQL());
        $this->assertSame(RelativeDateHelper::resolveAnniversary('birthday +2days'), $query->getParameters()['i0cacreatedAt']);
        $this->assertMatchesRegularExpression('/^\d{2}-\d{2}$/', $query->getParameters()['i0cacreatedAt']);
    }

    public static function provideAnniversaryOperators(): \Generator
    {
        yield 'equal' => ['eq', '='];
        yield 'not equal' => ['neq', '<>'];
        yield 'greater than' => ['gt', '>'];
        yield 'greater than or equal' => ['gte', '>='];
        yield 'less than' => ['lt', '<'];
        yield 'less than or equal' => ['lte', '<='];
    }

    #[DataProvider('provideEmptyAnniversaryOperators')]
    public function testEmptyAnniversaryOperatorsUseTheUnderlyingColumn(string $condition, string $sql): void
    {
        $report = $this->buildReportWithFilters([$this->buildFilter('a.createdAt', $condition, 'birthday')]);
        $query  = $this->buildQueryWithFilters($report, [
            'a.createdAt' => $this->buildFilterDefinition('Created at', 'datetime', 'createdAt'),
        ]);

        $this->assertSame($sql, $query->getSQL());
        $this->assertSame([], $query->getParameters());
    }

    public static function provideEmptyAnniversaryOperators(): \Generator
    {
        yield 'empty' => ['empty', 'SELECT `a`.`someField` WHERE a.createdAt IS NULL'];
        yield 'not empty' => ['notEmpty', 'SELECT `a`.`someField` WHERE a.createdAt IS NOT NULL'];
    }

    public function testRelativeAnniversaryUsesFilterFormula(): void
    {
        $report                      = $this->buildReportWithFilters([$this->buildFilter('a.createdAt', 'eq', 'birthday')]);
        $filterDefinition            = $this->buildFilterDefinition('Created at', 'datetime', 'createdAt');
        $filterDefinition['formula'] = 'DATE(a.createdAt)';
        $query                       = $this->buildQueryWithFilters($report, ['a.createdAt' => $filterDefinition]);

        $this->assertStringContainsString("DATE_FORMAT(DATE(a.createdAt), '%m-%d') = :i0cacreatedAt", $query->getSQL());
    }

    public function testStringComparisonDoesNotResolveRelativeDatetime(): void
    {
        $report = $this->buildReportWithFilters([$this->buildFilter('a.createdAt', 'like', 'today')]);
        $query  = $this->buildQueryWithFilters($report, [
            'a.createdAt' => $this->buildFilterDefinition('Created at', 'datetime', 'createdAt'),
        ]);

        $this->assertSame('%today%', $query->getParameters()['i0cacreatedAt']);
    }

    public function testGroupByWithCountOmitsNonGroupedSelectColumns(): void
    {
        // ph.id is selected for display next to COUNT(ph.id). It must stay in
        // SELECT, aggregate-safe, so the template keeps the alias it renders,
        // without joining GROUP BY and changing the aggregate's grouping level.
        // The id shows only when the group holds a single distinct one.
        $report = new Report();
        $report->setColumns(['ph.url_title', 'ph.url', 'ph.id']);
        $report->setGroupBy(['ph.url', 'ph.url_title']);
        $report->setAggregators([
            [
                'column'   => 'ph.id',
                'function' => 'COUNT',
            ],
        ]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'ph.url_title' => [],
                'ph.url'       => [],
                'ph.id'        => [],
            ],
            'groupBy' => ['ph.url', 'ph.url_title'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `ph`.`url_title`, `ph`.`url`, CASE WHEN COUNT(DISTINCT `ph`.`id`) = 1 AND COUNT(*) = COUNT(`ph`.`id`) THEN MAX(`ph`.`id`) END, COUNT(ph.id) AS \'COUNT ph.id\' GROUP BY ph.url, ph.url_title
        ')), $query->getSql());
    }

    public function testGroupByCompletesMissingSelectColumnInsteadOfDroppingIt(): void
    {
        $report = new Report();
        $report->setColumns(['ph.url', 'p.title']);
        $report->setGroupBy(['ph.url']);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'ph.url'  => [],
                'p.title' => [],
            ],
            'groupBy' => ['ph.url'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `ph`.`url`, `p`.`title` GROUP BY ph.url, p.title
        ')), $query->getSql());
    }

    public function testGroupByCompletesFunctionallyDependentSelectColumn(): void
    {
        $report = new Report();
        $report->setColumns(['e.id', 'e.subject']);
        $report->setGroupBy(['e.id']);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'e.id'      => [],
                'e.subject' => [],
            ],
            'groupBy' => ['e.id'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `e`.`id`, `e`.`subject` GROUP BY e.id, e.subject
        ')), $query->getSql());
    }

    public function testGroupByCompletesMissingOrderByColumn(): void
    {
        $report = new Report();
        $report->setColumns(['ph.url']);
        $report->setGroupBy(['ph.url']);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'ph.url' => [],
            ],
            'order'   => ['p.title', 'DESC'],
            'groupBy' => ['ph.url'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `ph`.`url` GROUP BY ph.url, p.title ORDER BY p.title DESC
        ')), $query->getSql());
    }

    public function testGroupByKeepsAggregatorTargetOutOfGroupByWhenOrdered(): void
    {
        $report = new Report();
        $report->setColumns(['ph.url']);
        $report->setGroupBy(['ph.url']);
        $report->setAggregators([
            [
                'column'   => 'ph.id',
                'function' => 'COUNT',
            ],
        ]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'ph.url' => [],
            ],
            'order'   => ['ph.id', 'DESC'],
            'groupBy' => ['ph.url'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `ph`.`url`, COUNT(ph.id) AS \'COUNT ph.id\' GROUP BY ph.url ORDER BY CASE WHEN COUNT(DISTINCT `ph`.`id`) = 1 AND COUNT(*) = COUNT(`ph`.`id`) THEN MAX(`ph`.`id`) END DESC
        ')), $query->getSql());
    }

    public function testGroupByDeduplicatesColumnsPreRegisteredByListener(): void
    {
        $report = new Report();
        $report->setColumns(['ph.url']);
        $report->setGroupBy(['ph.url']);

        // Report subscribers may register GROUP BY columns of their own before the
        // builder runs; the builder's own GROUP BY must merge with them, not append
        // a second copy of the same column.
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ReportGeneratorEvent::class,
            function (ReportGeneratorEvent $event): void {
                $event->getQueryBuilder()->addGroupBy('ph.url');
            }
        );

        $builder = new MauticReportBuilder($dispatcher, $this->connection, $report, $this->channelListHelper);
        $query   = $builder->getQuery([
            'columns' => [
                'ph.url' => [],
            ],
            'groupBy' => ['ph.url'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `ph`.`url` GROUP BY ph.url
        ')), $query->getSql());
    }

    public function testGroupByCompletesBaseColumnsOfFormulaSelect(): void
    {
        $report = new Report();
        $report->setColumns(['ph.url', 'ph.date_hit']);
        $report->setGroupBy(['ph.url']);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'ph.url'      => [],
                'ph.date_hit' => ['formula' => 'DATE(ph.date_hit)'],
            ],
            'groupBy' => ['ph.url'],
        ]);

        // The formula stays in SELECT; its base column is what gets grouped.
        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `ph`.`url`, DATE(ph.date_hit) GROUP BY ph.url, ph.date_hit
        ')), $query->getSql());
    }

    public function testGroupByDoesNotDuplicateQuotedVariantOfGroupedColumn(): void
    {
        $report = new Report();
        $report->setColumns(['ph.url']);
        $report->setGroupBy(['ph.url']);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'ph.url' => ['groupByFormula' => '`ph`.`url`'],
            ],
            'order'   => ['ph.url', 'ASC'],
            'groupBy' => ['ph.url'],
        ]);

        // ORDER BY ph.url is already covered by the (quoted) GROUP BY expression.
        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `ph`.`url` GROUP BY `ph`.`url` ORDER BY ph.url ASC
        ')), $query->getSql());
    }

    public function testGroupByDoesNotPullAggregateArgumentsOrOrderByAggregates(): void
    {
        $report = new Report();
        $report->setColumns(['ph.url', 't.hits']);
        $report->setGroupBy(['ph.url']);
        $report->setAggregators([
            [
                'column'   => 'ph.id',
                'function' => 'COUNT',
            ],
        ]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'ph.url' => [],
                't.hits' => ['formula' => 'MAX(t.hits)'],
            ],
            'order'   => ['COUNT(ph.id)', 'DESC'],
            'groupBy' => ['ph.url'],
        ]);

        // MAX(t.hits) is already aggregated, so t.hits must not be grouped; the
        // COUNT(ph.id) sort column is an aggregator expression, not a column.
        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `ph`.`url`, MAX(t.hits), COUNT(ph.id) AS \'COUNT ph.id\' GROUP BY ph.url ORDER BY COUNT(ph.id) DESC
        ')), $query->getSql());
    }

    public function testDisplayedAggregatorColumnStaysInSelectAggregateSafe(): void
    {
        // Emails Sent report grouped by a contact field, showing the email name
        // and id next to a COUNT on the email id. The displayed e.id must stay
        // in SELECT as e_id, the alias the template renders, or the grouped
        // report crashes on the missing e_id key. It must not join GROUP BY,
        // or COUNT(e.id) would count per email id instead of per group, and
        // the id shows only when the group holds a single distinct one.
        $report = new Report();
        $report->setColumns(['e.name', 'e.id']);
        $report->setGroupBy(['l.email']);
        $report->setAggregators([
            [
                'column'   => 'e.id',
                'function' => 'COUNT',
            ],
        ]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'e.name'  => ['alias' => 'e_name'],
                'e.id'    => ['alias' => 'e_id'],
                'l.email' => [],
            ],
            'groupBy' => ['l.email'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT `e`.`name` AS e_name, CASE WHEN COUNT(DISTINCT `e`.`id`) = 1 AND COUNT(*) = COUNT(`e`.`id`) THEN MAX(`e`.`id`) END AS e_id, COUNT(e.id) AS 'COUNT e.id' GROUP BY l.email, e.name
        ")), $query->getSql());
    }

    public function testDisplayedFormulaAggregatorColumnKeepsOriginalGrouping(): void
    {
        // Emails Sent report grouped by email name, showing the Unique clicks
        // formula column next to a COUNT on it. The formula's base column
        // (tr.unique_hits) must not join GROUP BY through the completion pass,
        // or rows with differing click values split the count. The formula
        // stays in SELECT aggregate-safe under its alias instead.
        $report = new Report();
        $report->setColumns(['e.name', 'unique_hits']);
        $report->setGroupBy(['e.name']);
        $report->setAggregators([
            [
                'column'   => 'unique_hits',
                'function' => 'COUNT',
            ],
        ]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'e.name'      => ['alias' => 'e_name'],
                'unique_hits' => [
                    'alias'   => 'unique_hits',
                    'formula' => 'IFNULL(tr.unique_hits, 0)',
                ],
            ],
            'groupBy' => ['e.name'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT `e`.`name` AS e_name, CASE WHEN COUNT(DISTINCT IFNULL(tr.unique_hits, 0)) = 1 AND COUNT(*) = COUNT(IFNULL(tr.unique_hits, 0)) THEN MAX(IFNULL(tr.unique_hits, 0)) END AS unique_hits, COUNT(IFNULL(tr.unique_hits, 0)) AS 'COUNT unique_hits' GROUP BY e.name
        ")), $query->getSql());
    }

    public function testSavedSortOnDisplayedFormulaAggregatorColumnUsesAlias(): void
    {
        // Same Unique clicks shape, but the report's saved sort is on that
        // column. ORDER BY must use the selected alias: the raw formula is
        // not grouped, so MySQL rejects it under ONLY_FULL_GROUP_BY, and
        // grouping by it would split the count into one row per click value.
        $report = new Report();
        $report->setColumns(['e.name', 'unique_hits']);
        $report->setGroupBy(['e.name']);
        $report->setTableOrder([
            [
                'column'    => 'unique_hits',
                'direction' => 'DESC',
            ],
        ]);
        $report->setAggregators([
            [
                'column'   => 'unique_hits',
                'function' => 'COUNT',
            ],
        ]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'e.name'      => ['alias' => 'e_name'],
                'unique_hits' => [
                    'alias'   => 'unique_hits',
                    'formula' => 'IFNULL(tr.unique_hits, 0)',
                ],
            ],
            'groupBy' => ['e.name'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT `e`.`name` AS e_name, CASE WHEN COUNT(DISTINCT IFNULL(tr.unique_hits, 0)) = 1 AND COUNT(*) = COUNT(IFNULL(tr.unique_hits, 0)) THEN MAX(IFNULL(tr.unique_hits, 0)) END AS unique_hits, COUNT(IFNULL(tr.unique_hits, 0)) AS 'COUNT unique_hits' GROUP BY e.name ORDER BY unique_hits DESC
        ")), $query->getSql());
    }

    public function testSortByAliasOfDisplayedAggregatorColumnDoesNotGroupByAlias(): void
    {
        // Sorting by the selected alias must not pull the alias into GROUP BY:
        // grouping by the displayed id value would split the aggregate.
        $report = new Report();
        $report->setColumns(['e.name', 'e.id']);
        $report->setGroupBy(['l.email']);
        $report->setAggregators([
            [
                'column'   => 'e.id',
                'function' => 'COUNT',
            ],
        ]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'e.name'  => ['alias' => 'e_name'],
                'e.id'    => ['alias' => 'e_id'],
                'l.email' => [],
            ],
            'order'   => ['e_id', 'DESC'],
            'groupBy' => ['l.email'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT `e`.`name` AS e_name, CASE WHEN COUNT(DISTINCT `e`.`id`) = 1 AND COUNT(*) = COUNT(`e`.`id`) THEN MAX(`e`.`id`) END AS e_id, COUNT(e.id) AS 'COUNT e.id' GROUP BY l.email, e.name ORDER BY e_id DESC
        ")), $query->getSql());
    }

    public function testSortOnGroupByFormulaColumnUsesAlias(): void
    {
        // Grouped by DATE(es.date_sent) via groupByFormula; a saved sort on the
        // raw column would be rejected under ONLY_FULL_GROUP_BY, so it must
        // order by the selected alias.
        $report = new Report();
        $report->setColumns(['e.name', 'es.date_sent']);
        $report->setGroupBy(['es.date_sent']);
        $report->setTableOrder([
            [
                'column'    => 'es.date_sent',
                'direction' => 'DESC',
            ],
        ]);
        $report->setAggregators([
            [
                'column'   => 'es.date_sent',
                'function' => 'COUNT',
            ],
        ]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'e.name'       => ['alias' => 'e_name'],
                'es.date_sent' => ['alias' => 'date_sent', 'groupByFormula' => 'DATE(es.date_sent)'],
            ],
            'groupBy' => ['es.date_sent'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT `e`.`name` AS e_name, DATE(es.date_sent) AS date_sent, COUNT(es.date_sent) AS 'COUNT es.date_sent' GROUP BY DATE(es.date_sent), e.name ORDER BY date_sent DESC
        ")), $query->getSql());
    }

    public function testSortExpressionsWithCommasAndParenthesesAreRewritten(): void
    {
        // A listener may register several sorts in one ORDER BY part, and a
        // sort may wrap the formula in parentheses; both must still resolve
        // to the selected alias instead of the raw ungrouped expression.
        $report = new Report();
        $report->setColumns(['e.name', 'e.id', 'unique_hits']);
        $report->setGroupBy(['l.email']);
        $report->setAggregators([
            [
                'column'   => 'e.id',
                'function' => 'COUNT',
            ],
            [
                'column'   => 'unique_hits',
                'function' => 'COUNT',
            ],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ReportGeneratorEvent::class,
            function (ReportGeneratorEvent $event): void {
                $event->getQueryBuilder()->addOrderBy('(IFNULL(tr.unique_hits, 0))', 'DESC');
                $event->getQueryBuilder()->addOrderBy('e.id DESC, e.name', 'ASC');
            }
        );

        $builder = new MauticReportBuilder($dispatcher, $this->connection, $report, $this->channelListHelper);
        $query   = $builder->getQuery([
            'columns' => [
                'e.name'      => ['alias' => 'e_name'],
                'e.id'        => ['alias' => 'e_id'],
                'l.email'     => [],
                'unique_hits' => [
                    'alias'   => 'unique_hits',
                    'formula' => 'IFNULL(tr.unique_hits, 0)',
                ],
            ],
            'groupBy' => ['l.email'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT `e`.`name` AS e_name, CASE WHEN COUNT(DISTINCT `e`.`id`) = 1 AND COUNT(*) = COUNT(`e`.`id`) THEN MAX(`e`.`id`) END AS e_id, CASE WHEN COUNT(DISTINCT IFNULL(tr.unique_hits, 0)) = 1 AND COUNT(*) = COUNT(IFNULL(tr.unique_hits, 0)) THEN MAX(IFNULL(tr.unique_hits, 0)) END AS unique_hits, COUNT(e.id) AS 'COUNT e.id', COUNT(IFNULL(tr.unique_hits, 0)) AS 'COUNT unique_hits' GROUP BY l.email, e.name ORDER BY unique_hits DESC, e_id DESC, e.name ASC
        ")), $query->getSql());
    }

    public function testSortByAggregatorHeaderDoesNotPolluteGroupBy(): void
    {
        // Clicking the COUNT header sorts by the aggregate alias
        // (`COUNT e.id`); the bare function name must not be completed
        // into GROUP BY.
        $report = new Report();
        $report->setColumns(['e.name', 'e.id']);
        $report->setGroupBy(['l.email']);
        $report->setAggregators([
            [
                'column'   => 'e.id',
                'function' => 'COUNT',
            ],
        ]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'e.name'  => ['alias' => 'e_name'],
                'e.id'    => ['alias' => 'e_id'],
                'l.email' => [],
            ],
            'order' => ['`COUNT e.id`', 'DESC'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT `e`.`name` AS e_name, CASE WHEN COUNT(DISTINCT `e`.`id`) = 1 AND COUNT(*) = COUNT(`e`.`id`) THEN MAX(`e`.`id`) END AS e_id, COUNT(e.id) AS 'COUNT e.id' GROUP BY l.email, e.name ORDER BY `COUNT e.id` DESC
        ")), $query->getSql());
    }

    public function testSuffixFormulaAggregatorColumnStaysAggregateSafe(): void
    {
        // Ratio columns carry a % suffix around the displayed value; the
        // aggregate-safe wrapper goes inside the CONCAT.
        $report = new Report();
        $report->setColumns(['e.name', 'read_ratio']);
        $report->setGroupBy(['e.name']);
        $report->setAggregators([
            [
                'column'   => 'read_ratio',
                'function' => 'AVG',
            ],
        ]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'e.name'     => ['alias' => 'e_name'],
                'read_ratio' => [
                    'alias'   => 'read_ratio',
                    'formula' => 'IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), 0)',
                    'suffix'  => '%',
                ],
            ],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT `e`.`name` AS e_name, CONCAT('', CASE WHEN COUNT(DISTINCT IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), 0)) = 1 AND COUNT(*) = COUNT(IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), 0)) THEN MAX(IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), 0)) END,'%') AS read_ratio, AVG(IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), 0)) AS 'AVG read_ratio' GROUP BY e.name
        ")), $query->getSql());
    }

    public function testSavedSortOnNonDisplayedAggregatorAndGroupedDateColumns(): void
    {
        $report = new Report();
        $report->setColumns(['e.name']);
        $report->setGroupBy(['es.date_sent']);
        $report->setTableOrder([
            ['column' => 'e.id', 'direction' => 'DESC'],
            ['column' => 'es.date_sent', 'direction' => 'ASC'],
        ]);
        $report->setAggregators([
            [
                'column'   => 'e.id',
                'function' => 'COUNT',
            ],
        ]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'e.name'       => ['alias' => 'e_name'],
                'e.id'         => ['alias' => 'e_id'],
                'es.date_sent' => ['alias' => 'date_sent', 'groupByFormula' => 'DATE(es.date_sent)'],
            ],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT `e`.`name` AS e_name, COUNT(e.id) AS 'COUNT e.id' GROUP BY DATE(es.date_sent), e.name ORDER BY CASE WHEN COUNT(DISTINCT `e`.`id`) = 1 AND COUNT(*) = COUNT(`e`.`id`) THEN MAX(`e`.`id`) END DESC, DATE(es.date_sent) ASC
        ")), $query->getSql());
    }

    public function testListenerSelectColumnsDriveDisplayedSortFields(): void
    {
        // A listener supplying its own SELECT columns leaves the entity
        // columns undisplayed: $fields must come from the listener columns
        // (and always be initialized), or the hidden-sort pass throws and
        // treats displayed columns as hidden.
        $report = new Report();
        $report->setColumns(['e.name']);
        $report->setGroupBy(['l.email']);
        $report->setTableOrder([
            [
                'column'    => 'e.id',
                'direction' => 'DESC',
            ],
        ]);
        $report->setAggregators([
            [
                'column'   => 'e.id',
                'function' => 'COUNT',
            ],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ReportGeneratorEvent::class,
            function (ReportGeneratorEvent $event): void {
                $event->setSelectColumns(['e.name AS e_name', 'e.id AS e_id']);
                $event->getQueryBuilder()->select('e.name AS e_name', 'e.id AS e_id');
            }
        );

        $builder = new MauticReportBuilder($dispatcher, $this->connection, $report, $this->channelListHelper);
        $query   = $builder->getQuery([
            'columns' => [
                'e.name'  => ['alias' => 'e_name'],
                'e.id'    => ['alias' => 'e_id'],
                'l.email' => [],
            ],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT e.name AS e_name, e.id AS e_id, COUNT(e.id) AS 'COUNT e.id' GROUP BY l.email ORDER BY e_id DESC
        ")), $query->getSql());
    }

    public function testGroupByIgnoresIdentifiersInsideCorrelatedSubqueryFormulas(): void
    {
        $report = new Report();
        $report->setColumns(['e.id', 'unsubscribed_ratio']);
        $report->setGroupBy(['e.id']);

        // Shape of the email ratio columns: a correlated subquery with its own
        // aggregate over the do-not-contact table.
        $formula = "IFNULL((SELECT ROUND((SUM(IF(dnc.id IS NOT NULL AND dnc.channel_id=e.id AND dnc.reason=1, 1, 0))/e.sent_count)*100, 1) FROM lead_donotcontact dnc), '0.0')";

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'e.id'                => [],
                'unsubscribed_ratio' => ['formula' => $formula],
            ],
            'groupBy' => ['e.id'],
        ]);

        // Nothing from inside the correlated subquery may leak into the outer
        // GROUP BY: its identifiers are aggregated or already covered by the
        // outer grouping key.
        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT `e`.`id`, {$formula} GROUP BY e.id
        ")), $query->getSql());
    }

    public function testGroupByIgnoresDoubleQuotedStringLiteralsInFormulas(): void
    {
        $report = new Report();
        $report->setColumns(['e.id', 'focus_views']);
        $report->setGroupBy(['e.id']);

        // Shape of the FocusBundle report columns: a CASE expression whose
        // condition compares a column to a double-quoted string literal.
        $formula = 'CASE WHEN fs.type = "view" THEN 1 ELSE 0 END';

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'e.id'        => [],
                'focus_views' => ['formula' => $formula],
            ],
            'groupBy' => ['e.id'],
        ]);

        // The contents of the double-quoted literal ("view") are a string, not
        // a column: only the CASE's real column reference may be completed into
        // the outer GROUP BY.
        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', "
            SELECT `e`.`id`, {$formula} GROUP BY e.id, fs.type
        ")), $query->getSql());
    }

    public function testGroupByStripDoesNotSwallowSubqueryAfterDoubleQuotedLiteral(): void
    {
        $report = new Report();
        $report->setColumns(['e.id', 'hit_count']);
        $report->setGroupBy(['e.id']);

        // Shape of the FocusBundle hit_count column: the CASE condition's
        // double-quoted literal is followed by a parenthesized subquery that
        // itself contains GROUP BY. A strip pattern that spans from one
        // double-quoted literal to the next would swallow the subquery's
        // opening parenthesis, and its GROUP BY keywords would then leak into
        // the outer GROUP BY as identifiers (invalid SQL).
        $formula = 'CASE WHEN fs.type = "view" THEN (
                        SELECT COUNT(fs2.id)
                        FROM test_focus_stats fs2
                        WHERE fs2.type = "view"
                        AND fs2.focus_id = fs.focus_id
                        GROUP BY fs2.focus_id
                    ) ELSE MAX(fs.hits) END';

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'e.id'       => [],
                'hit_count'  => ['formula' => $formula],
            ],
            'groupBy' => ['e.id'],
        ]);

        // The CASE's base column is completed; nothing from the subquery scope is.
        $this->assertSame(
            trim(preg_replace('/\s{2,}/', ' ', "
            SELECT `e`.`id`, {$formula} GROUP BY e.id, fs.type
        ")),
            trim(preg_replace('/\s{2,}/', ' ', $query->getSql()))
        );
    }

    public function testFormulaGroupedDisplayedAggregatorDoesNotRefineGrouping(): void
    {
        // Grouped by the Unique clicks formula itself: completing GROUP BY
        // with its base column would split NULL from 0 and change COUNT.
        $report = new Report();
        $report->setColumns(['unique_hits']);
        $report->setGroupBy(['unique_hits']);
        $report->setAggregators([['column' => 'unique_hits', 'function' => 'COUNT']]);

        $query = $this->buildBuilder($report)->getQuery([
            'columns' => [
                'unique_hits' => ['alias' => 'unique_hits', 'formula' => 'IFNULL(tr.unique_hits, 0)'],
            ],
        ]);

        $this->assertSame(
            "SELECT IFNULL(tr.unique_hits, 0) AS unique_hits, COUNT(IFNULL(tr.unique_hits, 0)) AS 'COUNT unique_hits' GROUP BY IFNULL(tr.unique_hits, 0)",
            $query->getSql()
        );
    }

    public function testGroupedDateWithoutAliasSortsByGroupingExpression(): void
    {
        // Most date definitions carry no alias; the saved sort must still
        // order by DATE(...) instead of pulling the raw timestamp into
        // GROUP BY and splitting the date groups.
        $report = new Report();
        $report->setColumns(['es.date_sent']);
        $report->setGroupBy(['es.date_sent']);
        $report->setTableOrder([['column' => 'es.date_sent', 'direction' => 'DESC']]);
        $report->setAggregators([['column' => 'e.id', 'function' => 'COUNT']]);

        $query = $this->buildBuilder($report)->getQuery([
            'columns' => [
                'es.date_sent' => ['groupByFormula' => 'DATE(es.date_sent)'],
                'e.id'         => ['alias' => 'e_id'],
            ],
        ]);

        $this->assertSame(
            "SELECT DATE(es.date_sent), COUNT(e.id) AS 'COUNT e.id' GROUP BY DATE(es.date_sent) ORDER BY DATE(es.date_sent) DESC",
            $query->getSql()
        );
    }

    public function testChannelColumnGroupingAggregationAndSorts(): void
    {
        $columns = [
            'l.email'      => ['alias' => 'email'],
            'channel.name' => [
                'alias'       => 'channel_name',
                'channelData' => [
                    'email' => ['prefix' => 'email', 'column' => 'e.name'],
                    'sms'   => ['prefix' => 'sms', 'column' => 's.name'],
                ],
            ],
        ];
        $case = 'CASE WHEN e.name IS NOT NULL THEN e.name WHEN s.name IS NOT NULL THEN s.name ELSE NULL END';

        // Grouped by the virtual channel column: group, count and sort by
        // the CASE that resolves it, never by channel.name itself.
        $report = new Report();
        $report->setColumns(['channel.name']);
        $report->setGroupBy(['channel.name']);
        $report->setTableOrder([['column' => 'channel.name', 'direction' => 'DESC']]);
        $report->setAggregators([['column' => 'channel.name', 'function' => 'COUNT']]);

        $query = $this->buildBuilder($report)->getQuery(['columns' => $columns]);
        $this->assertSame(
            "SELECT {$case} AS channel_name, COUNT({$case}) AS 'COUNT channel.name' GROUP BY {$case} ORDER BY channel_name DESC",
            $query->getSql()
        );

        // Hidden channel aggregator target sorted while grouping elsewhere.
        $this->setUp();
        $report = new Report();
        $report->setColumns(['l.email']);
        $report->setGroupBy(['l.email']);
        $report->setTableOrder([['column' => 'channel.name', 'direction' => 'DESC']]);
        $report->setAggregators([['column' => 'channel.name', 'function' => 'COUNT']]);

        $query = $this->buildBuilder($report)->getQuery(['columns' => $columns]);
        $this->assertStringContainsString("COUNT({$case}) AS 'COUNT channel.name'", $query->getSql());
        $this->assertStringContainsString(
            "ORDER BY CASE WHEN COUNT(DISTINCT {$case}) = 1 AND COUNT(*) = COUNT({$case}) THEN MAX({$case}) END DESC",
            $query->getSql()
        );
        $this->assertStringNotContainsString('channel.name', str_replace("'COUNT channel.name'", '', $query->getSql()));
    }

    public function testGroupedAndSelectedColumnsWithoutDefinitions(): void
    {
        // A grouped column with no definition must still group (dropping it
        // would count the whole table), and a displayed aggregator target
        // with no definition sorts aggregate-safe instead of by the raw
        // ungrouped column.
        $report = new Report();
        $report->setColumns(['l.email', 'e.id']);
        $report->setGroupBy(['l.email']);
        $report->setTableOrder([['column' => 'e.id', 'direction' => 'DESC']]);
        $report->setAggregators([['column' => 'e.id', 'function' => 'COUNT']]);

        $query = $this->buildBuilder($report)->getQuery([
            'columns' => ['l.email' => ['alias' => 'email']],
        ]);

        $this->assertSame(
            "SELECT `l`.`email` AS email, COUNT(e.id) AS 'COUNT e.id' GROUP BY l.email ORDER BY CASE WHEN COUNT(DISTINCT `e`.`id`) = 1 AND COUNT(*) = COUNT(`e`.`id`) THEN MAX(`e`.`id`) END DESC",
            $query->getSql()
        );

        // A column key without a table prefix quotes as one identifier.
        $this->setUp();
        $report = new Report();
        $report->setColumns(['l.email', 'unique_hits']);
        $report->setGroupBy(['l.email']);
        $report->setAggregators([['column' => 'unique_hits', 'function' => 'COUNT']]);

        $query = $this->buildBuilder($report)->getQuery([
            'columns' => [
                'l.email'     => ['alias' => 'email'],
                'unique_hits' => ['alias' => 'unique_hits'],
            ],
        ]);

        $this->assertStringContainsString('COUNT(DISTINCT `unique_hits`)', $query->getSql());
    }

    public function testRemovedGroupingFieldIsSkippedAndValidGroupsKept(): void
    {
        // A saved report grouping by a field that has since been removed
        // must not fail on the unknown column: the removed field is
        // skipped and the remaining valid grouping is kept.
        $report = new Report();
        $report->setColumns(['l.email', 'e.id']);
        $report->setGroupBy(['removed.field', 'l.email']);
        $report->setAggregators([['column' => 'e.id', 'function' => 'COUNT']]);
        // The saved sort on the removed grouping field is skipped too;
        // the valid sort after it is kept.
        $report->setTableOrder([
            ['column' => 'removed.field', 'direction' => 'DESC'],
            ['column' => 'l.email', 'direction' => 'ASC'],
        ]);

        $query = $this->buildBuilder($report)->getQuery([
            'columns' => [
                'l.email' => ['alias' => 'email'],
                'e.id'    => ['alias' => 'e_id'],
            ],
        ]);

        $this->assertStringContainsString('GROUP BY l.email', $query->getSql());
        $this->assertStringContainsString('ORDER BY l.email ASC', $query->getSql());
        $this->assertStringNotContainsString('removed.field', $query->getSql());
    }

    public function testListenerSelectColumnsWithoutAliasSortAggregateSafeAndDifferingAliasSortsByAlias(): void
    {
        $columns = [
            'e.name'  => ['alias' => 'e_name'],
            'e.id'    => ['alias' => 'e_id'],
            'l.email' => ['alias' => 'email'],
        ];

        foreach (['e.id', 'e.id AS `email id`'] as $listenerSelect) {
            $this->setUp();
            $report = new Report();
            $report->setColumns(['e.name']);
            $report->setGroupBy(['l.email']);
            $report->setTableOrder([['column' => 'e.id', 'direction' => 'DESC']]);
            $report->setAggregators([['column' => 'e.id', 'function' => 'COUNT']]);

            $dispatcher = new EventDispatcher();
            $dispatcher->addListener(
                ReportGeneratorEvent::class,
                static function (ReportGeneratorEvent $event) use ($listenerSelect): void {
                    $event->setSelectColumns(['e.name AS e_name', $listenerSelect]);
                    $event->getQueryBuilder()->select('e.name AS e_name', $listenerSelect);
                }
            );

            $builder = new MauticReportBuilder($dispatcher, $this->connection, $report, $this->channelListHelper);
            $query   = $builder->getQuery(['columns' => $columns]);

            if ('e.id' === $listenerSelect) {
                // No listener alias: sort aggregate-safe, never the raw id.
                $this->assertStringContainsString(
                    'ORDER BY CASE WHEN COUNT(DISTINCT `e`.`id`) = 1 AND COUNT(*) = COUNT(`e`.`id`) THEN MAX(`e`.`id`) END DESC',
                    $query->getSql()
                );
            } else {
                // A differing listener alias is selected, so sort by it; the
                // mapping ReportModel reuses carries it too.
                $this->assertStringContainsString('ORDER BY `email id` DESC', $query->getSql());
                $this->assertSame('`email id`', $builder->getSortTargets()['e.id']);
                $this->assertSame('`email id`', $builder->getSortTargets()['emailid']);
            }
        }
    }

    public function testPlainFormulaTableOrderSortResolvesThroughMapping(): void
    {
        // A saved table order on a plain (non-aggregator, non-grouped)
        // formula column reaches ReportModel as the formula text; without
        // a mapping entry for it the sanitizer drops the sort.
        $columns = [
            'e.name'      => ['alias' => 'e_name'],
            'unique_hits' => ['alias' => 'unique_hits', 'formula' => 'IFNULL(tr.unique_hits, 0)'],
            'read_ratio'  => [
                'alias'   => 'read_ratio',
                'formula' => "IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), '0.0')",
                'suffix'  => '%',
            ],
        ];

        foreach (['unique_hits' => 'ORDER BY unique_hits DESC', 'read_ratio' => "ORDER BY IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), '0.0') + 0 DESC"] as $field => $expectedOrder) {
            $this->setUp();
            $report = new Report();
            $report->setColumns(['e.name', $field]);
            $report->setTableOrder([['column' => $field, 'direction' => 'DESC']]);

            $builder = $this->buildBuilder($report);
            $query   = $builder->getQuery(['columns' => $columns]);

            $this->assertStringContainsString($expectedOrder, $query->getSql());
            $formulaKey = strtolower((string) preg_replace('/[`"\s]+/', '', $columns[$field]['formula']));
            $this->assertArrayHasKey($formulaKey, $builder->getSortTargets());
        }
    }

    public function testHiddenFormulaAndAliasSortsResolveAggregateSafe(): void
    {
        $columns = [
            'e.name'      => ['alias' => 'e_name'],
            'e.id'        => ['alias' => 'e_id'],
            'l.email'     => ['alias' => 'email'],
            'unique_hits' => ['alias' => 'unique_hits', 'formula' => 'IFNULL(tr.unique_hits, 0)'],
        ];

        // Saved table order on a hidden formula column: aggregate-safe
        // instead of refining the grouping or being dropped.
        $report = new Report();
        $report->setColumns(['l.email']);
        $report->setGroupBy(['l.email']);
        $report->setTableOrder([['column' => 'unique_hits', 'direction' => 'DESC']]);
        $report->setAggregators([['column' => 'e.id', 'function' => 'COUNT']]);

        $query = $this->buildBuilder($report)->getQuery(['columns' => $columns]);
        $this->assertStringContainsString('GROUP BY l.email ORDER BY CASE WHEN COUNT(DISTINCT IFNULL(tr.unique_hits, 0)) = 1', $query->getSql());

        // A stale sort naming a hidden column's alias must not group by
        // that unknown alias.
        $this->setUp();
        $report = new Report();
        $report->setColumns(['l.email']);
        $report->setGroupBy(['l.email']);
        $report->setAggregators([['column' => 'e.id', 'function' => 'COUNT']]);

        $query = $this->buildBuilder($report)->getQuery(['columns' => $columns, 'order' => ['e_name', 'DESC']]);
        $this->assertStringContainsString('GROUP BY l.email ORDER BY CASE WHEN COUNT(DISTINCT `e`.`name`) = 1', $query->getSql());
        $this->assertStringNotContainsString('GROUP BY l.email, e_name', $query->getSql());
    }

    public function testListenerPlainDifferingAliasSortsBySelectedAlias(): void
    {
        $columns = [
            'e.name'       => ['alias' => 'e_name'],
            'e.id'         => ['alias' => 'e_id'],
            'l.email'      => ['alias' => 'email'],
            'channel.name' => [
                'alias'       => 'channel_name',
                'channelData' => [
                    'email' => ['prefix' => 'email', 'column' => 'e.name'],
                    'sms'   => ['prefix' => 'sms', 'column' => 's.name'],
                ],
            ],
        ];
        $case = 'CASE WHEN e.name IS NOT NULL THEN e.name WHEN s.name IS NOT NULL THEN s.name ELSE NULL END';

        // Plain listener column under a differing alias: sorts naming the
        // listener alias or the definition alias both resolve to the
        // selected alias, without grouping by either unknown alias.
        foreach (['title', 'e_name'] as $sort) {
            $this->setUp();
            $report = new Report();
            $report->setColumns(['e.name']);
            $report->setGroupBy(['l.email']);
            $report->setAggregators([['column' => 'e.id', 'function' => 'COUNT']]);

            $dispatcher = new EventDispatcher();
            $dispatcher->addListener(
                ReportGeneratorEvent::class,
                static function (ReportGeneratorEvent $event): void {
                    $event->setSelectColumns(['e.name AS title']);
                    $event->getQueryBuilder()->select('e.name AS title');
                }
            );

            $builder = new MauticReportBuilder($dispatcher, $this->connection, $report, $this->channelListHelper);
            $query   = $builder->getQuery(['columns' => $columns, 'order' => [$sort, 'DESC']]);

            $this->assertStringContainsString('GROUP BY l.email ORDER BY title DESC', $query->getSql());
            $this->assertSame('title', $builder->getSortTargets()['title']);
            $this->assertSame('title', $builder->getSortTargets()['e_name']);
        }

        // Plain channel column selected by a listener under a differing
        // alias: the virtual channel.name sort resolves to that alias.
        $this->setUp();
        $report = new Report();
        $report->setColumns(['channel.name']);
        $report->setGroupBy(['l.email']);
        $report->setTableOrder([['column' => 'channel.name', 'direction' => 'DESC']]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ReportGeneratorEvent::class,
            static function (ReportGeneratorEvent $event) use ($case): void {
                $event->setSelectColumns([$case.' AS chan']);
                $event->getQueryBuilder()->select($case.' AS chan');
            }
        );

        $builder = new MauticReportBuilder($dispatcher, $this->connection, $report, $this->channelListHelper);
        $query   = $builder->getQuery(['columns' => $columns]);

        $this->assertStringContainsString('GROUP BY l.email ORDER BY chan DESC', $query->getSql());
        $this->assertSame('chan', $builder->getSortTargets()['channel.name']);
    }

    public function testAggregatorHeaderMappingMatchesAggregateSelect(): void
    {
        $columns = [
            'e.name'  => ['alias' => 'e_name'],
            'e.id'    => ['alias' => 'e_id'],
            'l.email' => ['alias' => 'email'],
        ];

        // A listener-supplied GROUP BY without an entity group-by selects
        // no aggregate alias, so the header must not be mapped to one.
        $report = new Report();
        $report->setColumns(['e.name']);
        $report->setAggregators([['column' => 'e.id', 'function' => 'COUNT']]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ReportGeneratorEvent::class,
            static function (ReportGeneratorEvent $event): void {
                $event->getQueryBuilder()->groupBy('e.name');
            }
        );

        $builder = new MauticReportBuilder($dispatcher, $this->connection, $report, $this->channelListHelper);
        $builder->getQuery(['columns' => $columns, 'order' => ['`COUNT e.id`', 'DESC']]);
        $this->assertArrayNotHasKey('counte.id', $builder->getSortTargets());

        // An entity group-by whose entries are all unusable still selects
        // the aggregate alias, so the header sort must resolve to it.
        $this->setUp();
        $report = new Report();
        $report->setColumns(['e.name']);
        $report->setGroupBy(['']);
        $report->setAggregators([['column' => 'e.id', 'function' => 'COUNT']]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery(['columns' => $columns, 'order' => ['`COUNT e.id`', 'DESC']]);
        $this->assertStringContainsString("COUNT(e.id) AS 'COUNT e.id'", $query->getSql());
        $this->assertSame('`COUNT e.id`', $builder->getSortTargets()['counte.id']);
    }

    public function testFailedGetQueryClearsSortTargets(): void
    {
        $columns = [
            'e.name'  => ['alias' => 'e_name'],
            'e.id'    => ['alias' => 'e_id'],
            'l.email' => ['alias' => 'email'],
        ];

        $report = new Report();
        $report->setColumns(['e.name']);
        $report->setGroupBy(['l.email']);
        $report->setAggregators([['column' => 'e.id', 'function' => 'COUNT']]);

        $calls      = 0;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ReportGeneratorEvent::class,
            static function (ReportGeneratorEvent $event) use (&$calls): void {
                if (++$calls > 1) {
                    throw new \RuntimeException('listener failure');
                }
            }
        );

        $builder = new MauticReportBuilder($dispatcher, $this->connection, $report, $this->channelListHelper);
        $builder->getQuery(['columns' => $columns]);
        $this->assertNotSame([], $builder->getSortTargets());

        try {
            $builder->getQuery(['columns' => $columns]);
            $this->fail('Expected the listener failure to propagate');
        } catch (\RuntimeException) {
            $this->assertSame([], $builder->getSortTargets());
        }
    }

    public function testMultiSortOrderOptionsAndListenerSortCompletion(): void
    {
        $columns = [
            'e.name'  => ['alias' => 'e_name'],
            'e.id'    => ['alias' => 'e_id'],
            'l.email' => ['alias' => 'email'],
        ];

        $report = new Report();
        $report->setColumns(['e.name', 'e.id']);
        $report->setGroupBy(['l.email']);
        $report->setAggregators([['column' => 'e.id', 'function' => 'COUNT']]);

        foreach ([
            ['e.name ASC', 'e.id DESC'],
            [['e.name', 'ASC'], ['e.id', 'DESC']],
            'e.name ASC, e.id DESC',
        ] as $order) {
            $this->setUp();
            $query = $this->buildBuilder($report)->getQuery(['columns' => $columns, 'order' => $order]);
            $this->assertStringContainsString('ORDER BY e.name ASC, e_id DESC', $query->getSql());
            $this->assertStringContainsString('GROUP BY l.email, e.name', $query->getSql());
        }

        // A plain sort registered by a listener is completed into GROUP BY
        // like any other order column.
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ReportGeneratorEvent::class,
            static function (ReportGeneratorEvent $event): void {
                $event->getQueryBuilder()->addOrderBy('p.title', 'DESC');
            }
        );
        $this->setUp();
        $builder = new MauticReportBuilder($dispatcher, $this->connection, $report, $this->channelListHelper);
        $query   = $builder->getQuery(['columns' => $columns]);
        $this->assertStringContainsString('GROUP BY l.email, e.name, p.title ORDER BY p.title DESC', $query->getSql());

        // Sorting by a plain displayed alias does not group by the alias.
        $this->setUp();
        $query = $this->buildBuilder($report)->getQuery(['columns' => $columns, 'order' => ['e_name', 'DESC']]);
        $this->assertStringContainsString('GROUP BY l.email, e.name ORDER BY e_name DESC', $query->getSql());
    }

    public function testGroupByCompletionIgnoresCastTypesAndKeepsBareCountColumn(): void
    {
        $report = new Report();
        $report->setColumns(['e.id', 'x', 'y', 'z']);
        $report->setGroupBy(['e.id']);

        $query = $this->buildBuilder($report)->getQuery([
            'columns' => [
                'e.id' => [],
                'x'    => ['alias' => 'x', 'formula' => 'CAST(e.sent_count AS CHAR)'],
                'y'    => ['alias' => 'y', 'formula' => 'count + 1'],
                'z'    => ['alias' => 'z', 'formula' => '`8e296a06`.`id`'],
            ],
        ]);

        $this->assertStringContainsString('GROUP BY e.id, e.sent_count, count, `8e296a06`.id', $query->getSql());
    }

    public function testAggregateFormulaColumnGroupsAndCountsByUnderlyingField(): void
    {
        // MAX(fs.name) cannot be a GROUP BY expression and COUNT(MAX(fs.id))
        // would nest aggregates; both resolve to the underlying field.
        $report = new Report();
        $report->setColumns(['fs.name', 'fs.id']);
        $report->setGroupBy(['fs.name']);
        $report->setAggregators([['column' => 'fs.id', 'function' => 'COUNT']]);

        $query = $this->buildBuilder($report)->getQuery([
            'columns' => [
                'fs.name' => ['alias' => 'focus_name', 'formula' => 'MAX(fs.name)'],
                'fs.id'   => ['alias' => 'focus_id', 'formula' => 'MAX(fs.id)'],
            ],
        ]);

        $this->assertSame(
            "SELECT MAX(fs.name) AS focus_name, MAX(fs.id) AS focus_id, COUNT(fs.id) AS 'COUNT fs.id' GROUP BY fs.name",
            $query->getSql()
        );
    }

    public function testSuffixAggregatorSortOrdersNumerically(): void
    {
        // The displayed alias is display text ('9%' would sort after '10%'),
        // so the sort orders by the underlying value.
        $report = new Report();
        $report->setColumns(['e.name', 'read_ratio']);
        $report->setGroupBy(['e.name']);
        $report->setTableOrder([['column' => 'read_ratio', 'direction' => 'DESC']]);
        $report->setAggregators([['column' => 'read_ratio', 'function' => 'AVG']]);

        $formula = 'IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), 0)';
        $query   = $this->buildBuilder($report)->getQuery([
            'columns' => [
                'e.name'     => ['alias' => 'e_name'],
                'read_ratio' => ['alias' => 'read_ratio', 'formula' => $formula, 'suffix' => '%'],
            ],
        ]);

        $this->assertStringContainsString(
            "ORDER BY CASE WHEN COUNT(DISTINCT {$formula}) = 1 AND COUNT(*) = COUNT({$formula}) THEN MAX({$formula}) END + 0 DESC",
            $query->getSql()
        );
    }

    public function testMalformedTableOrderAndAggregatorDoNotWarn(): void
    {
        $report = new Report();
        $report->setColumns(['e.name']);
        $report->setGroupBy(['l.email']);
        $report->setTableOrder([['column' => 'e.name'], ['direction' => 'DESC']]);
        $report->setAggregators([['column' => 'e.id'], ['column' => 'e.id', 'function' => 'COUNT; DROP']]);

        $query = $this->buildBuilder($report)->getQuery([
            'columns' => [
                'e.name'  => ['alias' => 'e_name'],
                'e.id'    => ['alias' => 'e_id'],
                'l.email' => ['alias' => 'email'],
            ],
        ]);

        $this->assertSame(
            'SELECT `e`.`name` AS e_name GROUP BY l.email, e.name ORDER BY e.name ASC',
            $query->getSql()
        );
    }

    public function testReportWithPreciseAvg(): void
    {
        $report = new Report();
        $report->setColumns(['a.id']);
        $report->setGroupBy(['a.id']);
        $report->setAggregators([
            [
                'column'    => 'a.bounced',
                'function'  => 'AVG',
            ],
        ]);

        $builder = $this->buildBuilder($report);
        $query   = $builder->getQuery([
            'columns' => [
                'a.id'      => [],
                'a.bounced' => [
                    'formula' => 'IF(dnc.id IS NOT NULL AND dnc.reason=2, 1, 0)',
                ],
            ],
            'aggregators' => [
                'a.bounced' => [
                    'label' => 'AVG bounced',
                    'type'  => 'float',
                    'alias' => 'avgBounced',
                ],
            ],
            'groupBy' => ['a.id'],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `a`.`id`, AVG(IF(dnc.id IS NOT NULL AND dnc.reason=2, 1, 0)) AS \'AVG a.bounced\' GROUP BY a.id
        ')), $query->getSql());
    }

    public function testFiltersWithTag(): void
    {
        $report = new Report();
        $report->setSource('leads');
        $report->setColumns([
            'l.id',
            'l.email',
        ]);
        $report->setFilters([
            [
                'column'    => 'tag',
                'glue'      => 'and',
                'value'     => ['1', '2'],
                'condition' => 'in',
            ],
            [
                'column'    => 'tag',
                'glue'      => 'and',
                'value'     => ['3'],
                'condition' => 'notIn',
            ],
        ]);
        $builder = $this->buildBuilder($report);

        $query   = $builder->getQuery([
            'columns' => [
                'l.id'    => [],
                'l.email' => [],
            ],
            'filters' => [
                'tag' => [
                    'label' => 'Tag',
                    'type'  => 'multiselect',
                    'list'  => [
                        1 => 'A',
                        2 => 'B',
                        3 => 'C',
                    ],
                    'operators' => [
                        'in'    => 'mautic.core.operator.in',
                        'notIn' => 'mautic.core.operator.notin',
                    ],
                    'alias' => 'tag',
                ],
            ],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `l`.`id`, `l`.`email` WHERE (l.id IN (SELECT DISTINCT lead_id FROM '.MAUTIC_TABLE_PREFIX.'lead_tags_xref ltx WHERE ltx.tag_id IN (1, 2))) AND (l.id NOT IN (SELECT DISTINCT lead_id FROM '.MAUTIC_TABLE_PREFIX.'lead_tags_xref ltx WHERE ltx.tag_id IN (3)))
        ')), $query->getSql());
    }

    public function testApplyTagFilter(): void
    {
        $filters = [
            [
                'column'    => 'tag',
                'glue'      => 'and',
                'value'     => ['1', '2'],
                'condition' => 'in',
            ],
            [
                'column'    => 'tag',
                'glue'      => 'and',
                'value'     => ['3'],
                'condition' => 'notIn',
            ],
            [
                'column'    => 'unicorn',
                'glue'      => 'and',
                'value'     => ['3'],
                'condition' => 'notIn',
            ],
        ];

        $builder   = $this->buildBuilder(new Report());
        $groupExpr = CompositeExpression::and($builder->getTagCondition($filters[0]), $builder->getTagCondition($filters[1]));
        $this->assertSame('(l.id IN (SELECT DISTINCT lead_id FROM '.MAUTIC_TABLE_PREFIX.'lead_tags_xref ltx WHERE ltx.tag_id IN (1, 2))) AND (l.id NOT IN (SELECT DISTINCT lead_id FROM '.MAUTIC_TABLE_PREFIX.'lead_tags_xref ltx WHERE ltx.tag_id IN (3)))', $groupExpr->__toString());
        $this->assertNull($builder->getTagCondition($filters[2]));
    }

    public function testTagFilterValuesAreCastToIntegers(): void
    {
        $filter = [
            'column'    => 'tag',
            'glue'      => 'and',
            'value'     => ['1', 'abc', '2def'],
            'condition' => 'in',
        ];

        $builder   = $this->buildBuilder(new Report());
        $condition = $builder->getTagCondition($filter);

        $this->assertSame('l.id IN (SELECT DISTINCT lead_id FROM '.MAUTIC_TABLE_PREFIX.'lead_tags_xref ltx WHERE ltx.tag_id IN (1, 0, 2))', $condition);
    }

    public function testFilterConditionFromListenerReplacesDefaultConditionAndKeepsGlue(): void
    {
        $report = $this->buildReportWithFilters([
            $this->buildFilter('a.isPublished', 'eq', '1'),
            $this->buildFilter('x.custom', 'in', '3', 'or'),
            $this->buildFilter('a.name', 'contains', 'John'),
        ]);
        $customDefinition = $this->buildFilterDefinition('Custom', 'select', 'custom');

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ReportFilterConditionEvent::class,
            function (ReportFilterConditionEvent $event) use ($report, $customDefinition): void {
                if ('x.custom' !== $event->getFilter()['column']) {
                    return;
                }

                $this->assertSame($report, $event->getReport());
                $this->assertSame($customDefinition, $event->getFilterDefinition());
                $event->setCondition('a.id IN (SELECT custom_id FROM custom_xref)');
            }
        );

        $query = new MauticReportBuilder($dispatcher, $this->connection, $report, $this->channelListHelper)->getQuery([
            'columns' => ['a.someField' => []],
            'filters' => $this->buildPublishedAndNameFilterDefinitions() + ['x.custom' => $customDefinition],
        ]);

        $this->assertSame(trim(preg_replace('/\s{2,}/', ' ', '
            SELECT `a`.`someField` WHERE (a.isPublished = :i0caisPublished) OR ((a.id IN (SELECT custom_id FROM custom_xref)) AND (a.name LIKE :i2caname))
        ')), $query->getSql());
    }

    public function testFilterConditionEventWithoutConditionKeepsDefaultCondition(): void
    {
        $report = $this->buildReportWithFilters([
            $this->buildFilter('a.name', 'contains', 'John'),
        ]);

        $dispatched = 0;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ReportFilterConditionEvent::class,
            function () use (&$dispatched): void {
                ++$dispatched;
            }
        );

        $query = new MauticReportBuilder($dispatcher, $this->connection, $report, $this->channelListHelper)->getQuery([
            'columns' => ['a.someField' => []],
            'filters' => $this->buildPublishedAndNameFilterDefinitions(),
        ]);

        $this->assertSame(1, $dispatched);
        $this->assertSame('SELECT `a`.`someField` WHERE a.name LIKE :i0caname', $query->getSql());
    }

    /**
     * @param string[] $value
     */
    #[DataProvider('builtInFilterColumnProvider')]
    public function testFilterConditionFromListenerOverridesBuiltInFilter(string $column, array $value): void
    {
        $report = $this->buildReportWithFilters([
            [
                'column'    => $column,
                'glue'      => 'and',
                'value'     => $value,
                'condition' => 'in',
            ],
        ]);

        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ReportFilterConditionEvent::class,
            function (ReportFilterConditionEvent $event): void {
                $event->setCondition('l.id IN (SELECT custom_id FROM custom_xref)');
            }
        );

        $query = new MauticReportBuilder($dispatcher, $this->connection, $report, $this->channelListHelper)->getQuery([
            'columns' => ['a.someField' => []],
            'filters' => [$column => $this->buildFilterDefinition('Built-in', 'multiselect', $column)],
        ]);

        $this->assertSame('SELECT `a`.`someField` WHERE l.id IN (SELECT custom_id FROM custom_xref)', $query->getSql());
    }

    /**
     * @return iterable<string, array{string, string[]}>
     */
    public static function builtInFilterColumnProvider(): iterable
    {
        yield 'tag' => ['tag', ['1']];
        yield 'dnc_preferences' => ['dnc_preferences', ['email:1']];
    }

    private function buildBuilder(Report $report): MauticReportBuilder
    {
        return new MauticReportBuilder(
            $this->createStub(EventDispatcherInterface::class),
            $this->connection,
            $report,
            $this->channelListHelper
        );
    }

    /**
     * @param array<int, array<string, string|string[]>> $filters
     */
    private function buildReportWithFilters(array $filters): Report
    {
        $report = new Report();
        $report->setColumns(['a.someField']);
        $report->setFilters($filters);

        return $report;
    }

    /**
     * @param array<string, array<string, string>> $filterDefinitions
     */
    private function buildQueryWithFilters(Report $report, array $filterDefinitions): QueryBuilder
    {
        return $this->buildBuilder($report)->getQuery([
            'columns' => ['a.someField' => []],
            'filters' => $filterDefinitions,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function buildFilter(string $column, string $condition, string $value = '', string $glue = 'and'): array
    {
        return [
            'column'    => $column,
            'glue'      => $glue,
            'value'     => $value,
            'condition' => $condition,
        ];
    }

    /**
     * @return array{label: string, type: string, alias: string}
     */
    private function buildFilterDefinition(string $label, string $type, string $alias): array
    {
        return [
            'label' => $label,
            'type'  => $type,
            'alias' => $alias,
        ];
    }

    /**
     * @return array{'a.isPublished': array{label: string, type: string, alias: string}, 'a.name': array{label: string, type: string, alias: string}}
     */
    private function buildPublishedAndNameFilterDefinitions(): array
    {
        return [
            'a.isPublished' => $this->buildFilterDefinition('Is published', 'bool', 'isPublished'),
            'a.name'        => $this->buildFilterDefinition('Name', 'string', 'name'),
        ];
    }
}
