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
        $this->stats[$emailAddress] = new Reference($stat);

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

    /**
     * The stats that could not be deleted stay marked, so that the next send deletes them.
     */
    public function reset(): void
    {
        $this->stats = [];
    }
}
