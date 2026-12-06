<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Diagnostics;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Mautic\EmailBundle\Diagnostics\Export\GroupAccumulator;
use Mautic\EmailBundle\Entity\ScannerDiagnostic;
use Mautic\LeadBundle\Tracker\Factory\DeviceDetectorFactory\DeviceDetectorFactoryInterface;

class ScannerDiagnosticsAggregator
{
    public const GROUP_HONEYPOT    = 'honeypot';
    public const GROUP_NO_HONEYPOT = 'no_honeypot';

    /**
     * Upper limits, in seconds, of the cumulative buckets for the time between a send and its first click or open.
     */
    private const SECONDS_BUCKETS = [
        '<=2s'   => 2,
        '<=10s'  => 10,
        '<=30s'  => 30,
        '<=60s'  => 60,
        '<=5min' => 300,
        '<=1h'   => 3600,
    ];

    // Anything later is counted as a week, so the figures per second stay a small map
    private const MAX_SECONDS = 604800;

    private const IP_WINDOW_SECONDS   = 30;
    private const LINK_WINDOW_SECONDS = 2;
    private const HISTOGRAM_CAP       = 5;
    private const TOP_USER_AGENTS     = 20;
    private const READ_BATCH = 2000;

    /**
     * @var array<string, array{0: string, 1: string}> user agent => [browser family, family and major version]
     */
    private array $browsers = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly DeviceDetectorFactoryInterface $deviceDetectorFactory,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function aggregate(?\DateTimeImmutable $since, ?int $emailId, int $minGroupSize): array
    {
        $overall      = $this->createGroups();
        $emails       = [];
        $belowMinimum = 0;

        foreach ($this->fetchEmailIds($since, $emailId) as $id) {
            $groups = $this->aggregateEmail($id, $since);

            foreach ($groups as $name => $group) {
                $overall[$name]->merge($group);
            }

            if ($groups[self::GROUP_HONEYPOT]->sends + $groups[self::GROUP_NO_HONEYPOT]->sends < $minGroupSize) {
                ++$belowMinimum;

                continue;
            }

            // Numbered, not identified: an email's ID has no use to whoever reads the export
            $emails['email_'.(count($emails) + 1)] = $this->buildGroups($groups, $minGroupSize);
        }

        return [
            'generated_at'                => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            'since'                       => $since?->format('Y-m-d'),
            'filtered_to_one_email'       => null !== $emailId,
            'min_group_size'              => $minGroupSize,
            'overall'                     => $this->buildGroups($overall, $minGroupSize),
            'emails_below_min_group_size' => $belowMinimum,
            'emails'                      => $emails,
        ];
    }

    /**
     * @return array<string, GroupAccumulator>
     */
    private function createGroups(): array
    {
        return [
            self::GROUP_HONEYPOT    => new GroupAccumulator(),
            self::GROUP_NO_HONEYPOT => new GroupAccumulator(),
        ];
    }

    /**
     * @return int[]
     */
    private function fetchEmailIds(?\DateTimeImmutable $since, ?int $emailId): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('DISTINCT email_id')
            ->from(MAUTIC_TABLE_PREFIX.ScannerDiagnostic::TABLE_NAME)
            ->where('email_id IS NOT NULL')
            ->andWhere('send_key IS NOT NULL')
            ->orderBy('email_id');

        $this->applyFilters($qb, $since, $emailId);

        return array_map(intval(...), $qb->executeQuery()->fetchFirstColumn());
    }

    /**
     * @return array<string, GroupAccumulator>
     */
    private function aggregateEmail(int $emailId, ?\DateTimeImmutable $since): array
    {
        $groups   = $this->createGroups();
        $current  = null;
        $rows     = [];
        $lastSend = '';
        $lastId   = 0;

        do {
            $qb = $this->connection->createQueryBuilder()
                ->select('id', 'send_key', 'date_added', 'event_type', 'redirect_id', 'seconds_after_send', 'ip_hash', 'user_agent', 'headers', 'is_https', 'bot_ratio_flagged')
                ->from(MAUTIC_TABLE_PREFIX.ScannerDiagnostic::TABLE_NAME)
                ->andWhere('send_key IS NOT NULL')
                ->andWhere('send_key > :lastSend OR (send_key = :sameSend AND id > :lastId)')
                ->orderBy('send_key')
                ->addOrderBy('id')
                ->setMaxResults(self::READ_BATCH)
                ->setParameter('lastSend', $lastSend)
                ->setParameter('sameSend', $lastSend)
                ->setParameter('lastId', $lastId);

            $this->applyFilters($qb, $since, $emailId);

            $batch = $qb->executeQuery()->fetchAllAssociative();

            foreach ($batch as $row) {
                if ($row['send_key'] !== $current) {
                    if ([] !== $rows) {
                        $this->addSend($rows, $groups);
                    }

                    $current = $row['send_key'];
                    $rows    = [];
                }

                $rows[]   = $row;
                $lastSend = (string) $row['send_key'];
                $lastId   = (int) $row['id'];
            }
        } while (self::READ_BATCH === count($batch));

        if ([] !== $rows) {
            $this->addSend($rows, $groups);
        }

        return $groups;
    }

    private function applyFilters(QueryBuilder $qb, ?\DateTimeImmutable $since, ?int $emailId): void
    {
        if (null !== $since) {
            $qb->andWhere('date_added >= :since')
                ->setParameter('since', $since->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        }

        if (null !== $emailId) {
            $qb->andWhere('email_id = :emailId')->setParameter('emailId', $emailId);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows   all the requests of one send
     * @param array<string, GroupAccumulator>  $groups
     */
    private function addSend(array $rows, array $groups): void
    {
        // id order is the insert order, which can differ from the request time
        usort($rows, static fn (array $a, array $b): int => [(string) $a['date_added'], (int) $a['id']] <=> [(string) $b['date_added'], (int) $b['id']]);

        $isHoneypot = false;

        foreach ($rows as $row) {
            if (ScannerDiagnostic::EVENT_HONEYPOT === $row['event_type']) {
                $isHoneypot = true;

                break;
            }
        }

        $group = $groups[$isHoneypot ? self::GROUP_HONEYPOT : self::GROUP_NO_HONEYPOT];
        ++$group->sends;

        $firstClick = null;
        $firstOpen  = null;
        $requests   = [];
        $links      = [];
        $labels     = [];
        $schemes    = [];
        $families   = [];

        foreach ($rows as $row) {
            $type = (string) $row['event_type'];
            $time = (new \DateTimeImmutable((string) $row['date_added'], new \DateTimeZone('UTC')))->getTimestamp();
            $ip   = (string) $row['ip_hash'];

            $group->events[$type] = ($group->events[$type] ?? 0) + 1;

            [$family, $label] = $this->classifyBrowser((string) ($row['user_agent'] ?? ''));
            $group->userAgents[$label] = ($group->userAgents[$label] ?? 0) + 1;
            $labels[$label]            = true;
            $schemes[1 === (int) $row['is_https'] ? 'https' : 'http'] = true;
            $families[$family]         = true;

            $this->addHeaders($group, $row, $family);

            if (null !== $row['bot_ratio_flagged']) {
                ++$group->evaluated;
                // The driver may return the column as the string "0", and (bool) "0" is true.
                if (1 === (int) $row['bot_ratio_flagged']) {
                    ++$group->flagged;
                }
            }

            $requests[] = [$time, $ip];

            if (ScannerDiagnostic::EVENT_CLICK === $type && null !== $row['redirect_id']) {
                $links[$ip][] = [$time, (string) $row['redirect_id']];
            }

            if (null !== $row['seconds_after_send']) {
                $seconds = min((int) $row['seconds_after_send'], self::MAX_SECONDS);

                if (ScannerDiagnostic::EVENT_CLICK === $type) {
                    $firstClick ??= $seconds;
                } elseif (ScannerDiagnostic::EVENT_OPEN === $type) {
                    $firstOpen ??= $seconds;
                }
            }
        }

        if (null !== $firstClick) {
            $group->firstClickSeconds[$firstClick] = ($group->firstClickSeconds[$firstClick] ?? 0) + 1;
        }

        if (null !== $firstOpen) {
            $group->firstOpenSeconds[$firstOpen] = ($group->firstOpenSeconds[$firstOpen] ?? 0) + 1;
        }

        foreach (array_keys($labels) as $label) {
            $group->addUserAgentSend($label);
        }

        $sendKey = (string) ($rows[0]['send_key'] ?? '');

        foreach (array_keys($schemes) as $scheme) {
            $group->addHeaderSend(GroupAccumulator::DIMENSION_SCHEME, $scheme, $sendKey);
        }

        foreach (array_keys($families) as $family) {
            $group->addHeaderSend(GroupAccumulator::DIMENSION_FAMILY, $family, $sendKey);
        }

        $ips = min($this->maxDistinctInWindow($requests, self::IP_WINDOW_SECONDS), self::HISTOGRAM_CAP);
        $group->ipBursts[$ips] = ($group->ipBursts[$ips] ?? 0) + 1;

        foreach ($links as $ipLinks) {
            $distinct = min($this->maxDistinctInWindow($ipLinks, self::LINK_WINDOW_SECONDS), self::HISTOGRAM_CAP);
            $group->linkBursts[$distinct] = ($group->linkBursts[$distinct] ?? 0) + 1;
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function addHeaders(GroupAccumulator $group, array $row, string $family): void
    {
        $stored  = $row['headers'];
        $headers = is_string($stored) ? json_decode($stored, true) : $stored;
        $headers = is_array($headers) ? $headers : [];
        $scheme  = 1 === (int) $row['is_https'] ? 'https' : 'http';

        foreach (ScannerDiagnosticsRecorder::HEADER_ALLOW_LIST as $name) {
            $header  = strtolower($name);
            $missing = !isset($headers[$header]);

            $group->addHeader(GroupAccumulator::DIMENSION_SCHEME, $scheme, $header, $missing);
            $group->addHeader(GroupAccumulator::DIMENSION_FAMILY, $family, $header, $missing);
        }
    }

    /**
     * @param array<int, array{0: int, 1: string}> $items [time, key], oldest first
     */
    private function maxDistinctInWindow(array $items, int $windowSeconds): int
    {
        $counts = [];
        $max    = 0;
        $left   = 0;

        foreach ($items as [$time, $key]) {
            $counts[$key] = ($counts[$key] ?? 0) + 1;

            while ($items[$left][0] < $time - $windowSeconds) {
                $leftKey = $items[$left][1];

                if (0 === --$counts[$leftKey]) {
                    unset($counts[$leftKey]);
                }

                ++$left;
            }

            $max = max($max, count($counts));
        }

        return $max;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function classifyBrowser(string $userAgent): array
    {
        if (isset($this->browsers[$userAgent])) {
            return $this->browsers[$userAgent];
        }

        if ('' === $userAgent) {
            return $this->browsers[$userAgent] = ['none', 'none'];
        }

        $detector = $this->deviceDetectorFactory->create($userAgent);
        $detector->parse();

        if ($detector->isBot()) {
            return $this->browsers[$userAgent] = ['bot', 'bot'];
        }

        $family = $detector->getClient('name');
        $family = is_string($family) && '' !== $family ? $family : 'unknown';

        $version = $detector->getClient('version');
        $major   = is_string($version) ? explode('.', $version)[0] : '';

        return $this->browsers[$userAgent] = [$family, '' !== $major && ctype_digit($major) ? $family.' '.$major : $family];
    }

    /**
     * @param array<string, GroupAccumulator> $groups
     *
     * @return array<string, array<string, mixed>>
     */
    private function buildGroups(array $groups, int $minGroupSize): array
    {
        return array_map(fn (GroupAccumulator $group): array => $this->buildGroup($group, $minGroupSize), $groups);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildGroup(GroupAccumulator $group, int $minGroupSize): array
    {
        if (0 === $group->sends) {
            return ['sends' => 0];
        }

        // Too few sends to say anything about them without pointing at them
        if ($group->sends < $minGroupSize) {
            return ['suppressed' => true];
        }

        return [
            'sends'                               => $group->sends,
            'events'                              => $group->events,
            'first_click_seconds'                 => $this->buildSeconds($group->firstClickSeconds, $minGroupSize),
            'first_open_seconds'                  => $this->buildSeconds($group->firstOpenSeconds, $minGroupSize),
            'user_agents'                         => $this->buildUserAgents($group->userAgents, $group->userAgentSends, $minGroupSize),
            'headers_missing_share'               => [
                'by_scheme'         => $this->buildHeaderShares($group->headers[GroupAccumulator::DIMENSION_SCHEME] ?? [], $group->headerSends[GroupAccumulator::DIMENSION_SCHEME] ?? [], $minGroupSize, false),
                'by_browser_family' => $this->buildHeaderShares($group->headers[GroupAccumulator::DIMENSION_FAMILY] ?? [], $group->headerSends[GroupAccumulator::DIMENSION_FAMILY] ?? [], $minGroupSize, true, $group->headerSendKeys[GroupAccumulator::DIMENSION_FAMILY] ?? []),
            ],
            'max_distinct_ips_within_30s'         => $this->buildHistogram($group->ipBursts),
            'max_distinct_links_per_ip_within_2s' => $this->buildHistogram($group->linkBursts),
            'flagged_by_existing_checks'          => [
                'bot_ratio_events_evaluated' => $group->evaluated,
                'bot_ratio_share'            => $group->evaluated > 0 ? $this->share($group->flagged, $group->evaluated) : null,
            ],
        ];
    }

    /**
     * @param array<int, int> $sends number of sends by seconds
     *
     * @return array<string, mixed>
     */
    private function buildSeconds(array $sends, int $minGroupSize): array
    {
        $count = array_sum($sends);

        if (0 === $count) {
            return ['count' => 0];
        }

        if ($count < $minGroupSize) {
            return ['suppressed' => true];
        }

        $cumulative = [];
        foreach (self::SECONDS_BUCKETS as $label => $limit) {
            $within = 0;

            foreach ($sends as $seconds => $number) {
                if ($seconds <= $limit) {
                    $within += $number;
                }
            }

            $cumulative[$label] = $this->share($within, $count);
        }

        $last = self::SECONDS_BUCKETS['<=1h'];

        return [
            'count'            => $count,
            'cumulative_share' => $cumulative,
            'more'             => $this->share(array_sum(array_filter($sends, static fn (int $seconds): bool => $seconds > $last, ARRAY_FILTER_USE_KEY)), $count),
            'median_seconds'   => $this->median($sends, $count),
        ];
    }

    /**
     * @param array<int, int> $sends number of sends by seconds
     */
    private function median(array $sends, int $count): int|float
    {
        ksort($sends);

        $lower = intdiv($count - 1, 2);
        $upper = intdiv($count, 2);
        $seen  = 0;
        $low   = null;

        foreach ($sends as $seconds => $number) {
            $seen += $number;

            if (null === $low && $seen > $lower) {
                $low = $seconds;
            }

            if ($seen > $upper) {
                $sum = (int) $low + $seconds;

                return 0 === $sum % 2 ? intdiv($sum, 2) : $sum / 2;
            }
        }

        return 0;
    }

    /**
     * @param array<string, int> $userAgents event counts
     * @param array<string, int> $sends      sends that included the label
     *
     * @return array<string, int>
     */
    private function buildUserAgents(array $userAgents, array $sends, int $minGroupSize): array
    {
        $labels = array_keys($userAgents);
        usort($labels, static fn (string $a, string $b): int => [$userAgents[$b], $a] <=> [$userAgents[$a], $b]);

        $result = [];
        $other  = 0;

        foreach ($labels as $label) {
            if (($sends[$label] ?? 0) < $minGroupSize || count($result) >= self::TOP_USER_AGENTS) {
                $other += $userAgents[$label];

                continue;
            }

            $result[$label] = $userAgents[$label];
        }

        if ($other > 0) {
            $result['other'] = $other;
        }

        return $result;
    }

    /**
     * @param array<string, array<string, array{missing: int, total: int}>> $buckets
     * @param array<string, int>                                            $bucketSends
     * @param array<string, array<string, true>>                            $bucketSendKeys
     *
     * @return array<string, array<string, float>>
     */
    private function buildHeaderShares(array $buckets, array $bucketSends, int $minGroupSize, bool $mergeSmall, array $bucketSendKeys = []): array
    {
        if ($mergeSmall) {
            [$buckets, $bucketSends] = $this->mergeSmallBuckets($buckets, $bucketSendKeys, $minGroupSize);
        }

        $result = [];

        foreach ($buckets as $bucket => $headers) {
            if (($bucketSends[$bucket] ?? 0) < $minGroupSize) {
                continue;
            }

            foreach ($headers as $header => $counts) {
                $result[$bucket][$header] = $this->share($counts['missing'], $counts['total']);
            }
        }

        ksort($result);

        return $result;
    }

    /**
     * @param array<string, array<string, array{missing: int, total: int}>> $buckets
     * @param array<string, array<string, true>>                            $bucketSendKeys
     *
     * @return array{0: array<string, array<string, array{missing: int, total: int}>>, 1: array<string, int>}
     */
    private function mergeSmallBuckets(array $buckets, array $bucketSendKeys, int $minGroupSize): array
    {
        $result = [];
        $keys   = [];

        foreach ($buckets as $bucket => $headers) {
            $supportKeys = $bucketSendKeys[$bucket] ?? [];
            $name        = count($supportKeys) < $minGroupSize ? 'other' : $bucket;
            $keys[$name] = ($keys[$name] ?? []) + $supportKeys;

            foreach ($headers as $header => $counts) {
                $own = $result[$name][$header] ?? ['missing' => 0, 'total' => 0];

                $result[$name][$header] = [
                    'missing' => $own['missing'] + $counts['missing'],
                    'total'   => $own['total'] + $counts['total'],
                ];
            }
        }

        $sends = [];

        foreach ($keys as $name => $sendKeys) {
            $sends[$name] = count($sendKeys);
        }

        return [$result, $sends];
    }

    /**
     * @param array<int, int> $counts
     *
     * @return array<string, float>
     */
    private function buildHistogram(array $counts): array
    {
        $total = array_sum($counts);

        if (0 === $total) {
            return [];
        }

        $result = [];

        for ($size = 1; $size <= self::HISTOGRAM_CAP; ++$size) {
            $label          = self::HISTOGRAM_CAP === $size ? $size.'+' : (string) $size;
            $result[$label] = $this->share($counts[$size] ?? 0, $total);
        }

        return $result;
    }

    private function share(int $part, int $whole): float
    {
        return round($part / $whole, 4);
    }
}
