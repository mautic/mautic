<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Membership\Exception;

final class RunLimitReachedException extends \Exception
{
    private readonly int $contactsProcessed;

    public function __construct(int $contactsProcessed)
    {
        $this->contactsProcessed = $contactsProcessed;

        parent::__construct();
    }

    public function getContactsProcessed(): int
    {
        return $this->contactsProcessed;
    }
}
