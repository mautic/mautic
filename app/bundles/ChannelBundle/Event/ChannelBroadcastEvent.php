<?php

declare(strict_types=1);

namespace Mautic\ChannelBundle\Event;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\EventDispatcher\Event;

final class ChannelBroadcastEvent extends Event
{
    /**
     * Number of contacts successfully processed and/or failed per channel.
     */
    private array $results = [];

    /**
     * Min contact ID filter can be used for process parallelization.
     *
     * @var int|null
     */
    private $minContactIdFilter;

    /**
     * Max contact ID filter can be used for process parallelization.
     *
     * @var int|null
     */
    private $maxContactIdFilter;

    /**
     * How many contacts to load from the database.
     */
    private int $limit = 100;

    /**
     * How big batches to use to actually send.
     */
    private int $batch = 50;

    /**
     * If this is the A/B Test winner.
     */
    private bool $abTestWinner = false;

    private ?int $maxThreads = null;

    private ?int $threadId = null;

    private ?string $error = null;

    public function __construct(
        /**
         * Specific channel.
         */
        private readonly ?string $channel,
        /**
         * Specific ID of a specific channel.
         */
        private readonly string|int|null $id,
        private readonly ?OutputInterface $output = null,
    ) {
    }

    public function getChannel(): ?string
    {
        return $this->channel;
    }

    public function getId(): string|int|null
    {
        return $this->id;
    }

    /**
     * @param string $channelLabel
     * @param int    $successCount
     * @param int    $failedCount
     */
    public function setResults($channelLabel, $successCount, $failedCount = 0, array $failedRecipientsByList = []): void
    {
        $this->results[$channelLabel] = [
            'success'                => (int) $successCount,
            'failed'                 => (int) $failedCount,
            'failedRecipientsByList' => $failedRecipientsByList,
        ];
    }

    public function getResults(): array
    {
        return $this->results;
    }

    public function checkContext($channel): bool
    {
        if ($this->channel && $this->channel !== $channel) {
            return false;
        }

        return true;
    }

    public function getOutput(): ?OutputInterface
    {
        return $this->output;
    }

    /**
     * @param int $minContactIdFilter
     */
    public function setMinContactIdFilter($minContactIdFilter): void
    {
        $this->minContactIdFilter = $minContactIdFilter;
    }

    /**
     * @return int|null
     */
    public function getMinContactIdFilter()
    {
        return $this->minContactIdFilter;
    }

    /**
     * @param int $maxContactIdFilter
     */
    public function setMaxContactIdFilter($maxContactIdFilter): void
    {
        $this->maxContactIdFilter = $maxContactIdFilter;
    }

    /**
     * @return int|null
     */
    public function getMaxContactIdFilter()
    {
        return $this->maxContactIdFilter;
    }

    public function setLimit(int $limit): void
    {
        $this->limit = $limit;
    }

    public function getLimit(): int
    {
        return $this->limit;
    }

    public function setBatch(int $batch): void
    {
        $this->batch = $batch;
    }

    public function getBatch(): int
    {
        return $this->batch;
    }

    public function getMaxThreads(): ?int
    {
        return $this->maxThreads;
    }

    public function setMaxThreads(?int $maxThreads): void
    {
        $this->maxThreads = $maxThreads;
    }

    public function getThreadId(): ?int
    {
        return $this->threadId;
    }

    public function setThreadId(?int $threadId): void
    {
        $this->threadId = $threadId;
    }

    public function isAbTestWinner(): bool
    {
        return $this->abTestWinner;
    }

    public function setAbTestWinner(bool $abTestWinner): void
    {
        $this->abTestWinner = $abTestWinner;
    }

    /**
     * Gets the error that stopped the sending of a channel, for example an unavailable queue.
     */
    public function getError(): ?string
    {
        return $this->error;
    }

    /**
     * Sets the error that stopped the sending of a channel. The command shows it and ends with an error.
     */
    public function setError(string $error): void
    {
        $this->error = $error;
    }
}
