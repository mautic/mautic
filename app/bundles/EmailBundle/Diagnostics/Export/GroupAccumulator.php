<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Diagnostics\Export;

use Mautic\EmailBundle\Entity\ScannerDiagnostic;

final class GroupAccumulator
{
    public const DIMENSION_SCHEME = 'scheme';
    public const DIMENSION_FAMILY = 'family';

    public int $sends = 0;

    /**
     * @var array<string, int>
     */
    public array $events = [
        ScannerDiagnostic::EVENT_HONEYPOT => 0,
        ScannerDiagnostic::EVENT_CLICK    => 0,
        ScannerDiagnostic::EVENT_OPEN     => 0,
    ];

    /**
     * @var array<int, int>
     */
    public array $firstClickSeconds = [];

    public array $firstOpenSeconds = [];

    /**
     * @var array<string, int>
     */
    public array $userAgents = [];

    /**
     * Sends that included each user-agent label. Suppression uses this, not the event count.
     *
     * @var array<string, int>
     */
    public array $userAgentSends = [];

    /**
     * @var array<string, array<string, array<string, array{missing: int, total: int}>>>
     */
    public array $headers = [];

    /**
     * Sends that included each scheme or browser-family bucket.
     *
     * @var array<string, array<string, int>>
     */
    public array $headerSends = [];

    /**
     * @var array<string, array<string, array<string, true>>>
     */
    public array $headerSendKeys = [];

    /**
     * Number of sends by their most distinct IP addresses within 30 seconds, capped.
     *
     * @var array<int, int>
     */
    public array $ipBursts = [];

    /**
     * @var array<int, int>
     */
    public array $linkBursts = [];

    public int $flagged   = 0;
    public int $evaluated = 0;

    public function addHeader(string $dimension, string $bucket, string $header, bool $missing): void
    {
        $counts = $this->headers[$dimension][$bucket][$header] ?? ['missing' => 0, 'total' => 0];

        $this->headers[$dimension][$bucket][$header] = [
            'missing' => $counts['missing'] + ($missing ? 1 : 0),
            'total'   => $counts['total'] + 1,
        ];
    }

    public function addUserAgentSend(string $label): void
    {
        $this->userAgentSends[$label] = ($this->userAgentSends[$label] ?? 0) + 1;
    }

    public function addHeaderSend(string $dimension, string $bucket, string $sendKey): void
    {
        $this->headerSends[$dimension][$bucket] = ($this->headerSends[$dimension][$bucket] ?? 0) + 1;
        $this->headerSendKeys[$dimension][$bucket][$sendKey] = true;
    }

    public function merge(self $other): void
    {
        $this->sends += $other->sends;
        $this->flagged += $other->flagged;
        $this->evaluated += $other->evaluated;

        foreach ($other->events as $type => $count) {
            $this->events[$type] = ($this->events[$type] ?? 0) + $count;
        }

        $this->firstClickSeconds = $this->sum($this->firstClickSeconds, $other->firstClickSeconds);
        $this->firstOpenSeconds  = $this->sum($this->firstOpenSeconds, $other->firstOpenSeconds);
        $this->userAgents        = $this->sum($this->userAgents, $other->userAgents);
        $this->userAgentSends    = $this->sum($this->userAgentSends, $other->userAgentSends);
        $this->ipBursts          = $this->sum($this->ipBursts, $other->ipBursts);
        $this->linkBursts        = $this->sum($this->linkBursts, $other->linkBursts);

        foreach ($other->headerSends as $dimension => $buckets) {
            foreach ($buckets as $bucket => $sends) {
                $this->headerSends[$dimension][$bucket] = ($this->headerSends[$dimension][$bucket] ?? 0) + $sends;
            }
        }

        foreach ($other->headerSendKeys as $dimension => $buckets) {
            foreach ($buckets as $bucket => $sendKeys) {
                $this->headerSendKeys[$dimension][$bucket] = ($this->headerSendKeys[$dimension][$bucket] ?? []) + $sendKeys;
            }
        }

        foreach ($other->headers as $dimension => $buckets) {
            foreach ($buckets as $bucket => $headers) {
                foreach ($headers as $header => $counts) {
                    $own = $this->headers[$dimension][$bucket][$header] ?? ['missing' => 0, 'total' => 0];

                    $this->headers[$dimension][$bucket][$header] = [
                        'missing' => $own['missing'] + $counts['missing'],
                        'total'   => $own['total'] + $counts['total'],
                    ];
                }
            }
        }
    }

    /**
     * @template K of int|string
     *
     * @param array<K, int> $first
     * @param array<K, int> $second
     *
     * @return array<K, int>
     */
    private function sum(array $first, array $second): array
    {
        foreach ($second as $key => $count) {
            $first[$key] = ($first[$key] ?? 0) + $count;
        }

        return $first;
    }
}
