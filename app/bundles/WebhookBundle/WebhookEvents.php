<?php

declare(strict_types=1);

namespace Mautic\WebhookBundle;

/**
 * Events available for MauticWebhookBundle.
 */
final class WebhookEvents
{
    /**
     * The mautic.webhook.on_campaign_batch_action event is dispatched when the campaign action triggers.
     *
     * The event listener receives a
     * Mautic\CampaignBundle\Event\PendingEvent instance.
     */
    public const string ON_CAMPAIGN_BATCH_ACTION = 'mautic.webhook.on_campaign_batch_action';
}
