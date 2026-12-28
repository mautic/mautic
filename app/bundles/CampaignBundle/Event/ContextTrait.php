<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Event;

use Mautic\CampaignBundle\Entity\Event;

trait ContextTrait
{
    abstract public function getEvent(): Event;

    /**
     * Check if an event is applicable.
     */
    public function checkContext(string $eventType): bool
    {
        return strtolower($eventType) === strtolower((string) $this->getEvent()->getType());
    }
}
