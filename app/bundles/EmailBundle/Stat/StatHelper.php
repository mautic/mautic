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
     * @var array<string, array<string, Stat[]>> the stats of the contacts in the batch, by sender and email address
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
    public function queueStat(Stat $stat, string $emailAddress, string $sender): void
    {
        $this->queuedStats[$sender][$emailAddress][] = $stat;
    }

    /**
     * Saves the stats of the contacts who get the message of this sender. Call it right before the message is sent. After an error it must not be sent, so none of these stats stays saved.
     */
    public function saveQueuedStats(string $sender): void
    {
        $queuedStats = $this->queuedStats[$sender] ?? [];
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

        unset($this->queuedStats[$sender]);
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
