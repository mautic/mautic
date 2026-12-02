<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Command\ExportScannerDiagnosticsCommand;
use Mautic\EmailBundle\Diagnostics\ScannerDiagnosticsAggregator;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\ScannerDiagnostic;
use Mautic\PageBundle\Entity\Redirect;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ScannerDiagnosticsExportFunctionalTest extends MauticMysqlTestCase
{
    private const BASE_TIME = '2026-01-10 12:00:00';

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.6099.109 Safari/537.36';
    private const FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:121.0) Gecko/20100101 Firefox/121.0';
    private const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    private int $emailId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->emailId = $this->createEmail('Export');
    }

    public function testSendsAreSplitIntoAHoneypotGroupAndEveryoneElse(): void
    {
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_HONEYPOT);
        $this->addRow('send-a', 1, ScannerDiagnostic::EVENT_CLICK);
        $this->addRow('send-b', 0, ScannerDiagnostic::EVENT_CLICK);
        $this->addRow('send-c', 0, ScannerDiagnostic::EVENT_OPEN);

        $report = $this->aggregate();

        $this->assertSame(1, $report['overall']['honeypot']['sends']);
        $this->assertSame(
            [ScannerDiagnostic::EVENT_HONEYPOT => 1, ScannerDiagnostic::EVENT_CLICK => 1, ScannerDiagnostic::EVENT_OPEN => 0],
            $report['overall']['honeypot']['events']
        );
        $this->assertSame(2, $report['overall']['no_honeypot']['sends']);
        $this->assertSame(
            [ScannerDiagnostic::EVENT_HONEYPOT => 0, ScannerDiagnostic::EVENT_CLICK => 1, ScannerDiagnostic::EVENT_OPEN => 1],
            $report['overall']['no_honeypot']['events']
        );
        $this->assertSame(['email_1'], array_keys($report['emails']));
        $this->assertSame(3, $report['emails']['email_1']['honeypot']['sends'] + $report['emails']['email_1']['no_honeypot']['sends']);
    }

    public function testTheTimeToTheFirstClickIsBucketedAndOnlyTheFirstClickCounts(): void
    {
        // The first click of the first send is 1 second after the send, the second one 100 seconds after
        $this->addRow('send-1', 0, ScannerDiagnostic::EVENT_CLICK, ['seconds_after_send' => 1]);
        $this->addRow('send-1', 5, ScannerDiagnostic::EVENT_CLICK, ['seconds_after_send' => 100]);
        $this->addRow('send-2', 0, ScannerDiagnostic::EVENT_CLICK, ['seconds_after_send' => 5]);
        $this->addRow('send-3', 0, ScannerDiagnostic::EVENT_CLICK, ['seconds_after_send' => 40]);
        $this->addRow('send-4', 0, ScannerDiagnostic::EVENT_CLICK, ['seconds_after_send' => 4000]);

        $clicks = $this->aggregate()['overall']['no_honeypot']['first_click_seconds'];

        $this->assertSame(4, $clicks['count']);
        $this->assertSame(
            ['<=2s' => 0.25, '<=10s' => 0.5, '<=30s' => 0.5, '<=60s' => 0.75, '<=5min' => 0.75, '<=1h' => 0.75],
            $clicks['cumulative_share']
        );
        $this->assertEqualsWithDelta(0.25, $clicks['more'], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(22.5, $clicks['median_seconds'], 0.001);
        $this->assertSame(['count' => 0], $this->aggregate()['overall']['no_honeypot']['first_open_seconds']);
    }

    public function testTheTimeToTheFirstOpenIsKeptApartFromClicks(): void
    {
        $this->addRow('send-1', 0, ScannerDiagnostic::EVENT_OPEN, ['seconds_after_send' => 3]);
        $this->addRow('send-1', 1, ScannerDiagnostic::EVENT_CLICK, ['seconds_after_send' => 4]);

        $overall = $this->aggregate()['overall']['no_honeypot'];

        $this->assertSame(3, $overall['first_open_seconds']['median_seconds']);
        $this->assertSame(4, $overall['first_click_seconds']['median_seconds']);
    }

    public function testGroupsSmallerThanTheMinimumAreLeftOut(): void
    {
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_HONEYPOT);
        $this->addRow('send-b', 0, ScannerDiagnostic::EVENT_CLICK);
        $this->addRow('send-c', 0, ScannerDiagnostic::EVENT_CLICK);
        $this->addRow('send-d', 0, ScannerDiagnostic::EVENT_CLICK);

        $otherEmailId = $this->createEmail('Small');
        $this->addRow('send-e', 0, ScannerDiagnostic::EVENT_CLICK, [], $otherEmailId);

        $report = $this->aggregate(minGroupSize: 3);

        $this->assertSame(['suppressed' => true], $report['overall']['honeypot']);
        $this->assertSame(4, $report['overall']['no_honeypot']['sends']);
        $this->assertSame(1, $report['emails_below_min_group_size'], 'the email with a single send is not listed');
        $this->assertSame(['email_1'], array_keys($report['emails']));
        $this->assertSame(['suppressed' => true], $report['emails']['email_1']['honeypot']);
        $this->assertSame(3, $report['emails']['email_1']['no_honeypot']['sends']);
    }

    public function testAGroupWithNoSendsHasNothingToHide(): void
    {
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_CLICK);

        $this->assertSame(['sends' => 0], $this->aggregate()['overall']['honeypot']);
    }

    public function testUserAgentsAreOnlyTheBrowserAndItsMajorVersion(): void
    {
        foreach (['a', 'b', 'c'] as $send) {
            $this->addRow('send-'.$send, 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::CHROME]);
        }

        $this->addRow('send-d', 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::FIREFOX]);
        $this->addRow('send-e', 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::GOOGLEBOT]);
        $this->addRow('send-f', 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::GOOGLEBOT]);
        $this->addRow('send-g', 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => null]);

        $userAgents = $this->aggregate(minGroupSize: 2)['overall']['no_honeypot']['user_agents'];

        $this->assertSame(['Chrome 120' => 3, 'bot' => 2, 'other' => 2], $userAgents, 'Firefox and the missing user agent are too few to list');
    }

    public function testAUserAgentNeedsSupportFromEnoughSends(): void
    {
        for ($second = 0; $second < 5; ++$second) {
            $this->addRow('send-firefox', $second, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::FIREFOX]);
        }

        foreach (['a', 'b', 'c', 'd'] as $send) {
            $this->addRow('send-'.$send, 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::CHROME]);
        }

        $userAgents = $this->aggregate(minGroupSize: 5)['overall']['no_honeypot']['user_agents'];

        $this->assertSame(['other' => 9], $userAgents, 'five requests from one send do not publish that browser');
    }

    public function testTheShareOfEventsWithoutAHeaderIsGivenByScheme(): void
    {
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_CLICK, ['is_https' => 1, 'headers' => ['accept' => 'text/html', 'sec-fetch-mode' => 'navigate']]);
        $this->addRow('send-b', 0, ScannerDiagnostic::EVENT_CLICK, ['is_https' => 1, 'headers' => ['accept' => 'text/html']]);
        $this->addRow('send-c', 0, ScannerDiagnostic::EVENT_CLICK, ['is_https' => 0, 'headers' => []]);

        $byScheme = $this->aggregate()['overall']['no_honeypot']['headers_missing_share']['by_scheme'];

        $this->assertEqualsWithDelta(0.0, $byScheme['https']['accept'], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(0.5, $byScheme['https']['sec-fetch-mode'], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(1.0, $byScheme['http']['accept'], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(1.0, $byScheme['http']['sec-fetch-mode'], PHP_FLOAT_EPSILON);
    }

    public function testTheShareOfEventsWithoutAHeaderIsGivenByBrowserFamilyAndSmallFamiliesAreMerged(): void
    {
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::CHROME, 'headers' => ['accept' => 'x']]);
        $this->addRow('send-b', 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::CHROME, 'headers' => []]);
        $this->addRow('send-c', 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::FIREFOX, 'headers' => []]);

        $byFamily = $this->aggregate(minGroupSize: 2)['overall']['no_honeypot']['headers_missing_share']['by_browser_family'];

        $this->assertSame(['Chrome'], array_keys($byFamily), 'a family with a single event is not listed, and one merged group of a single event neither');
        $this->assertEqualsWithDelta(0.5, $byFamily['Chrome']['accept'], PHP_FLOAT_EPSILON);
    }

    public function testASendThatUsedTwoSmallFamiliesCountsOnceWhenTheyArePooled(): void
    {
        foreach (['a', 'b', 'c', 'd', 'e'] as $send) {
            $this->addRow('send-chrome-'.$send, 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::CHROME, 'headers' => ['accept' => 'x']]);
        }

        foreach (['a', 'b', 'c'] as $send) {
            $this->addRow('send-both-'.$send, 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::FIREFOX, 'headers' => []]);
            $this->addRow('send-both-'.$send, 1, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::GOOGLEBOT, 'headers' => ['accept' => 'x']]);
        }

        $byFamily = $this->aggregate(minGroupSize: 5)['overall']['no_honeypot']['headers_missing_share']['by_browser_family'];

        $this->assertSame(['Chrome'], array_keys($byFamily), 'three sends that are both Firefox and a bot are not six sends');
    }

    public function testPooledFamiliesArePublishedWhenEnoughDistinctSendsSupportThem(): void
    {
        foreach (['a', 'b', 'c'] as $send) {
            $this->addRow('send-firefox-'.$send, 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::FIREFOX, 'headers' => []]);
        }

        foreach (['a', 'b'] as $send) {
            $this->addRow('send-bot-'.$send, 0, ScannerDiagnostic::EVENT_CLICK, ['user_agent' => self::GOOGLEBOT, 'headers' => ['accept' => 'x']]);
        }

        $byFamily = $this->aggregate(minGroupSize: 5)['overall']['no_honeypot']['headers_missing_share']['by_browser_family'];

        $this->assertSame(['other'], array_keys($byFamily));
        $this->assertEqualsWithDelta(0.6, $byFamily['other']['accept'], PHP_FLOAT_EPSILON);
    }

    public function testAHeaderBucketNeedsSupportFromEnoughSends(): void
    {
        for ($second = 0; $second < 5; ++$second) {
            $this->addRow('send-http', $second, ScannerDiagnostic::EVENT_CLICK, ['is_https' => 0, 'headers' => []]);
        }

        foreach (['a', 'b', 'c', 'd'] as $send) {
            $this->addRow('send-'.$send, 0, ScannerDiagnostic::EVENT_CLICK, ['is_https' => 1, 'headers' => ['accept' => 'text/html']]);
        }

        $byScheme = $this->aggregate(minGroupSize: 5)['overall']['no_honeypot']['headers_missing_share']['by_scheme'];

        $this->assertSame([], $byScheme, 'five requests from one send do not publish that scheme');
    }

    public function testMetricsFollowTheRequestTimeWhenInsertOrderDoesNot(): void
    {
        $later = $this->createRedirect('later');
        $earlier = $this->createRedirect('earlier');

        $this->addRow('send-a', 3, ScannerDiagnostic::EVENT_CLICK, ['ip_hash' => 'scanner', 'redirect_id' => $later, 'seconds_after_send' => 3]);
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_CLICK, ['ip_hash' => 'scanner', 'redirect_id' => $earlier, 'seconds_after_send' => 0]);

        $group = $this->aggregate()['overall']['no_honeypot'];

        $this->assertSame(0, $group['first_click_seconds']['median_seconds']);
        $this->assertSame(
            ['1' => 1.0, '2' => 0.0, '3' => 0.0, '4' => 0.0, '5+' => 0.0],
            $group['max_distinct_links_per_ip_within_2s']
        );
    }

    public function testSeveralIpAddressesOfOneSendWithinHalfAMinuteAreCounted(): void
    {
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_CLICK, ['ip_hash' => 'ip-one']);
        $this->addRow('send-a', 10, ScannerDiagnostic::EVENT_CLICK, ['ip_hash' => 'ip-two']);
        $this->addRow('send-a', 20, ScannerDiagnostic::EVENT_OPEN, ['ip_hash' => 'ip-three']);
        $this->addRow('send-b', 0, ScannerDiagnostic::EVENT_CLICK, ['ip_hash' => 'ip-one']);
        $this->addRow('send-b', 25, ScannerDiagnostic::EVENT_CLICK, ['ip_hash' => 'ip-two']);
        $this->addRow('send-b', 50, ScannerDiagnostic::EVENT_OPEN, ['ip_hash' => 'ip-three']);

        $this->assertSame(
            ['1' => 0.0, '2' => 0.5, '3' => 0.5, '4' => 0.0, '5+' => 0.0],
            $this->aggregate()['overall']['no_honeypot']['max_distinct_ips_within_30s']
        );
    }

    public function testSeveralLinksFromOneIpAddressWithinTwoSecondsAreCounted(): void
    {
        $links = [$this->createRedirect('one'), $this->createRedirect('two'), $this->createRedirect('three')];

        // One address opens all three links at once
        foreach ($links as $link) {
            $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_CLICK, ['ip_hash' => 'scanner', 'redirect_id' => $link]);
        }

        // Another one opens the same link twice
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_CLICK, ['ip_hash' => 'person', 'redirect_id' => $links[0]]);
        $this->addRow('send-a', 1, ScannerDiagnostic::EVENT_CLICK, ['ip_hash' => 'person', 'redirect_id' => $links[0]]);

        $this->assertSame(
            ['1' => 0.5, '2' => 0.0, '3' => 0.5, '4' => 0.0, '5+' => 0.0],
            $this->aggregate()['overall']['no_honeypot']['max_distinct_links_per_ip_within_2s']
        );
    }

    public function testTheShareOfEventsTheExistingChecksFlaggedIsGiven(): void
    {
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_CLICK, ['bot_ratio_flagged' => 1]);
        $this->addRow('send-b', 0, ScannerDiagnostic::EVENT_CLICK, ['bot_ratio_flagged' => 0]);
        $this->addRow('send-c', 0, ScannerDiagnostic::EVENT_CLICK, ['bot_ratio_flagged' => null]);

        $this->assertSame(
            ['bot_ratio_events_evaluated' => 2, 'bot_ratio_share' => 0.5],
            $this->aggregate()['overall']['no_honeypot']['flagged_by_existing_checks']
        );
    }

    public function testOnlyRequestsFromTheGivenDateAndEmailAreIncluded(): void
    {
        $this->addRow('send-old', 0, ScannerDiagnostic::EVENT_CLICK, ['date_added' => '2025-12-01 10:00:00']);
        $this->addRow('send-new', 0, ScannerDiagnostic::EVENT_CLICK);
        $this->addRow('send-other', 0, ScannerDiagnostic::EVENT_CLICK, [], $this->createEmail('Other'));

        $this->assertSame(3, $this->aggregate()['overall']['no_honeypot']['sends']);
        $this->assertSame(2, $this->aggregate(since: new \DateTimeImmutable('2026-01-01', new \DateTimeZone('UTC')))['overall']['no_honeypot']['sends']);
        $this->assertSame(2, $this->aggregate(emailId: $this->emailId)['overall']['no_honeypot']['sends']);
        $this->assertTrue($this->aggregate(emailId: $this->emailId)['filtered_to_one_email']);
    }

    public function testASendThatCrossesAReadBatchIsCountedOnce(): void
    {
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_CLICK);
        $this->addRow('send-b', 0, ScannerDiagnostic::EVENT_OPEN);

        $table   = MAUTIC_TABLE_PREFIX.ScannerDiagnostic::TABLE_NAME;
        $columns = 'date_added, event_type, email_id, send_key, redirect_id, seconds_after_send, ip_hash, ip_network, user_agent, headers, is_https, bot_ratio_flagged';

        for ($i = 0; $i < 12; ++$i) {
            $this->connection->executeStatement(
                "INSERT INTO {$table} ({$columns}) SELECT {$columns} FROM {$table} WHERE send_key = :sendKey",
                ['sendKey' => 'send-a']
            );
        }

        $overall = $this->aggregate()['overall']['no_honeypot'];

        $this->assertSame(2, $overall['sends']);
        $this->assertSame(4096, $overall['events'][ScannerDiagnostic::EVENT_CLICK]);
        $this->assertSame(1, $overall['events'][ScannerDiagnostic::EVENT_OPEN]);
    }

    public function testRequestsOfNoKnownSendAreLeftOut(): void
    {
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_CLICK);
        $this->addRow(null, 0, ScannerDiagnostic::EVENT_CLICK);

        $report = $this->aggregate();

        $this->assertSame(1, $report['overall']['no_honeypot']['sends']);
        $this->assertSame(1, $report['overall']['no_honeypot']['events'][ScannerDiagnostic::EVENT_CLICK]);
    }

    public function testTheJsonExportHoldsNoIdentifier(): void
    {
        $link = $this->createRedirect('secret-redirect');
        $this->addRow('SENDKEYSECRET001', 0, ScannerDiagnostic::EVENT_HONEYPOT, ['ip_hash' => 'IPHASHSECRET0001', 'ip_network' => '203.0.113.0/24', 'user_agent' => self::CHROME]);
        $this->addRow('SENDKEYSECRET001', 1, ScannerDiagnostic::EVENT_CLICK, ['ip_hash' => 'IPHASHSECRET0001', 'ip_network' => '203.0.113.0/24', 'user_agent' => self::CHROME, 'redirect_id' => $link, 'seconds_after_send' => 2]);

        $tester = $this->runExport(['--min-group-size' => '1']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $json = $tester->getDisplay();
        $this->assertIsArray(json_decode($json, true), 'the output is valid JSON');

        foreach (['SENDKEYSECRET001', 'IPHASHSECRET0001', '203.0.113', '6099', 'Windows', 'AppleWebKit'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $json);
        }

        $this->assertStringContainsString('Chrome 120', $json);
        $this->assertDoesNotMatchRegularExpression('/"(email_id|redirect_id|send_key|ip_hash|ip_network|lead_id)"/', $json);
    }

    public function testTheCsvExportHasOneRowForEachFigure(): void
    {
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_HONEYPOT);
        $this->addRow('send-a', 1, ScannerDiagnostic::EVENT_CLICK, ['seconds_after_send' => 2]);

        $tester = $this->runExport(['--format' => 'csv', '--min-group-size' => '1']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());

        $lines = explode("\n", trim($tester->getDisplay()));
        $this->assertSame('scope,group,metric,value', $lines[0]);
        $this->assertContains('overall,honeypot,sends,1', $lines);
        $this->assertContains('overall,honeypot,events.click,1', $lines);
        $this->assertContains('overall,honeypot,first_click_seconds.cumulative_share.<=2s,1', $lines);
        $this->assertContains('email_1,honeypot,sends,1', $lines);
    }

    public function testTheExportCanBeWrittenToAFile(): void
    {
        $this->addRow('send-a', 0, ScannerDiagnostic::EVENT_CLICK);
        $file = sys_get_temp_dir().'/scanner-diagnostics-'.uniqid().'.json';

        try {
            $tester = $this->runExport(['--min-group-size' => '1', '--output' => $file]);

            $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
            $this->assertFileExists($file);
            $this->assertSame(1, json_decode((string) file_get_contents($file), true)['overall']['no_honeypot']['sends']);
        } finally {
            @unlink($file);
        }
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('invalidOptionsProvider')]
    public function testInvalidOptionsAreRefused(array $options): void
    {
        $this->assertSame(Command::INVALID, $this->runExport($options)->getStatusCode());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function invalidOptionsProvider(): iterable
    {
        yield 'unknown format' => [['--format' => 'xml']];
        yield 'minimum of zero' => [['--min-group-size' => '0']];
        yield 'minimum that is not a number' => [['--min-group-size' => 'many']];
        yield 'date that does not exist' => [['--since' => '2026-02-31']];
        yield 'date in the wrong format' => [['--since' => '31/01/2026']];
        yield 'email that is not a number' => [['--email-id' => 'abc']];
    }

    /**
     * @param array<string, string> $options
     */
    private function runExport(array $options): CommandTester
    {
        return $this->testSymfonyCommand(ExportScannerDiagnosticsCommand::COMMAND_NAME, $options);
    }

    /**
     * @return array<string, mixed>
     */
    private function aggregate(?\DateTimeImmutable $since = null, ?int $emailId = null, int $minGroupSize = 1): array
    {
        $aggregator = self::getContainer()->get(ScannerDiagnosticsAggregator::class);
        $this->assertInstanceOf(ScannerDiagnosticsAggregator::class, $aggregator);

        return $aggregator->aggregate($since, $emailId, $minGroupSize);
    }

    private function createEmail(string $name): int
    {
        $email = new Email();
        $email->setName($name);
        $email->setSubject($name);
        $email->setEmailType('template');
        $email->setIsPublished(true);
        $this->em->persist($email);
        $this->em->flush();

        return (int) $email->getId();
    }

    private function createRedirect(string $id): int
    {
        $redirect = new Redirect();
        $redirect->setUrl('https://example.org/'.$id);
        $redirect->setRedirectId($id);
        $this->em->persist($redirect);
        $this->em->flush();

        return $redirect->getId();
    }

    /**
     * @param array<string, mixed> $values
     */
    private function addRow(?string $sendKey, int $secondsLater, string $eventType, array $values = [], ?int $emailId = null): void
    {
        $date = (new \DateTimeImmutable(self::BASE_TIME, new \DateTimeZone('UTC')))->modify("+{$secondsLater} seconds")->format('Y-m-d H:i:s');

        $values += [
            'date_added'         => $date,
            'event_type'         => $eventType,
            'email_id'           => $emailId ?? $this->emailId,
            'send_key'           => $sendKey,
            'redirect_id'        => null,
            'seconds_after_send' => null,
            'ip_hash'            => 'ip-default',
            'ip_network'         => '198.51.100.0/24',
            'user_agent'         => self::CHROME,
            'is_https'           => 1,
            'bot_ratio_flagged'  => null,
        ];

        $values['headers'] = json_encode($values['headers'] ?? [], JSON_THROW_ON_ERROR);

        $this->connection->insert(MAUTIC_TABLE_PREFIX.ScannerDiagnostic::TABLE_NAME, $values);
    }
}
