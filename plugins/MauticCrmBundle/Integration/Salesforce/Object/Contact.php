<?php

declare(strict_types=1);

namespace MauticPlugin\MauticCrmBundle\Integration\Salesforce\Object;

final readonly class Contact
{
    public const string OBJECT = 'Contact';

    public function __construct(
        private string $id,
        private string $campaignId,
        private bool $isDeleted,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getCampaignId(): string
    {
        return $this->campaignId;
    }

    public function getisDeleted(): bool
    {
        return $this->isDeleted;
    }
}
