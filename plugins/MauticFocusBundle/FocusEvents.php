<?php

declare(strict_types=1);

namespace MauticPlugin\MauticFocusBundle;

/**
 * Events available for MauticFocusBundle.
 */
final class FocusEvents
{
    /**
     * The mautic.focus.on_campaign_batch_action event is fired when the campaign action triggers.
     *
     * The event listener receives a
     * Mautic\CampaignBundle\Event\PendingEvent
     */
    public const string ON_CAMPAIGN_BATCH_ACTION = 'mautic.focus.on_campaign_batch_action';
}
