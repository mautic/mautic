<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Membership\Exception;

final class RunLimitReachedException extends \Exception
{
    public function __construct(
        private readonly int $contactsProcessed
    )
    {
        parent::__construct();
    }

    public function getContactsProcessed(): int
    {
        return $this->contactsProcessed;
    }
}
