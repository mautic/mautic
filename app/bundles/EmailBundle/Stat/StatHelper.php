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
     * @var Reference[][] by email address and contact ID, because two contacts can have the same address
     */
    private array $stats = [];

    private array $deleteUs = [];

    public function __construct(
        private readonly EmailStatModel $emailStatModel,
    ) {
    }

    public function storeStat(Stat $stat, $emailAddress): void
    {
        $this->emailStatModel->saveEntity($stat);

        // to avoid Doctrine RAM issues, we're just going to hold onto ID references
        $reference                                           = new Reference($stat);
        $this->stats[$emailAddress][$reference->getLeadId()] = $reference;

        // clear stat from doctrine memory
        $this->emailStatModel->getRepository()->detachEntity($stat);
    }

    public function deletePending(): void
    {
        if (count($this->deleteUs)) {
            $this->emailStatModel->getRepository()->deleteStats($this->deleteUs);
        }
    }

    public function markForDeletion(Reference $stat): void
    {
        $this->deleteUs[] = $stat->getStatId();
    }

    /**
     * @param ?int $contactId Without it, the stat of the last contact with this address is returned
     *
     * @return Reference
     *
     * @throws StatNotFoundException
     */
    public function getStat($emailAddress, ?int $contactId = null)
    {
        $stats = $this->stats[$emailAddress] ?? [];
        $stat  = null === $contactId ? end($stats) : ($stats[$contactId] ?? false);

        return $stat ?: throw new StatNotFoundException();
    }

    public function reset(): void
    {
        $this->deleteUs = [];
        $this->stats    = [];
    }
}
