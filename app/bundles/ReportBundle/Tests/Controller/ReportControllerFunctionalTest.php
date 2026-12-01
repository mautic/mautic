<?php

declare(strict_types=1);

namespace Mautic\ReportBundle\Tests\Controller;

use Doctrine\ORM\Exception\NotSupported;
use Doctrine\Persistence\Mapping\MappingException;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Entity\Page;
use Mautic\PageBundle\Model\PageModel;
use Mautic\ReportBundle\Entity\Report;
use Mautic\ReportBundle\Entity\SchedulerRepository;
use Mautic\ReportBundle\Model\ReportFileWriter;
use Mautic\ReportBundle\Model\ReportModel;
use Mautic\ReportBundle\Scheduler\Enum\SchedulerEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ReportControllerFunctionalTest extends MauticMysqlTestCase
{
    private const TEST_EMAIL         = 'test@email.com';

    private const DEFAULT_TEST_EMAIL = 'default@email.com';

    public function testHitRepositoryMostVisited(): void
    {
        $page = $this->createPage('test page 1');
        $this->createHit($page);
        $this->createHit(null);

        $query = $this->em->getConnection()->createQueryBuilder();
        $query->from(MAUTIC_TABLE_PREFIX.'page_hits', 'ph');
        $query->leftJoin('ph', MAUTIC_TABLE_PREFIX.'pages', 'p', 'ph.page_id = p.id');

        /** @var PageModel $pageModel */
        $pageModel = self::getContainer()->get(PageModel::class);
        $res       = $pageModel->getHitRepository()->getMostVisited($query);   // $this->em->getRepository(Hit::class);

        foreach ($res as $hit) {
            $this->assertNotNull($hit['id']);
            $this->assertNotNull($hit['title']);
            $this->assertNotNull($hit['hits']);
        }
    }

    public function testMostVisitedPagesReport(): void
    {
        $page = $this->createPage('test page 1');
        $this->createHit($page);
        $this->createHit(null);

        $report = $this->createReport('Report Most Visited Pages', 'page.hits', [
            'mautic.page.table.most.visited.unique',
            'mautic.page.table.most.visited',
        ]);

        // Check the details page
        $this->client->request('GET', '/s/reports/view/'.$report->getId());

        self::assertResponseIsSuccessful();
    }

    public function testReportTableOrderColumn(): void
    {
        $page  = $this->createPage('test page 1', 15);
        $page2 = $this->createPage('test page 2', 9);
        $page3 = $this->createPage('test page 3', 30);

        $this->createHit($page);
        $this->createHit($page2);
        $this->createHit($page3);

        $report = $this->createReport('Report Most Visited Pages', 'page.hits', []);
        $report->setColumns(['p.title', 'p.hits']);
        $this->em->persist($report);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/s/reports/view/'.$report->getId().'?tmpl=list&name=report.'.$report->getId());

        $crawlerReportTable = $crawler->filterXPath('//table[@id="reportTable"]')->first();
        $crawlerReportTable = $this->domTableToArray($crawlerReportTable);

        $this->assertSame([
            ['1', 'test page 1', '15'],
            ['2', 'test page 2', '9'],
            ['3', 'test page 3', '30'],
        ], array_slice($crawlerReportTable, 1, 3));

        $crawler            = $this->client->request('GET', '/s/reports/view/'.$report->getId().'?tmpl=list&name=report.'.$report->getId().'&orderby=p.hits');
        $crawlerReportTable = $crawler->filterXPath('//table[@id="reportTable"]')->first();
        $crawlerReportTable = $this->domTableToArray($crawlerReportTable);

        $this->assertSame([
            ['1', 'test page 2', '9'],
            ['2', 'test page 1', '15'],
            ['3', 'test page 3', '30'],
        ], array_slice($crawlerReportTable, 1, 3));
    }

    public function testCreatingNewReportAndClone(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/reports/new/');
        self::assertResponseIsSuccessful();

        $saveButton = $crawler->selectButton('Save');
        $form       = $saveButton->form();
        $form['report[name]']->setValue('Report ABC');

        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        $report = $this->em->getRepository(Report::class)->findOneBy(['name' => 'Report ABC']);
        $this->assertInstanceOf(Report::class, $report);

        $crawler = $this->client->request(Request::METHOD_GET, "/s/reports/view/{$report->getId()}");
        self::assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('a#clone'));

        $crawler = $this->client->request(Request::METHOD_GET, "/s/reports/clone/{$report->getId()}");
        self::assertResponseIsSuccessful();

        $saveButton = $crawler->selectButton('Save');
        $form       = $saveButton->form();
        $form['report[name]']->setValue('Report ABC - cloned');

        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        $reportClone = $this->em->getRepository(Report::class)->findOneBy(['name' => 'Report ABC - cloned']);
        $this->assertInstanceOf(Report::class, $reportClone);

        $this->assertSame($report->getId() + 1, $reportClone->getId());
    }

    public function testContactReportSqlInjectionDontWork(): void
    {
        $report = new Report();
        $report->setName('Contact report');
        $report->setDescription('<b>This is allowed HTML</b>');
        $report->setSource('leads');
        $coulmns = [
            'l.firstname',
            'l.lastname',
            'l.email',
            'l.date_added',
        ];
        $report->setColumns($coulmns);

        $this->getContainer()->get(ReportModel::class)->saveEntity($report);

        // Check sql injection in parameter orderby
        $this->assertSqlInjectionNotWork('/s/reports/view/'.$report->getId().'?tmpl=list&name=report.'.$report->getId().'&orderby=a_id\'');

        // Check sql injection in parameter name
        $this->assertSqlInjectionNotWork('/s/reports/view/'.$report->getId().'?tmpl=list&name=report.'.$report->getId().'\'&orderby=a_id');

        // Check sql injection in parameter tmpl
        $this->assertSqlInjectionNotWork('/s/reports/view/'.$report->getId().'?tmpl=list\'&name=report.'.$report->getId().'&orderby=a_id');

        // Check sql injection in parameter id
        $this->assertSqlInjectionNotWork('/s/reports/view/'.$report->getId().'\'?tmpl=list&name=report.'.$report->getId().'&orderby=a_id');

        $this->client->request('GET', '/s/reports/view/'.$report->getId().'?tmpl=list&name=report.'.$report->getId().'&orderby=a_id');
        self::assertResponseIsSuccessful();
    }

    public function testContactReportwithComanyDateAddedColumn(): void
    {
        $report = new Report();
        $report->setName('Contact report');
        $report->setDescription('<b>This is allowed HTML</b>');
        $report->setSource('leads');
        $coulmns = [
            'l.firstname',
            'companies_lead.date_added',
        ];
        $report->setColumns($coulmns);

        self::getContainer()->get(ReportModel::class)->saveEntity($report);

        // Check the details page
        $this->client->request('GET', '/s/reports/view/'.$report->getId());
        self::assertResponseIsSuccessful();
    }

    public function testEmailReportWithAggregatedColumnsAndTotals(): void
    {
        /** @var LeadModel $contactModel */
        $contactModel = self::getContainer()->get(LeadModel::class);

        // Create and save contacts
        $payload = [
            [
                'email'   => 'test1@example.com',
                'company' => 'Test',
                'points'  => 50,
            ],
            [
                'email'   => 'test2@example.com',
                'company' => 'Test',
                'points'  => 25,
            ],
            [
                'email'   => 'test3@example.com',
                'company' => 'Test',
                'points'  => 123,
            ],
            [
                'email'   => 'test4@example.com',
                'company' => 'Example',
                'points'  => 1234,
            ],
            [
                'email'   => 'test5@example.com',
                'company' => 'Example Test',
                'points'  => 0,
            ],
            [
                'email'   => 'test6@example.com',
                'company' => 'Example Test',
                'points'  => -10,
            ],
        ];

        foreach ($payload as $item) {
            $contact = new Lead();
            $contact->setEmail($item['email']);
            $contact->setCompany($item['company']);
            $contact->setPoints($item['points']);

            $contactModel->saveEntity($contact);
        }

        // Create and save report
        $report = new Report();
        $report->setName('Company lead points report');
        $report->setSource('leads');
        $columns = [
            'l.company',
        ];
        $report->setColumns($columns);
        $report->setGroupBy(['l.company']);
        $report->setTableOrder([
            [
                'column'    => 'l.company',
                'direction' => 'ASC',
            ],
        ]);
        $report->setAggregators([
            [
                'column'    => 'l.points',
                'function'  => 'MIN',
            ],
            [
                'column'    => 'l.points',
                'function'  => 'MAX',
            ],
            [
                'column'    => 'l.points',
                'function'  => 'SUM',
            ],
            [
                'column'    => 'l.points',
                'function'  => 'COUNT',
            ],
            [
                'column'    => 'l.points',
                'function'  => 'AVG',
            ],
        ]);
        self::getContainer()->get(ReportModel::class)->saveEntity($report);

        // Expected report table values [ID, Company name, MIN Points, Max Points, SUM Points, COUNT Points, AVG Points]
        $expected = [
            ['1', 'Example', '1234', '1234', '1234', '1', '1234.0000'],
            ['2', 'Example Test', '-10', '0', '-10', '2', '-5.0000'],
            ['3', 'Test', '25', '123', '198', '3', '66.0000'],
            ['Totals', '&nbsp;',  '-10', '1234', '1422', '6', '431.6667'],
        ];

        // Get report view
        $this->client->request('GET', '/s/reports/view/'.$report->getId());
        $response = $this->client->getResponse();
        self::assertResponseIsSuccessful();

        // Load view content as HTML and convert the report table to result array
        $result  = $this->parseReportTable($response->getContent());

        $this->assertSame($expected, $result);
    }

    public function testReportViewHidesSelectedColumnThatIsAggregatedButNotGrouped(): void
    {
        /** @var LeadModel $contactModel */
        $contactModel = self::getContainer()->get(LeadModel::class);

        $payload = [
            ['email' => 'test1@example.com', 'company' => 'Example', 'points' => 10],
            ['email' => 'test2@example.com', 'company' => 'Example', 'points' => 5],
            ['email' => 'test3@example.com', 'company' => 'Test', 'points' => 7],
        ];

        foreach ($payload as $item) {
            $contact = new Lead();
            $contact->setEmail($item['email']);
            $contact->setCompany($item['company']);
            $contact->setPoints($item['points']);

            $contactModel->saveEntity($contact);
        }

        $report = new Report();
        $report->setName('Company points with aggregated selected column');
        $report->setSource('leads');
        $report->setColumns(['l.company', 'l.points']);
        $report->setGroupBy(['l.company']);
        $report->setTableOrder([
            [
                'column'    => 'l.company',
                'direction' => 'ASC',
            ],
        ]);
        $report->setAggregators([
            [
                'column'    => 'l.points',
                'function'  => 'SUM',
            ],
        ]);
        self::getContainer()->get(ReportModel::class)->saveEntity($report);

        // [ID, Company name, SUM Points]
        $expected = [
            ['1', 'Example', '15'],
            ['2', 'Test', '7'],
            ['Totals', '&nbsp;', '22'],
        ];

        $crawler = $this->client->request('GET', '/s/reports/view/'.$report->getId());
        self::assertResponseIsSuccessful();

        $headers = $crawler->filter('#reportTable thead th')->each(fn (Crawler $th): string => trim($th->text()));
        $this->assertSame(['', 'Primary company', 'SUM Points'], $headers);
        $this->assertSame($expected, $this->parseReportTable($this->client->getResponse()->getContent()));
    }

    public function testContactReportNotLikeExpression(): void
    {
        /** @var LeadModel $contactModel */
        $contactModel = self::getContainer()->get(LeadModel::class);

        // Create and save contacts
        $payload = [
            [
                'email'     => 'test1@example.com',
                'firstname' => 'Tester',
            ],
            [
                'email'     => 'test2@example.com',
                'firstname' => 'Example',
            ],
        ];

        foreach ($payload as $item) {
            $contact = new Lead();
            $contact->setEmail($item['email']);
            $contact->setFirstname($item['firstname']);

            $contactModel->saveEntity($contact);
        }

        $report = new Report();
        $report->setName('Contact report');
        $report->setDescription('<b>This is allowed HTML</b>');
        $report->setSource('leads');
        $coulmns = [
            'l.firstname',
        ];
        $report->setColumns($coulmns);
        $report->setFilters([
            [
                'column'    => 'l.firstname',
                'glue'      => 'and',
                'value'     => 'Test',
                'condition' => 'notLike',
            ]]
        );

        $this->getContainer()->get(ReportModel::class)->saveEntity($report);

        // Check the details page
        $this->client->request('GET', '/s/reports/view/'.$report->getId());
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();

        $result = $this->parseReportTable($response->getContent());
        $this->assertCount(2, $result);
    }

    public function testUtmTagReportContainsExpression(): void
    {
        $report = new Report();
        $report->setName('UTM tags report');
        $report->setSource('lead.utmTag');
        $coulmns = [
            'utm.utm_campaign',
        ];
        $report->setColumns($coulmns);
        $report->setFilters([
            [
                'column'    => 'utm.utm_campaign',
                'glue'      => 'and',
                'value'     => 'Test',
                'condition' => 'contains',
            ]]
        );

        $this->getContainer()->get(ReportModel::class)->saveEntity($report);

        // Check the details page
        $this->client->request('GET', '/s/reports/view/'.$report->getId());
        self::assertResponseIsSuccessful();
    }

    /**
     * @throws NotSupported
     * @throws MappingException
     */
    #[DataProvider('scheduleProvider')]
    public function testScheduleEdit(?string $oldScheduleUnit, ?string $oldScheduleDay, ?string $oldScheduleMonthFrequency, string $newScheduleUnit, ?string $newScheduleDay, ?string $newScheduleMonthFrequency): void
    {
        $report = new Report();
        $report->setToAddress('test@test.com');
        $report->setName('Checking for schedule change');
        $report->setDescription('<b>This is a report</b>');
        $report->setSource('leads');
        $columns = [
            'l.firstname',
        ];
        $report->setColumns($columns);

        $report->setIsScheduled(true);
        $report->setScheduleUnit($oldScheduleUnit);
        $report->setScheduleDay($oldScheduleDay);
        $report->setScheduleMonthFrequency($oldScheduleMonthFrequency);
        $this->getContainer()->get(ReportModel::class)->saveEntity($report);

        $schedule = $report->getSchedule();

        $this->assertIsArray($schedule, 'Schedule should be an array');
        $this->assertArrayHasKey('schedule_unit', $schedule);
        $this->assertArrayHasKey('schedule_day', $schedule);
        $this->assertArrayHasKey('schedule_month_frequency', $schedule);
        $this->assertEquals(['schedule_unit' => $oldScheduleUnit, 'schedule_day' => $oldScheduleDay, 'schedule_month_frequency' => $oldScheduleMonthFrequency], $schedule, 'Old schedule should be set correctly');

        $crawler        = $this->client->request(Request::METHOD_GET, 's/reports/edit/'.$report->getId());
        $buttonCrawler  =  $crawler->selectButton('Save & Close');
        $form           = $buttonCrawler->form();
        $form['report[scheduleUnit]']->setValue($newScheduleUnit);
        if (null !== $newScheduleDay) {
            $form['report[scheduleDay]']->setValue($newScheduleDay);
        }
        if (null !== $newScheduleMonthFrequency) {
            $form['report[scheduleMonthFrequency]']->setValue($newScheduleMonthFrequency);
        }

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $report   = $this->em->getRepository(Report::class)->find($report->getId());
        $schedule = $report->getSchedule();
        $this->getContainer()->get(ReportModel::class)->saveEntity($report);

        $this->em->clear();

        $this->assertEquals(['schedule_unit' => $newScheduleUnit, 'schedule_day' => $newScheduleDay, 'schedule_month_frequency' => $newScheduleMonthFrequency], $schedule, 'Schedule should be edited correctly');
    }

    /**
     * @return \Iterator<(int|string), array<mixed>>
     */
    public static function scheduleProvider(): \Iterator
    {
        yield 'null_to_now' => [null, null, null, SchedulerEnum::UNIT_NOW, null, null];
        yield 'null_to_daily' => [null, null, null, SchedulerEnum::UNIT_DAILY, null, null];
        yield 'null_to_weekly' => [null, null, null, SchedulerEnum::UNIT_WEEKLY, SchedulerEnum::DAY_MO, null];
        yield 'null_to_monthly' => [null, null, null, SchedulerEnum::UNIT_MONTHLY, SchedulerEnum::DAY_MO, SchedulerEnum::MONTH_FREQUENCY_FIRST];
        yield 'daily_to_weekly' => [SchedulerEnum::UNIT_DAILY, null, null, SchedulerEnum::UNIT_WEEKLY, SchedulerEnum::DAY_MO, null];
        yield 'daily_to_monthly' => [SchedulerEnum::UNIT_DAILY, null, null, SchedulerEnum::UNIT_MONTHLY, SchedulerEnum::DAY_MO, '1'];
        yield 'weekly_to_daily' => [SchedulerEnum::UNIT_WEEKLY, SchedulerEnum::DAY_MO, null, SchedulerEnum::UNIT_DAILY, null, null];
        yield 'weekly_to_weekly' => [SchedulerEnum::UNIT_WEEKLY, SchedulerEnum::DAY_MO, null, SchedulerEnum::UNIT_WEEKLY, SchedulerEnum::DAY_TU, null];
        yield 'weekly_to_monthly' => [SchedulerEnum::UNIT_WEEKLY, SchedulerEnum::DAY_WE, null, SchedulerEnum::UNIT_MONTHLY, SchedulerEnum::DAY_TH, '-1'];
        yield 'monthly_to_daily' => [SchedulerEnum::UNIT_MONTHLY, SchedulerEnum::DAY_FR, '-1', SchedulerEnum::UNIT_DAILY, null, null];
        yield 'monthly_to_weekly' => [SchedulerEnum::UNIT_MONTHLY, SchedulerEnum::DAY_FR, '1', SchedulerEnum::UNIT_WEEKLY, SchedulerEnum::DAY_SA, null];
        yield 'monthly_to_monthly' => [SchedulerEnum::UNIT_MONTHLY, SchedulerEnum::DAY_FR, '1', SchedulerEnum::UNIT_MONTHLY, SchedulerEnum::DAY_SU, '-1'];
    }

    public function testDescriptionIsNotEscaped(): void
    {
        $report = new Report();
        $report->setName('HTML Test');
        $report->setDescription('<b>This is allowed HTML</b>');
        $report->setSource('email');
        self::getContainer()->get(ReportModel::class)->saveEntity($report);

        // Check the details page
        $this->client->request('GET', '/s/reports/'.$report->getId());
        $clientResponse        = $this->client->getResponse();
        $clientResponseContent = $clientResponse->getContent();
        $this->assertStringContainsString('<small><b>This is allowed HTML</b></small>', (string) $clientResponseContent);

        // Check the list
        $this->client->request('GET', '/s/reports');
        $clientResponse        = $this->client->getResponse();
        $clientResponseContent = $clientResponse->getContent();
        $this->assertStringContainsString('<small><b>This is allowed HTML</b></small>', (string) $clientResponseContent);
    }

    public function testScheduledReportsSearchCommand(): void
    {
        $scheduled = $this->createReport('Scheduled delivery report', 'email', []);
        $scheduled->setIsScheduled(true);
        $unscheduled = $this->createReport('Manual delivery report', 'email', []);
        $this->getContainer()->get(ReportModel::class)->saveEntity($scheduled);
        $this->em->refresh($scheduled);
        $this->assertTrue($scheduled->isScheduled());

        foreach (['', '&tmpl=list'] as $template) {
            $this->client->request('GET', '/s/reports?search=is:scheduled'.$template);
            self::assertResponseIsSuccessful();
            $content = (string) $this->client->getResponse()->getContent();
            $this->assertStringContainsString($scheduled->getName(), $content);
            $this->assertStringNotContainsString($unscheduled->getName(), $content);
        }

        $this->client->request('GET', '/s/reports?search=!is:scheduled');
        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString($unscheduled->getName(), $content);
        $this->assertStringNotContainsString($scheduled->getName(), $content);

        $this->client->request('GET', '/s/reports?search=');
        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString($scheduled->getName(), $content);
        $this->assertStringContainsString($unscheduled->getName(), $content);
    }

    public function testXssUrlFromQuery(): void
    {
        $report = new Report();
        $report->setName('Hits report');
        $report->setDescription('<b>Text Xss Hits</b>');
        $report->setSource('page.hits');
        $coulmns = [
            'ph.isp',
            'ph.url',
            'ph.browser_languages',
            'ph.referer',
            'ph.remote_host',
            'ph.user_agent',
        ];
        $report->setColumns($coulmns);
        $this->getContainer()->get(ReportModel::class)->saveEntity($report);
        $xssHeader     = '<script>alert(1)</script>';
        $this->client->request('GET', '/mtracking.gif?page_url='.$xssHeader);
        $this->assertResponseStatusCodeSame(200);
        $this->client->request('GET', '/s/reports/view/'.$report->getId());
        $this->assertResponseStatusCodeSame(200);
        $this->assertStringNotContainsString($xssHeader, (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/s/reports/view/'.$report->getId().'/export/html');
        $this->assertStringNotContainsString($xssHeader, (string) $this->client->getResponse()->getContent());
    }

    public function testDelayedTransport(): void
    {
        $reportName = 'Checking for schedule change';

        $report    = new Report();
        $toAddress = 'test@test.com';
        $report->setToAddress($toAddress);
        $report->setName($reportName);
        $report->setDescription('<b>This is a report</b>');
        $report->setSource('leads');
        $report->setIsScheduled(true);

        self::getContainer()->get(ReportModel::class)->saveEntity($report);

        $crawler = $this->client->request(Request::METHOD_GET, 's/reports/edit/'.$report->getId());
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $buttonCrawler  =  $crawler->selectButton('Save & Close');
        $form           = $buttonCrawler->form();
        $form['report[scheduleUnit]']->setValue(SchedulerEnum::UNIT_NOW);
        $this->client->submit($form);
        self::assertResponseIsSuccessful();

        $schedulerRepository = self::getContainer()->get(SchedulerRepository::class);
        $this->assertInstanceOf(SchedulerRepository::class, $schedulerRepository);
        $scheduler = $schedulerRepository->getSchedulerByReport($report);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/messengerconfig');
        self::assertResponseIsSuccessful();

        // Find save & close button
        $buttonCrawler = $crawler->selectButton('config[buttons][save]');
        $form          = $buttonCrawler->form();
        $form->setValues(
            [
                'config[messengerconfig][messenger_dsn_email][scheme]' => 'doctrine',
                'config[messengerconfig][messenger_dsn_email][host]'   => 'default',
            ]
        );

        $this->client->submit($form);
        self::assertResponseIsSuccessful();

        while ($scheduler->getScheduleDate() > new \DateTime()) {
            // This ugly thing is needed, because \Mautic\ReportBundle\Scheduler\Model\SchedulerPlanner::computeScheduler
            // plans the schedule with the "ceil" of seconds. E.g. now is 12:32:11, the schedule will be 12:33:00.
            usleep(100);
        }

        $this->testSymfonyCommand('mautic:reports:scheduler');

        $reportFileWriter = self::getContainer()->get(ReportFileWriter::class);
        $this->assertInstanceOf(ReportFileWriter::class, $reportFileWriter);

        $csvPath = $reportFileWriter->getFilePath($scheduler);
        $this->assertFileExists($csvPath);

        // Pretend Mautic has created a ZIP file as in \Mautic\ReportBundle\Scheduler\Model\FileHandler::zipIt
        $zipPath      = str_replace('.csv', '.zip', $csvPath);
        $bytesWritten = file_put_contents($zipPath, 'ZIP');
        $this->assertNotFalse($bytesWritten);
        $this->assertFileExists($zipPath);

        $queuedMessage = self::getMailerMessagesByToAddress($toAddress);

        $this->assertCount(1, $queuedMessage);
        $this->assertFileExists($csvPath);
        $this->assertFileExists($zipPath);
    }

    /**
     * @return array<int,array<int,mixed>>
     */
    private function parseReportTable(string $content): array
    {
        $result = [];
        $dom    = new \DOMDocument('1.0', 'utf-8');
        $dom->loadHTML(mb_encode_numericentity($content, [0x80, 0x10FFFF, 0, 0xFFFFF], 'UTF-8'), LIBXML_NOERROR);
        $tbody = $dom->getElementById('reportTable')->getElementsByTagName('tbody')[0];
        $rows  = $tbody->getElementsByTagName('tr');

        for ($i = 0; $i < $rows->length; ++$i) {
            $cells = $rows->item($i)->getElementsByTagName('td');
            foreach ($cells as $c) {
                $result[$i][] = htmlentities(trim($c->nodeValue));
            }
        }

        return $result;
    }

    /**
     * @return array<int,array<int,mixed>>
     */
    private function domTableToArray(Crawler $crawler): array
    {
        return $crawler->filter('tr')->each(fn ($tr) => $tr->filter('td')->each(fn ($td): string => trim($td->text())));
    }

    /**
     * @param string[] $graphs
     */
    private function createReport(string $name, string $source, array $graphs): Report
    {
        $report = new Report();
        $report->setName($name);
        $report->setDescription('<b>This is allowed HTML</b>');
        $report->setSource($source);
        $report->setGraphs($graphs);

        $this->em->persist($report);
        $this->em->flush();

        return $report;
    }

    private function createPage(string $title, int $hitCount=0): Page
    {
        $page = new Page();
        $page->setTitle($title);
        $page->setHits($hitCount);
        $page->setAlias(str_replace(' ', '_', $title));

        $this->em->persist($page);
        $this->em->flush();

        return $page;
    }

    private function createHit(?Page $page): Hit
    {
        $hit = new Hit();
        $hit->setDateHit(new \DateTime());
        $hit->setCode(200);
        $hit->setTrackingId(hash('sha1', uniqid('mt_rand()', true)));
        $hit->setIpAddress(new IpAddress('127.0.0.1'));
        $hit->setPage($page);

        $this->em->persist($hit);
        $this->em->flush();

        return $hit;
    }

    private function assertSqlInjectionNotWork(string $url): void
    {
        $this->client->request('GET', $url);
        $this->assertStringNotContainsString(
            'You have an error in your SQL syntax',
            (string) $this->client->getResponse()->getContent()
        );
    }

    public function testDynamicFiltersAreApplied(): void
    {
        $contact = new Lead();
        $contact->setEmail(self::TEST_EMAIL);
        $this->em->persist($contact);
        $this->em->flush();

        $report = new Report();
        $report->setName('Report with dynamic filters');
        $report->setSource('leads');
        $report->setColumns(['l.email']);
        $report->setFilters([
            [
                'column'    => 'l.email',
                'condition' => 'eq',
                'dynamic'   => 1,
                'value'     => self::TEST_EMAIL,
            ],
        ]);

        $this->getContainer()->get(ReportModel::class)->saveEntity($report);

        $this->client->request('GET', '/s/reports/view/'.$report->getId());
        self::assertResponseIsSuccessful();

        $content  = $this->client->getResponse()->getcontent();
        $this->assertStringContainsString(self::TEST_EMAIL, (string) $content);
    }

    public function testDynamicFiltersWithDefaultValueAreApplied(): void
    {
        $contact = new Lead();
        $contact->setEmail(self::DEFAULT_TEST_EMAIL);
        $this->em->persist($contact);
        $this->em->flush();

        $report = new Report();
        $report->setName('Report with dynamic filters');
        $report->setSource('leads');
        $report->setColumns(['l.email']);
        $report->setFilters([
            [
                'column'    => 'l.email',
                'condition' => 'eq',
                'dynamic'   => 1,
                'value'     => '',
            ],
        ]);

        $this->getContainer()->get(ReportModel::class)->saveEntity($report);

        // Mock the ReportModel to add a defaultValue to the filter definition
        $reportModel = $this->createMock(ReportModel::class);

        $filterDefinitions              = new \stdClass();
        $filterDefinitions->definitions = [
            'l.email' => [
                'alias'        => 'email',
                'defaultValue' => self::DEFAULT_TEST_EMAIL,
                'label'        => 'Email',
                'type'         => 'text',
            ],
        ];

        $reportModel->method('getFilterList')->willReturn($filterDefinitions);
        self::getContainer()->set('mautic.report.model.report', $reportModel);

        $this->client->request('GET', '/s/reports/view/'.$report->getId());
        self::assertResponseIsSuccessful();

        $content = $this->client->getResponse()->getContent();
        $this->assertStringContainsString(self::DEFAULT_TEST_EMAIL, (string) $content);
    }

    public function testDynamicMultiselectFilterWithSavedValueIsApplied(): void
    {
        [$tagA] = $this->createTaggedContacts();
        $report = $this->createReportWithDynamicTagFilter([$tagA->getId()]);

        $this->client->request('GET', '/s/reports/view/'.$report->getId());
        self::assertResponseIsSuccessful();

        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('a@example.com', $content);
        $this->assertStringNotContainsString('b@example.com', $content);
        $this->assertStringNotContainsString('c@example.com', $content);
    }

    public function testDynamicMultiselectFilterWithMultipleRequestValuesIsApplied(): void
    {
        [$tagA, $tagB] = $this->createTaggedContacts();
        $report        = $this->createReportWithDynamicTagFilter([$tagA->getId()]);

        $this->client->request('GET', sprintf(
            '/s/reports/view/%d?tmpl=list&name=report.%d&filterby=tag&value[]=%d&value[]=%d',
            $report->getId(),
            $report->getId(),
            $tagA->getId(),
            $tagB->getId()
        ));
        self::assertResponseIsSuccessful();

        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('a@example.com', $content);
        $this->assertStringContainsString('b@example.com', $content);
        $this->assertStringNotContainsString('c@example.com', $content);
    }

    /**
     * @return Tag[]
     */
    private function createTaggedContacts(): array
    {
        $tags = [];
        foreach (['a', 'b', 'c'] as $name) {
            $tag = new Tag('tag-'.$name);
            $this->em->persist($tag);

            $contact = new Lead();
            $contact->setEmail($name.'@example.com');
            $contact->addTag($tag);
            $this->em->persist($contact);

            $tags[] = $tag;
        }
        $this->em->flush();

        return $tags;
    }

    /**
     * @param int[] $tagIds
     */
    private function createReportWithDynamicTagFilter(array $tagIds): Report
    {
        $report = new Report();
        $report->setName('Report with dynamic tag filter');
        $report->setSource('leads');
        $report->setColumns(['l.email']);
        $report->setFilters([
            [
                'column'    => 'tag',
                'glue'      => 'and',
                'condition' => 'in',
                'dynamic'   => 1,
                'value'     => $tagIds,
            ],
        ]);

        $this->getContainer()->get(ReportModel::class)->saveEntity($report);

        return $report;
    }
}
