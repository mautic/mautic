<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Entity;

interface ChannelInterface
{
    /**
     * @return string
     */
    public function getChannel();

    public function setChannel(?string $channel): void;

    /**
     * @return int|string
     */
    public function getChannelId();

    public function setChannelId(int|string|null $id): void;
}
