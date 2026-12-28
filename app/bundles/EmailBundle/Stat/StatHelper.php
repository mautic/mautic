<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Stat;

use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Model\EmailStatModel;
use Mautic\EmailBundle\Stat\Exception\StatNotFoundException;

final class StatHelper
{
    /**
     * Just store email ID and lead ID to avoid doctrine RAM issues with entities.
     *
     * @var Reference[]
     */
    private array $stats = [];

    private array $deleteUs = [];

    /**
     * @var array<string, Stat[]> the stats of the contacts in the batch, by email address
     */
    private array $queuedStats = [];

    public function __construct(
        private readonly EmailStatModel $emailStatModel,
    ) {
    }

    public function storeStat(Stat $stat, $emailAddress): void
    {
        $this->emailStatModel->saveEntity($stat);

        // to avoid Doctrine RAM issues, we're just going to hold onto ID references
        $this->stats[$emailAddress] = new Reference($stat);

        // clear stat from doctrine memory
        $this->emailStatModel->getRepository()->detachEntity($stat);
    }

    /**
     * Keeps the stat of a contact who joins a batch until saveQueuedStats(), so that the contact does not count as sent when the batch is never sent.
     */
    public function queueStat(Stat $stat, string $emailAddress): void
    {
        $this->queuedStats[$emailAddress][] = $stat;
    }

    /**
     * Saves the stats of the contacts with these email addresses. Call it right before their message is sent. After an error it must not be sent, so none of these stats stays saved.
     *
     * @param string[] $emailAddresses
     */
    public function saveQueuedStats(array $emailAddresses): void
    {
        $queuedStats = array_intersect_key($this->queuedStats, array_flip($emailAddresses));
        if ([] === $queuedStats) {
            return;
        }

        $stats      = array_merge(...array_values($queuedStats));
        $repository = $this->emailStatModel->getRepository();

        try {
            $this->emailStatModel->saveEntities($stats);
        } catch (\Throwable $error) {
            $savedStatIds = array_filter(array_map(static fn (Stat $stat): ?string => $stat->getId(), $stats));
            if ([] !== $savedStatIds) {
                $repository->deleteStats($savedStatIds);
            }

            throw $error;
        } finally {
            $repository->detachEntities($stats);
        }

        foreach ($queuedStats as $emailAddress => $statsOfAddress) {
            $this->stats[$emailAddress] = new Reference(end($statsOfAddress));
        }

        $this->queuedStats = array_diff_key($this->queuedStats, $queuedStats);
    }

    public function deletePending(): void
    {
        if (count($this->deleteUs)) {
            $this->emailStatModel->getRepository()->deleteStats($this->deleteUs);
            $this->deleteUs = [];
        }
    }

    public function markForDeletion(Reference $stat): void
    {
        $this->deleteUs[] = $stat->getStatId();
    }

    /**
     * @return Reference
     *
     * @throws StatNotFoundException
     */
    public function getStat($emailAddress)
    {
        if (!isset($this->stats[$emailAddress])) {
            throw new StatNotFoundException();
        }

        return $this->stats[$emailAddress];
    }

    public function reset(): void
    {
        $this->deleteUs    = [];
        $this->stats       = [];
        $this->queuedStats = [];
    }
}
