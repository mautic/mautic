<?php

namespace Mautic\CampaignBundle\Helper;

final class RemovedContactTracker
{
    private array $removedContacts = [];

    /**
     * @param int $campaignId
     * @param int $contactId
     */
    public function addRemovedContact($campaignId, $contactId): void
    {
        $this->removedContacts[$campaignId] ??= [];

        $this->removedContacts[$campaignId][$contactId] = $contactId;
    }

    /**
     * @param int $campaignId
     */
    public function addRemovedContacts($campaignId, array $contactIds): void
    {
        foreach ($contactIds as $contactId) {
            $this->addRemovedContact($campaignId, $contactId);
        }
    }

    /**
     * @param int $campaignId
     */
    public function clearRemovedContact($campaignId, int|string $contactId): void
    {
        unset($this->removedContacts[$campaignId][$contactId]);
    }

    /**
     * @param int $campaignId
     */
    public function wasContactRemoved($campaignId, int|string $contactId): bool
    {
        return !empty($this->removedContacts[$campaignId][$contactId]);
    }

    public function getRemovedContacts(): array
    {
        return $this->removedContacts;
    }
}
