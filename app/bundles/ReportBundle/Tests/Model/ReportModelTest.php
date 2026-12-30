<?php

declare(strict_types=1);

namespace Mautic\ReportBundle\Tests\Model;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\ChannelBundle\Helper\ChannelListHelper;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\ReportBundle\Entity\ReportRepository;
use Mautic\ReportBundle\Event\ReportBuilderEvent;
use Mautic\ReportBundle\Helper\ReportHelper;
use Mautic\ReportBundle\Model\CsvExporter;
use Mautic\ReportBundle\Model\ExcelExporter;
use Mautic\ReportBundle\Model\ReportModel;
use Mautic\ReportBundle\Tests\Fixtures;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

#[AllowMockObjectsWithoutExpectations]
final class ReportModelTest extends TestCase
{
    private ReportModel $reportModel;

    protected function setUp(): void
    {
        $fieldModelMock = $this->createMock(FieldModel::class);
        $fieldModelMock->method('getPublishedFieldArrays')->willReturn([]);

        $mockDispatcher = $this->createMock(EventDispatcher::class);
        $mockDispatcher->method('dispatch')
            ->willReturnCallback(
                function (ReportBuilderEvent $event): ReportBuilderEvent {
                    $reportBuilderData = Fixtures::getReportBuilderEventData();
                    $event->addTable('assets', $reportBuilderData['all']['tables']['assets']);

                    return $event;
                }
            );

        $translatorMock = $this->createMock(Translator::class);
        // Make the translator return whatever string is passed to it instead of null
        $translatorMock->method('trans')->willReturnArgument(0);

        $this->reportModel = new ReportModel(
            $this->createStub(CoreParametersHelper::class),
            $this->createStub(Environment::class),
            new ChannelListHelper($this->createStub(EventDispatcherInterface::class), $this->createStub(Translator::class)),
            $fieldModelMock,
            new ReportHelper($this->createStub(EventDispatcherInterface::class)),
            $this->createStub(CsvExporter::class),
            $this->createStub(ExcelExporter::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(CorePermissions::class),
            $mockDispatcher,
            $this->createStub(UrlGeneratorInterface::class),
            $translatorMock,
            $this->createStub(UserHelper::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(RequestStack::class),
            $this->createStub(ReportRepository::class), // $reportRepository
        );

        // Do this to build the initial set of data from the subscribers that get used in all other contexts
        $this->reportModel->buildAvailableReports('all');

        parent::setUp();
    }

    public function testGetColumnListWithContext(): void
    {
        $properContextFormat = 'assets';
        $actual              = $this->reportModel->getColumnList($properContextFormat);
        $expected            = Fixtures::getGoodColumnList();

        $this->assertEquals($expected->choices, $actual->choices);
        $this->assertEquals($expected->definitions, $actual->definitions);
    }

    public function testFormulaColumnOrderUsesFormulaExpression(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['read_ratio' => 'Read ratio'];
        $allowedColumns->definitions = [
            'read_ratio' => [
                'formula' => "IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), '0.0')",
                'suffix'  => '%',
            ],
        ];

        $result = $this->invokeGetOrderBySanitized(['read_ratio DESC'], $allowedColumns);

        $this->assertTrue($result['hasOrderBy']);
        $this->assertArrayHasKey('orderBy', $result, 'Existing keys are: ' . implode(', ', array_keys($result)));
        $this->assertSame(
            ["(IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), '0.0')) + 0 DESC"],
            $result['orderBy']
        );
    }

    public function testGroupedAggregatorFormulaSortStaysOnAlias(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['unique_hits' => 'Unique clicks', 'e.name' => 'Email name'];
        $allowedColumns->definitions = [
            'unique_hits' => ['alias' => 'unique_hits', 'formula' => 'IFNULL(tr.unique_hits, 0)'],
            'e.name'      => ['alias' => 'e_name'],
        ];

        $result = $this->invokeGetOrderBySanitized(
            ['unique_hits DESC'],
            $allowedColumns,
            ['unique_hits' => 'unique_hits', 'IFNULL(tr.unique_hits, 0)' => 'unique_hits']
        );

        $this->assertTrue($result['hasOrderBy']);
        $this->assertSame(['unique_hits DESC'], $result['orderBy']);
    }

    public function testGroupedAggregatorIdSortByAliasIsKept(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['e.id' => 'Email ID', 'e.name' => 'Email name'];
        $allowedColumns->definitions = [
            'e.id'   => ['alias' => 'e_id'],
            'e.name' => ['alias' => 'e_name'],
        ];

        $result = $this->invokeGetOrderBySanitized(
            ['e_id DESC'],
            $allowedColumns,
            ['e.id' => 'e_id', 'e_id' => 'e_id']
        );

        $this->assertTrue($result['hasOrderBy']);
        $this->assertSame(['e_id DESC'], $result['orderBy']);
    }

    public function testGroupedDateSentSortByAliasIsKept(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['es.date_sent' => 'Date sent', 'e.name' => 'Email name'];
        $allowedColumns->definitions = [
            'es.date_sent' => ['alias' => 'date_sent', 'groupByFormula' => 'DATE(es.date_sent)'],
            'e.name'       => ['alias' => 'e_name'],
        ];

        foreach (['date_sent DESC', 'es.date_sent DESC'] as $orderBy) {
            $result = $this->invokeGetOrderBySanitized(
                [$orderBy],
                $allowedColumns,
                ['es.date_sent' => 'date_sent', 'DATE(es.date_sent)' => 'date_sent', 'date_sent' => 'date_sent']
            );

            $this->assertTrue($result['hasOrderBy']);
            $this->assertSame(['date_sent DESC'], $result['orderBy']);
        }
    }

    public function testHiddenAggregatorSortRewrittenByBuilderIsKept(): void
    {
        // The builder rewrites a hidden (non-displayed) Unique clicks sort to
        // the aggregate-safe CASE expression; the sanitizer must recognize
        // that exact form instead of dropping the sort.
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['unique_hits' => 'Unique clicks', 'l.email' => 'Contact email'];
        $allowedColumns->definitions = [
            'unique_hits' => ['alias' => 'unique_hits', 'formula' => 'IFNULL(tr.unique_hits, 0)'],
            'l.email'     => ['alias' => 'email'],
        ];

        $case = 'CASE WHEN COUNT(DISTINCT IFNULL(tr.unique_hits, 0)) = 1 AND COUNT(*) = COUNT(IFNULL(tr.unique_hits, 0)) THEN MAX(IFNULL(tr.unique_hits, 0)) END';
        foreach ([$case.' DESC', 'unique_hits DESC', 'IFNULL(tr.unique_hits, 0) DESC'] as $orderBy) {
            $result = $this->invokeGetOrderBySanitized(
                [$orderBy],
                $allowedColumns,
                ['unique_hits' => $case, 'IFNULL(tr.unique_hits, 0)' => $case, $case => $case]
            );

            $this->assertTrue($result['hasOrderBy']);
            $this->assertSame([$case.' DESC'], $result['orderBy']);
        }
    }

    public function testHiddenPlainAggregatorSortRewrittenByBuilderIsKept(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['ph.id' => 'Page hit ID', 'ph.url' => 'URL'];
        $allowedColumns->definitions = [
            'ph.id'  => [],
            'ph.url' => [],
        ];

        $case   = 'CASE WHEN COUNT(DISTINCT `ph`.`id`) = 1 AND COUNT(*) = COUNT(`ph`.`id`) THEN MAX(`ph`.`id`) END';
        $result = $this->invokeGetOrderBySanitized(
            [$case.' DESC'],
            $allowedColumns,
            ['ph.id' => $case, $case => $case]
        );

        $this->assertTrue($result['hasOrderBy']);
        $this->assertSame([$case.' DESC'], $result['orderBy']);
    }

    public function testHiddenGroupedDateSortRewrittenByBuilderIsKept(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['es.date_sent' => 'Date sent', 'l.email' => 'Contact email'];
        $allowedColumns->definitions = [
            'es.date_sent' => ['alias' => 'date_sent', 'groupByFormula' => 'DATE(es.date_sent)'],
            'l.email'      => ['alias' => 'email'],
        ];

        $result = $this->invokeGetOrderBySanitized(
            ['DATE(es.date_sent) DESC'],
            $allowedColumns,
            ['es.date_sent' => 'DATE(es.date_sent)', 'date_sent' => 'DATE(es.date_sent)', 'DATE(es.date_sent)' => 'DATE(es.date_sent)']
        );

        $this->assertTrue($result['hasOrderBy']);
        $this->assertSame(['DATE(es.date_sent) DESC'], $result['orderBy']);
    }

    public function testAggregatorHeaderSortIsKept(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['e.id' => 'Email ID', 'e.name' => 'Email name'];
        $allowedColumns->definitions = [
            'e.id'   => ['alias' => 'e_id'],
            'e.name' => ['alias' => 'e_name'],
        ];

        $result = $this->invokeGetOrderBySanitized(
            ['`COUNT e.id` DESC'],
            $allowedColumns,
            ['COUNT e.id' => '`COUNT e.id`']
        );

        $this->assertTrue($result['hasOrderBy']);
        $this->assertSame(['`COUNT e.id` DESC'], $result['orderBy']);
    }

    public function testGroupedColumnWithoutDefinitionOrAliasSortsByColumn(): void
    {
        // Grouped fields may have no definition/alias at all: no warning, no
        // invented alias mapping: the sort stays on the grouped column,
        // matching what the builder emits.
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['l.email' => 'Contact email'];
        $allowedColumns->definitions = [];

        $result = $this->invokeGetOrderBySanitized(['l.email DESC'], $allowedColumns);

        $this->assertTrue($result['hasOrderBy']);
        $this->assertSame(['l.email DESC'], $result['orderBy']);
    }

    public function testHiddenAggregateFormulaSortIsNotWrapped(): void
    {
        // A hidden aggregator target whose formula already aggregates sorts
        // by the formula itself; wrapping it would nest aggregate functions.
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['fs.id' => 'Focus ID', 'fs.name' => 'Focus name'];
        $allowedColumns->definitions = [
            'fs.id'   => ['alias' => 'focus_id', 'formula' => 'MAX(fs.id)'],
            'fs.name' => ['alias' => 'focus_name', 'formula' => 'MAX(fs.name)'],
        ];

        $result = $this->invokeGetOrderBySanitized(
            ['MAX(fs.id) DESC'],
            $allowedColumns,
            ['fs.id' => 'MAX(fs.id)', 'MAX(fs.id)' => 'MAX(fs.id)']
        );

        $this->assertTrue($result['hasOrderBy']);
        $this->assertSame(['MAX(fs.id) DESC'], $result['orderBy']);
    }

    public function testChannelSortsAreKept(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['channel.name' => 'Channel', 'l.email' => 'Contact email'];
        $allowedColumns->definitions = [
            'channel.name' => [
                'alias'       => 'channel_name',
                'channelData' => ['email' => ['prefix' => 'email', 'column' => 'e.name']],
            ],
            'l.email' => ['alias' => 'email'],
        ];
        $case = 'CASE WHEN e.name IS NOT NULL THEN e.name ELSE NULL END';

        // Displayed channel aggregator target sorted by its alias.
        $result = $this->invokeGetOrderBySanitized(
            ['channel_name DESC'],
            $allowedColumns,
            ['channel.name' => 'channel_name', 'channel_name' => 'channel_name']
        );
        $this->assertSame(['channel_name DESC'], $result['orderBy']);

        // Hidden channel column sorted while grouping elsewhere resolves to
        // the aggregate-safe CASE, never the virtual channel column.
        $result = $this->invokeGetOrderBySanitized(
            ['channel.name DESC'],
            $allowedColumns,
            ['channel.name' => "CASE WHEN COUNT(DISTINCT {$case}) = 1 AND COUNT(*) = COUNT({$case}) THEN MAX({$case}) END"]
        );
        $this->assertSame(
            ["CASE WHEN COUNT(DISTINCT {$case}) = 1 AND COUNT(*) = COUNT({$case}) THEN MAX({$case}) END DESC"],
            $result['orderBy']
        );
    }

    public function testPrefixAggregatorSortOrdersByUnderlyingValue(): void
    {
        // The alias carries the '$' prefix, so alias + 0 would be 0 for
        // every row; order by the underlying value instead.
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['price' => 'Price', 'e.name' => 'Email name'];
        $allowedColumns->definitions = [
            'price'  => ['alias' => 'price', 'formula' => 'e.price', 'prefix' => '$'],
            'e.name' => ['alias' => 'e_name'],
        ];

        $result = $this->invokeGetOrderBySanitized(
            ['price DESC'],
            $allowedColumns,
            ['price' => 'CASE WHEN COUNT(DISTINCT e.price) = 1 AND COUNT(*) = COUNT(e.price) THEN MAX(e.price) END + 0']
        );

        $this->assertSame(
            ['CASE WHEN COUNT(DISTINCT e.price) = 1 AND COUNT(*) = COUNT(e.price) THEN MAX(e.price) END + 0 DESC'],
            $result['orderBy']
        );
    }

    public function testMultiSortSinglePartAndLowercaseAggregatorHeader(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['l.email' => 'Contact email', 'e.name' => 'Email name', 'e.id' => 'Email ID'];
        $allowedColumns->definitions = [
            'l.email' => ['alias' => 'email'],
            'e.name'  => ['alias' => 'e_name'],
            'e.id'    => ['alias' => 'e_id'],
        ];

        $result = $this->invokeGetOrderBySanitized(
            ['l.email ASC, `count e.id` DESC'],
            $allowedColumns,
            ['COUNT e.id' => '`COUNT e.id`']
        );

        $this->assertTrue($result['hasOrderBy']);
        $this->assertSame(['l.email ASC', '`COUNT e.id` DESC'], $result['orderBy']);
    }

    public function testPlainDisplayedAliasSortIsKept(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['e.name' => 'Email name'];
        $allowedColumns->definitions = ['e.name' => ['alias' => 'e_name']];

        $result = $this->invokeGetOrderBySanitized(
            ['e_name DESC'],
            $allowedColumns,
            ['e_name' => 'e_name']
        );

        $this->assertTrue($result['hasOrderBy']);
        $this->assertSame(['e_name DESC'], $result['orderBy']);
    }

    public function testMissingChoicesPropertyDoesNotWarn(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->definitions = [];

        $result = $this->invokeGetOrderBySanitized(['e.name DESC'], $allowedColumns);

        $this->assertFalse($result['hasOrderBy']);
        $this->assertSame([], $result['orderBy']);
    }

    public function testInvalidOrderColumnIsRemoved(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['read_ratio' => 'Read ratio'];
        $allowedColumns->definitions = [
            'read_ratio' => [
                'formula' => "IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), '0.0')",
                'suffix'  => '%',
            ],
        ];

        $result = $this->invokeGetOrderBySanitized(['CONCAT(read_ratio, "%") ASC'], $allowedColumns);

        $this->assertFalse($result['hasOrderBy']);
        $this->assertArrayHasKey('orderBy', $result, 'Existing keys are: ' . implode(', ', array_keys($result)));
        $this->assertSame([], $result['orderBy']);
    }

    public function testEmptyOrderColumnIsRemoved(): void
    {
        $allowedColumns          = new \stdClass();
        $allowedColumns->choices = ['read_ratio' => 'Read ratio'];

        $result = $this->invokeGetOrderBySanitized(['   '], $allowedColumns);

        $this->assertFalse($result['hasOrderBy']);
        $this->assertArrayHasKey('orderBy', $result, 'Existing keys are: ' . implode(', ', array_keys($result)));
        $this->assertSame([], $result['orderBy']);
    }

    public function testInvalidSortNextToValidSortLeavesNoBlankEntry(): void
    {
        // A stale saved sort beside a valid one must be dropped outright:
        // a blank entry would leave a stray comma in ORDER BY and fail
        // the whole report query.
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['l.email' => 'Contact email'];
        $allowedColumns->definitions = ['l.email' => ['alias' => 'email']];

        foreach ([['l.email ASC', 'removed_column DESC'], ['removed_column DESC', 'l.email ASC']] as $orderBys) {
            $result = $this->invokeGetOrderBySanitized($orderBys, $allowedColumns);

            $this->assertTrue($result['hasOrderBy']);
            $this->assertSame(['l.email ASC'], $result['orderBy']);
        }
    }

    public function testListenerAliasSortFromBuilderMappingIsKept(): void
    {
        // A listener alias that differs from the definition alias is in the
        // builder mapping, so the sanitizer keeps it instead of dropping it.
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['e.id' => 'Email ID'];
        $allowedColumns->definitions = ['e.id' => ['alias' => 'e_id']];

        $result = $this->invokeGetOrderBySanitized(
            ['`email id` DESC'],
            $allowedColumns,
            ['e.id' => '`email id`', 'email id' => '`email id`']
        );

        $this->assertTrue($result['hasOrderBy']);
        $this->assertSame(['`email id` DESC'], $result['orderBy']);
    }

    public function testGroupedDateSortFromBuilderMappingIsNotBlank(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['es.date_sent' => 'Date sent'];
        $allowedColumns->definitions = [
            'es.date_sent' => ['alias' => 'date_sent', 'groupByFormula' => 'DATE(es.date_sent)'],
        ];

        $result = $this->invokeGetOrderBySanitized(
            ['date_sent DESC'],
            $allowedColumns,
            ['es.date_sent' => 'date_sent', 'DATE(es.date_sent)' => 'date_sent', 'date_sent' => 'date_sent']
        );

        $this->assertTrue($result['hasOrderBy']);
        $this->assertSame(['date_sent DESC'], $result['orderBy']);
    }

    /**
     * Invoke the sanitizer with SQL-string order parts and the sort mapping
     * MauticReportBuilder would have built for the report (keys normalized
     * the way the builder keys them).
     *
     * @param string[]              $orderBys
     * @param array<string, string> $sortTargets
     *
     * @return array{orderBy: string[], hasOrderBy: bool}
     */
    private function invokeGetOrderBySanitized(array $orderBys, \stdClass $allowedColumns, array $sortTargets = []): array
    {
        $normalized = [];
        foreach ($sortTargets as $key => $target) {
            $normalized[strtolower((string) preg_replace('/[`"\s]+/', '', $key))] = $target;
        }

        $method = new \ReflectionMethod($this->reportModel, 'getOrderBySanitized');
        $result = $method->invoke($this->reportModel, $orderBys, $allowedColumns, $normalized);
        $this->assertIsArray($result);
        $this->assertArrayHasKey('orderBy', $result);
        $this->assertArrayHasKey('hasOrderBy', $result);

        return $result;
    }
}
