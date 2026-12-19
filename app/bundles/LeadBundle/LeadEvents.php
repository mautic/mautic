<?php

declare(strict_types=1);

namespace Mautic\LeadBundle;

/**
 * Events available for LeadBundle.
 */
final class LeadEvents
{
    /**
     * Webhook event type identifier, the entity save itself is dispatched as
     * Mautic\CoreBundle\Event\EntityPostSave.
     */
    public const string LEAD_POST_SAVE = 'mautic.lead_post_save';

    /**
     * Webhook event type identifier, the event itself is dispatched as
     * Mautic\LeadBundle\Event\PointsChangeEvent.
     */
    public const string LEAD_POINTS_CHANGE = 'mautic.lead_points_change';

    /**
     * Webhook event type identifier, the event itself is dispatched as
     * Mautic\LeadBundle\Event\LeadChangeCompanyEvent.
     */
    public const string LEAD_COMPANY_CHANGE = 'mautic.lead_company_change';

    /**
     * Webhook event type identifier, the event itself is dispatched as
     * Mautic\LeadBundle\Event\ListChangeEvent.
     */
    public const string LEAD_LIST_CHANGE = 'mautic.lead_list_change';

    /**
     * Webhook event type identifier, the entity delete itself is dispatched as
     * Mautic\CoreBundle\Event\EntityPostDelete.
     */
    public const string LEAD_POST_DELETE = 'mautic.lead_post_delete';

    /**
     * The mautic.lead_channel_subscription_changed event is dispatched when a lead's DNC status changes.
     *
     * The event listener receives a
     * Mautic\LeadBundle\Event\ChannelSubscriptionChange instance.
     */
    public const string CHANNEL_SUBSCRIPTION_CHANGED = 'mautic.lead_channel_subscription_changed';

    /**
     * The mautic.lead.on_campaign_batch_action event is dispatched when the campaign action triggers.
     *
     * The event listener receives a
     * Mautic\CampaignBundle\Event\PendingEvent
     */
    public const string ON_CAMPAIGN_BATCH_ACTION = 'mautic.lead.on_campaign_batch_action';

    /**
     * The mautic.lead.on_campaign_action_delete_contact event is dispatched when the campaign action to delete a contact is executed.
     *
     * The event listener receives a Mautic\CampaignBundle\Event\PendingEvent
     */
    public const string ON_CAMPAIGN_ACTION_DELETE_CONTACT = 'mautic.lead.on_campaign_action_delete_contact';

    /**
     * The mautic.lead.on_campaign_action_add_donotcontact event is dispatched when the campaign action to add a donotcontact is executed.
     *
     * The event listener receives a Mautic\CampaignBundle\Event\PendingEvent
     */
    public const string ON_CAMPAIGN_ACTION_ADD_DONOTCONTACT = 'mautic.lead.on_campaign_action_add_donotcontact';

    /**
     * The mautic.lead.on_campaign_action_remove_donotcontact event is dispatched when the campaign action to remove a donotcontact is executed.
     *
     * The event listener receives a Mautic\CampaignBundle\Event\PendingEvent
     */
    public const string ON_CAMPAIGN_ACTION_REMOVE_DONOTCONTACT = 'mautic.lead.on_campaign_action_remove_donotcontact';

    /**
     * The mautic.lead.on_campaign_trigger_condition event is fired when the campaign condition triggers.
     *
     * The event listener receives a
     * Mautic\CampaignBundle\Event\ConditionEvent
     */
    public const string ON_CAMPAIGN_TRIGGER_CONDITION = 'mautic.lead.on_campaign_trigger_condition';

    /**
     * Webhook event type identifier, the entity save itself is dispatched as
     * Mautic\CoreBundle\Event\EntityPostSave.
     */
    public const string COMPANY_POST_SAVE = 'mautic.company_post_save';

    /**
     * Webhook event type identifier, the entity delete itself is dispatched as
     * Mautic\CoreBundle\Event\EntityPostDelete.
     */
    public const string COMPANY_POST_DELETE = 'mautic.company_post_delete';

    /**
     * The mautic.adjust_filter_form_type_for_field event is dispatched when the segment filter form is built so events can add new or modify existing fields.
     *
     * The event listener receives a
     * Symfony\Component\Form\FormEvent
     */
    public const string ADJUST_FILTER_FORM_TYPE_FOR_FIELD = 'mautic.adjust_filter_form_type_for_field';

    /**
     * The mautic.lead_on_segments_change event is thrown to change lead's segments.
     *
     * The event listener receives a Mautic\FormBundle\Event\SubmissionEvent instance.
     */
    public const string LEAD_ON_SEGMENTS_CHANGE = 'mautic.lead_on_segments_change';
}
