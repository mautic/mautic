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

    /**
     * A listener can fail after the stat is saved. The email is not sent then, so the stat is marked for deletion.
     */
    public function storeStat(Stat $stat, $emailAddress): void
    {
        try {
            $this->emailStatModel->saveEntity($stat);
        } catch (\Throwable $error) {
            if (null !== $stat->getId()) {
                $this->deleteUs[] = $stat->getId();
            }

            throw $error;
        }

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
            $this->deleteUs = [];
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

    /**
     * The stats that could not be deleted stay marked, so that the next send deletes them.
     */
    public function reset(): void
    {
        $this->stats = [];
    }
}
