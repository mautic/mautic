<?php

declare(strict_types=1);

namespace Mautic\ReportBundle\Tests\Unit\Model;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\Submission;
use Mautic\ReportBundle\Entity\Report;
use Mautic\ReportBundle\Event\ReportQueryEvent;
use Mautic\ReportBundle\Model\ReportModel;
use Mautic\ReportBundle\ReportEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;

final class ReportModelTest extends MauticMysqlTestCase
{
    public function testThatGetReportDataUsesCorrectDataRange(): void
    {
        $report = new Report();
        $report->setName('Test Report');
        $report->setSource('form.submissions');
        $report->setColumns(['fs.date_submitted']);
        $report->setSettings([]);

        $form = new Form();
        $form->setName('Test Form');
        $form->setAlias('create_a_c');

        $ip = new IpAddress('127.0.0.1');

        $this->em->persist($ip);
        $this->em->persist($report);
        $this->em->persist($form);
        $this->em->flush();

        // I know I can use \DateTimeImmutable, but getReportData expects \DateTime
        $now        = new \DateTime('now', new \DateTimeZone('UTC'));
        $aDayAgo    = (clone $now)->modify('-1 day');
        $twoDaysAgo = (clone $now)->modify('-2 days');

        $this->em->persist($this->makeSubmission($form, $ip, $twoDaysAgo));
        $this->em->persist($this->makeSubmission($form, $ip, $aDayAgo));
        $this->em->persist($this->makeSubmission($form, $ip, $now));

        $this->em->flush();

        $session = $this->createStub(Session::class);
        $request = new Request();
        $request->setSession($session);
        /** @var RequestStack $requestStack */
        $requestStack = self::getContainer()->get(RequestStack::class);
        $requestStack->push($request);
        /** @var ReportModel $reportModel */
        $reportModel = self::getContainer()->get(ReportModel::class);

        $aDayAgoBeginningOfTheDay = (clone $aDayAgo)->setTime(0, 0, 0);

        $reportData = $reportModel->getReportData($report, null, [
            'dateFrom' => $aDayAgoBeginningOfTheDay,
            'dateTo'   => clone $aDayAgoBeginningOfTheDay,
        ]);

        $this->assertSame(1, $reportData['totalResults']);
        $this->assertCount(1, $reportData['data']);
    }

    /**
     * @param list<string> $submittedAt
     */
    #[DataProvider('totalCountQueryProvider')]
    public function testGetTotalCountBuildsCompatibleCountQuery(
        string $alias,
        string $ipAddress,
        array $submittedAt,
        bool $useOnlyFullGroupBy,
        bool $grouped,
        ?string $having,
        int $expectedTotal,
    ): void {
        $form = $this->createFormWithSubmissions('Report Count Test Form', $alias, $ipAddress, $submittedAt);
        $test = function () use ($form, $grouped, $having, $expectedTotal): void {
            /** @var ReportModel $reportModel */
            $reportModel = self::getContainer()->get(ReportModel::class);
            $debugData   = [];
            $query       = $this->createReportQuery($form, $grouped, $having);

            $this->assertSame($expectedTotal, $this->invokeGetTotalCount($reportModel, $query, $debugData));
        };

        if ($useOnlyFullGroupBy) {
            $this->withOnlyFullGroupBy($test);

            return;
        }

        $test();
    }

    /**
     * @return iterable<string, array{
     *     alias: string,
     *     ipAddress: string,
     *     submittedAt: list<string>,
     *     useOnlyFullGroupBy: bool,
     *     grouped: bool,
     *     having: string|null,
     *     expectedTotal: int
     * }>
     */
    public static function totalCountQueryProvider(): iterable
    {
        yield 'grouped report with strict group-by mode' => [
            'alias'              => 'grouped_report_test_form',
            'ipAddress'          => '127.0.0.2',
            'submittedAt'        => ['2026-01-01 10:00:00', '2026-01-01 11:00:00', '2026-01-02 10:00:00'],
            'useOnlyFullGroupBy' => true,
            'grouped'            => true,
            'having'             => null,
            'expectedTotal'      => 2,
        ];

        yield 'non-grouped report' => [
            'alias'              => 'non_grouped_report_test_form',
            'ipAddress'          => '127.0.0.3',
            'submittedAt'        => ['2026-02-01 10:00:00', '2026-02-01 11:00:00', '2026-02-02 10:00:00'],
            'useOnlyFullGroupBy' => false,
            'grouped'            => false,
            'having'             => null,
            'expectedTotal'      => 3,
        ];
    }

    #[DataProvider('projectionSensitiveGroupedQueryProvider')]
    public function testGetReportDataPreservesProjectionWhenCountingLimitedGroupedReport(
        string $queryVariant,
        int $expectedTotal,
    ): void {
        $form = $this->createFormWithSubmissions(
            'Grouped Report Alias Test Form',
            'grouped_report_alias_test_form',
            '127.0.0.4',
            ['2026-03-01 10:00:00', '2026-03-01 11:00:00', '2026-03-02 10:00:00']
        );

        $report = new Report();
        $report->setName('Grouped report with HAVING alias');
        $report->setSource('form.submissions');
        $report->setColumns(['fs.date_submitted']);
        $report->setGroupBy(['fs.date_submitted']);
        $report->setSettings([]);
        $this->em->persist($report);
        $this->em->flush();

        $request = new Request();
        $request->setSession($this->createStub(Session::class));
        self::getContainer()->get(RequestStack::class)->push($request);

        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $listener   = function (ReportQueryEvent $event) use ($form, $queryVariant): void {
            $query = $event->getQuery();

            match ($queryVariant) {
                'having_alias' => $query
                    ->addSelect('COUNT(fs.id) AS submissions')
                    ->having('submissions > 1'),
                'group_by_alias' => $query
                    ->resetQueryPart('select')
                    ->select('DATE(fs.date_submitted) AS submitted_day')
                    ->resetQueryPart('groupBy')
                    ->groupBy('submitted_day'),
                'group_by_position' => $query
                    ->resetQueryPart('select')
                    ->select('COUNT(fs.id) AS submissions', 'DATE(fs.date_submitted) AS submitted_day')
                    ->resetQueryPart('groupBy')
                    ->groupBy('2'),
                'distinct' => $query->distinct(),
                'positional_parameters' => $event->setQuery(
                    $this->em->getConnection()->createQueryBuilder()
                        ->select('? AS marker', 'fs.form_id')
                        ->from(MAUTIC_TABLE_PREFIX.'form_submissions', 'fs')
                        ->where('fs.form_id IN (?)')
                        ->groupBy('fs.form_id')
                        ->setParameter(0, 7, ParameterType::INTEGER)
                        ->setParameter(1, [$form->getId()], ArrayParameterType::INTEGER)
                ),
                'named_projection_parameter' => $event->setQuery(
                    $this->em->getConnection()->createQueryBuilder()
                        ->select(':marker AS marker', 'fs.form_id')
                        ->from(MAUTIC_TABLE_PREFIX.'form_submissions', 'fs')
                        ->where('fs.form_id = :formId')
                        ->groupBy('fs.form_id')
                        ->setParameter('marker', 7, ParameterType::INTEGER)
                        ->setParameter('formId', $form->getId(), ParameterType::INTEGER)
                ),
                default    => throw new \LogicException(sprintf('Unsupported query variant "%s".', $queryVariant)),
            };
        };
        $dispatcher->addListener(ReportEvents::REPORT_QUERY_PRE_EXECUTE, $listener);

        try {
            $this->withOnlyFullGroupBy(function () use ($report, $queryVariant, $expectedTotal): void {
                /** @var ReportModel $reportModel */
                $reportModel = self::getContainer()->get(ReportModel::class);
                $reportData  = $reportModel->getReportData($report, null, [
                    'dateFrom'        => new \DateTime('2026-03-01 00:00:00', new \DateTimeZone('UTC')),
                    'dateTo'          => new \DateTime('2026-03-02 23:59:59', new \DateTimeZone('UTC')),
                    'paginate'        => true,
                    'limit'           => 1,
                    'page'            => 1,
                    'ignoreGraphData' => true,
                ]);

                $this->assertSame($expectedTotal, $reportData['totalResults']);
                $this->assertCount(1, $reportData['data']);
                if ('having_alias' === $queryVariant) {
                    $this->assertSame('2', $reportData['data'][0]['submissions']);
                }
                if (in_array($queryVariant, ['positional_parameters', 'named_projection_parameter'], true)) {
                    $this->assertSame('7', $reportData['data'][0]['marker']);
                }
            });
        } finally {
            $dispatcher->removeListener(ReportEvents::REPORT_QUERY_PRE_EXECUTE, $listener);
        }
    }

    /**
     * @return iterable<string, array{queryVariant: string, expectedTotal: int}>
     */
    public static function projectionSensitiveGroupedQueryProvider(): iterable
    {
        yield 'HAVING references a SELECT alias' => [
            'queryVariant'  => 'having_alias',
            'expectedTotal' => 1,
        ];

        yield 'GROUP BY references a SELECT alias' => [
            'queryVariant'  => 'group_by_alias',
            'expectedTotal' => 2,
        ];

        yield 'GROUP BY references a SELECT position' => [
            'queryVariant'  => 'group_by_position',
            'expectedTotal' => 2,
        ];

        yield 'DISTINCT projection merges equal constants' => [
            'queryVariant'  => 'distinct',
            'expectedTotal' => 2,
        ];

        yield 'SELECT contains a positional parameter before an array filter parameter' => [
            'queryVariant'  => 'positional_parameters',
            'expectedTotal' => 1,
        ];

        yield 'SELECT contains a named parameter' => [
            'queryVariant'  => 'named_projection_parameter',
            'expectedTotal' => 1,
        ];
    }

    private function makeSubmission(Form $form, IpAddress $ipAddress, \DateTime $dateSubmitted): Submission
    {
        $submission = new Submission();
        $submission->setForm($form);
        $submission->setIpAddress($ipAddress);
        $submission->setDateSubmitted($dateSubmitted);
        $submission->setReferer('');

        return $submission;
    }

    /**
     * @param list<string> $submittedAt
     */
    private function createFormWithSubmissions(string $name, string $alias, string $ipAddress, array $submittedAt): Form
    {
        $form = new Form();
        $form->setName($name);
        $form->setAlias($alias);

        $ip = new IpAddress($ipAddress);

        $this->em->persist($ip);
        $this->em->persist($form);
        $this->em->flush();

        $timezone = new \DateTimeZone('UTC');
        foreach ($submittedAt as $dateSubmitted) {
            $this->em->persist($this->makeSubmission($form, $ip, new \DateTime($dateSubmitted, $timezone)));
        }

        $this->em->flush();

        return $form;
    }

    private function withOnlyFullGroupBy(callable $callback): void
    {
        $connection      = $this->em->getConnection();
        $originalSqlMode = (string) $connection->executeQuery('SELECT @@SESSION.sql_mode')->fetchOne();

        try {
            $sqlModes = array_filter(explode(',', $originalSqlMode));
            if (!in_array('ONLY_FULL_GROUP_BY', $sqlModes, true)) {
                $sqlModes[] = 'ONLY_FULL_GROUP_BY';
                $connection->executeStatement('SET SESSION sql_mode = ?', [implode(',', $sqlModes)]);
            }

            $callback();
        } finally {
            $connection->executeStatement('SET SESSION sql_mode = ?', [$originalSqlMode]);
        }
    }

    private function createReportQuery(Form $form, bool $grouped = false, ?string $having = null): QueryBuilder
    {
        $queryBuilder = $this->em->getConnection()->createQueryBuilder();
        $queryBuilder->select('fs.id', 'fs.date_submitted')
            ->from(MAUTIC_TABLE_PREFIX.'form_submissions', 'fs')
            ->where('fs.form_id = :formId')
            ->setParameter('formId', $form->getId())
            ->orderBy('fs.id', 'DESC')
            ->setMaxResults(1);

        if ($grouped) {
            $queryBuilder->groupBy('DATE(fs.date_submitted)');
        }

        if (null !== $having) {
            $queryBuilder->having($having);
        }

        return $queryBuilder;
    }

    private function invokeGetTotalCount(ReportModel $reportModel, QueryBuilder $queryBuilder, array &$debugData): int
    {
        $method = new \ReflectionMethod($reportModel, 'getTotalCount');
        $result = $method->invokeArgs($reportModel, [$queryBuilder, &$debugData]);
        \assert(is_int($result));

        return $result;
    }
}
