<?php

declare(strict_types=1);

namespace Mautic\ChannelBundle;

final class ChannelEvents
{
    /**
     * The mautic.channel.on_campaign_batch_action event is dispatched when the campaign action triggers.
     *
     * The event listener receives a Mautic\CampaignBundle\Event\PendingEvent
     */
    public const string ON_CAMPAIGN_BATCH_ACTION = 'mautic.channel.on_campaign_batch_action';
}
