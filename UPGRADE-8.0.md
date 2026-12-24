# Backwards compatibility breaking changes

## Platform requirements

- The minimum required PHP version has been increased from **8.2** to **8.4**.
- The PHP extension `bcmath` is now required. `ip2location/ip2location-php` was updated from version 7 to 9, which uses it to look up IPv6 addresses.

## Removed code

### Social media integrations

`MauticSocialBundle` and the bundled `mautic/plugin-social` package have been removed. This removes the Facebook, Twitter/X, Instagram and Foursquare integrations, Social Monitoring, tweets, the `twitter.tweet` campaign action and the `plugin.loginSocial` form field. CRM integrations in `MauticCrmBundle` are unaffected, as are contact social-profile fields and social links in emails.

Before upgrading:

- Remove Twitter actions from campaigns and review/reconnect the subsequent campaign steps. A retained `twitter.tweet` action is no longer registered and can interrupt execution of the rest of that campaign.
- Remove Social Login fields from forms, then save the forms to regenerate their HTML. Update any externally embedded static form HTML. A retained `plugin.loginSocial` field cannot be rendered after the bundle is removed.
- Remove scheduled `mautic:social:monitoring`, `social:monitor:twitter:hashtags` and `social:monitor:twitter:mentions` commands. Remove custom code that depends on this bundle's classes, services, routes or Twig templates.
- For Composer-managed installations, remove any explicit `mautic/plugin-social` requirement from the project's `composer.json` as part of the upgrade.

After upgrading, clear the application cache and run `bin/console mautic:plugins:reload` to mark the removed plugin as missing. Existing integration settings and social tables are retained; this removal does not delete historical data or automatically rewrite campaigns and forms.

### Other removed code

- Composer packages `illuminate/collections` and `composer/package-versions-deprecated` are no longer required by `mautic/core-lib`. Plugins that use `Illuminate\Support\Collection`, the `collect()` helper or the `PackageVersions\Versions` class must require the package themselves. For the version of an installed package, use `Composer\InstalledVersions` instead.
- `Mautic\CoreBundle\Entity\DateAddedTrait::addDateAddedField()` was removed (#17532). The trait now maps `$dateAdded` with a Doctrine column attribute. Remove calls to the helper from custom `loadMetadata()` methods and ensure the consuming entity has a class-level `#[ORM\Entity]` so the trait's attribute mapping is loaded. Verify that the `date_added` column remains mapped before applying schema changes.
- `Mautic\PluginBundle\Model\IntegrationEntityModel::getRecordList()` was removed (#18066), with no replacement method. Callers that need its old result must build the mapping themselves from the integration's records: each record's `Id` was used as the array key and as the value of an inner `['id' => $record['Id']]` array.
- `MauticPlugin\MauticOutlookBundle\Integration\OutlookIntegration` now extends `Mautic\IntegrationsBundle\Integration\BasicIntegration` instead of `Mautic\PluginBundle\Integration\AbstractIntegration` (#18135). Calls to `getAuthenticationType()`, `getRequiredKeyFields()`, `getFormNotes()` and inherited legacy `AbstractIntegration` methods are no longer available. Use the IntegrationsBundle interfaces and configuration support instead: `MauticPlugin\MauticOutlookBundle\Integration\Support\ConfigSupport` provides the configuration template and `OutlookKeysType` authentication form. Update code that requires Outlook to be an `AbstractIntegration`. The previous class was final, so this migration affects callers rather than existing subclasses.

- Unused method `Mautic\ChannelBundle\Model\MessageModel::getMarketingMessagesEventLogs()` removed. It had no callers and failed when called, as it relied on a non-existing repository method. Use `Mautic\ChannelBundle\Model\MessageModel::getLeadStatsPost()` with an explicit date range to get chart data instead.
- `Mautic\SmsBundle\Entity\Sms` no longer implements `Mautic\CoreBundle\Entity\VariantEntityInterface` nor uses `VariantEntityTrait`. SMS never stored variants (the `sms_messages` table has no variant columns), so the following methods were removed from `Sms` with no replacement: `Sms::addVariantChild()`, `Sms::removeVariantChild()`, `Sms::getVariantChildren()`, `Sms::setVariantParent()`, `Sms::getVariantParent()`, `Sms::removeVariantParent()`, `Sms::setVariantSettings()`, `Sms::getVariantSettings()`, `Sms::getVariantStartDate()`, `Sms::setVariantStartDate()`, `Sms::isVariant()`, `Sms::isParent()`, `Sms::hasVariants()`, `Sms::clearVariants()`, `Sms::getVariants()`, `Sms::getRelatedEntityIds()`, `Sms::clearVariantSettings()`, `Sms::isEnableAbTest()`, `Sms::getVariantsPendingCount()`, `Sms::getVariantEndDate()`.
- `Mautic\CoreBundle\Entity\VariantEntityTrait` now maps `variantParent`, `variantChildren`, `variantSettings` and `variantStartDate` with Doctrine attributes. Entities mapped with `#[ORM\Entity]` that use the trait must stop calling `addVariantMetadata()` from `loadMetadata()`, otherwise the variant fields are mapped twice. Entities mapped only via `loadMetadata()` keep calling `addVariantMetadata()`.
- Event class `Mautic\EmailBundle\Event\EmailOnTogglePublishEvent` and constant `Mautic\PageBundle\PageEvents::PAGE_ON_TOGGLE_PUBLISH` (`mautic.page_on_toggle_publish`) removed. `Mautic\CoreBundle\Model\FormModel::togglePublishStatus()` now dispatches the generic `Mautic\CoreBundle\Event\EntityTogglePublishEvent` for every entity, so the toggle is no longer limited to emails and pages. Subscribe to `EntityTogglePublishEvent::class` and check the type of `$event->getEntity()` instead. `togglePublishStatus()` dispatches this event directly and no longer calls `dispatchEvent('on_toggle_publish', ...)`. A plugin model override handling that action silently stops running; move that logic to an `EntityTogglePublishEvent` subscriber.
- Unused service aliases `mautic.integration.gmail.config` and `mautic.integration.tagmanager.config` were removed. Inject the corresponding bundle’s `Integration\Support\ConfigSupport` class instead; the services and integrations remain available.
- The ClearbitBundle was removed as the service was sunset.
- The unused contact companies modal was removed: `Mautic\LeadBundle\Controller\LeadController::companyAction()` (`/s/contacts/company/{objectId}`), the `@MauticLead/Lead/company.html.twig` template, the `Mautic.toggleCompanyLead` JS function and the `lead:toggleCompanyLead` AJAX action (`Mautic\LeadBundle\Controller\AjaxController::toggleCompanyLeadAction()`). Nothing linked to the modal since the contact page button was removed, and the action failed with a 500 error. Add or remove a contact's companies through the contact edit form or the API (`/api/companies/{companyId}/contact/{contactId}/add` and `/remove`) instead.
- Deprecated class `Mautic\CampaignBundle\Event\CampaignExecutionEvent` removed. It was deprecated since 2.13.0 and only served as the backward-compatible parent of `Mautic\CampaignBundle\Event\DecisionEvent` and `Mautic\CampaignBundle\Event\ConditionEvent`. Campaign decision/condition listeners must type their event argument as `DecisionEvent` / `ConditionEvent` and use the typed API. `getEvent()` now returns the `Mautic\CampaignBundle\Entity\Event` entity instead of an array:

    ```diff
    -public function onCampaignTriggerCondition(CampaignExecutionEvent $event): void
    +public function onCampaignTriggerCondition(ConditionEvent $event): void
     {
    -    $config     = $event->getConfig();
    +    $config     = $event->getEvent()->getProperties();
    -    $eventArray = $event->getEvent();
    +    $campaignId = $event->getEvent()->getCampaign()->getId();
    -    $settings   = $event->getEventSettings();
    +    $accessor   = $event->getEventConfig();
    -    $fields     = $event->getLeadFields();
    +    $lead       = $event->getLead();
    +    $fields     = $lead?->getProfileFields() ?? [];
    +    $fields['owner_id'] = $lead?->getOwner()?->getId() ?? 0;
    -    $system     = $event->getSystemTriggered();
    +    $system     = $event->getLog()->getSystemTriggered();
    -    $log        = $event->getLogEntry();
    +    $log        = $event->getLog();
    -    $details    = $event->getEventDetails();
    +    $details    = $event->getPassthrough(); // DecisionEvent only

    -    $event->setChannel('email', $emailId);
    +    $event->getLog()->setChannel('email');
    +    $event->getLog()->setChannelId($emailId);

    -    $event->setResult(true);
    +    $event->pass(); // ConditionEvent; DecisionEvent uses setAsApplicable()
    -    $event->setFailed('reason');
    +    $event->fail();
     }
    ```

  `getChannel()` / `getChannelId()` map to `getLog()->getChannel()` / `getLog()->getChannelId()`. `setLogEntry()` and `wasLogUpdatedByListener()` were removed with no replacement; modify the log returned by `getLog()` directly.
- Deprecated method `Mautic\CampaignBundle\EventCollector\Accessor\Event\AbstractEventAccessor::getConfig()` removed. It was deprecated since 2.13.0. Use the typed getters on the accessor instead, and `getExtraProperties()` for custom config keys:

    ```diff
    -$label  = $accessor->getConfig()['label'];
    +$label  = $accessor->getLabel();
    -$custom = $accessor->getConfig()['myCustomKey'];
    +$custom = $accessor->getExtraProperties()['myCustomKey'];
    ```

  `Mautic\CampaignBundle\Event\ScheduledEvent::getEventSettings()`, which only exposed the same raw config array, was removed as well. Use `ScheduledEvent::getEventConfig()` instead, which returns an `AbstractEventAccessor` object, not an array.
- Constant `ON_AFTER_EVENTS_DELETE` removed from `Mautic\CampaignBundle\CampaignEvents`. The after-events-delete event is now dispatched by its own event class `Mautic\CampaignBundle\Event\AfterEventsDeleteEvent`, dispatched by the event object alone (Symfony 4.3+), so its name is the event class. Subscribe to `AfterEventsDeleteEvent::class` instead of the constant. The pre-existing `Mautic\CampaignBundle\Event\DeleteEvent` (dispatched when event logs are deleted) is unchanged.
- Constants `EMAIL_PARSE` and `EMAIL_PRE_FETCH` removed from `Mautic\EmailBundle\EmailEvents`. These two events used to share one `Mautic\EmailBundle\Event\ParseEmailEvent` object dispatched under both names; the pre-fetch phase (setting search criteria) is now a dedicated `Mautic\EmailBundle\Event\PreFetchEmailEvent` and the parse phase keeps `ParseEmailEvent` (messages only). Both are dispatched by the event object alone (Symfony 4.3+), so their names are the event classes. The criteria methods (`setCriteriaRequest`, `getCriteriaRequests`, `getMarkAsSeenInstructions`) moved from `ParseEmailEvent` to `PreFetchEmailEvent`. Subscribe to the event class instead of the constant.

    | Removed `EmailEvents` constant | New event class |
    |---|---|
    | `EMAIL_PRE_FETCH` | `PreFetchEmailEvent` |
    | `EMAIL_PARSE` | `ParseEmailEvent` |
- Constants `CAMPAIGN_ON_LEADCHANGE` and `LEAD_CAMPAIGN_BATCH_CHANGE` removed from `Mautic\CampaignBundle\CampaignEvents`. These events are now dispatched by their own event class (under `Mautic\CampaignBundle\Event`). They used to share one `CampaignLeadChangeEvent` object; `CampaignLeadChangeEvent` is now `abstract` and each event gets a dedicated subclass, so listener type hints keep working. Subscribe to the event class instead of the constant, e.g. `CampaignSingleLeadChangeEvent::class => 'onChange'`.

    | Removed `CampaignEvents` constant | New event class |
    |---|---|
    | `CAMPAIGN_ON_LEADCHANGE` | `CampaignSingleLeadChangeEvent` |
    | `LEAD_CAMPAIGN_BATCH_CHANGE` | `CampaignBatchLeadChangeEvent` |
- Constants `CAMPAIGN_PRE_SAVE`, `CAMPAIGN_POST_SAVE`, `CAMPAIGN_PRE_DELETE` and `CAMPAIGN_POST_DELETE` removed from `Mautic\CampaignBundle\CampaignEvents`. Campaign save and delete now run through the default `FormModel::dispatchEvent()`, which emits the generic `Mautic\CoreBundle\Event` events. Subscribe to the generic event and guard the entity type, e.g. `EntityPostSave::class => 'onCampaignPostSave'` with an early `if (!$event->getEntity() instanceof Campaign) { return; }`.

    | Removed `CampaignEvents` constant | New event class |
    |---|---|
    | `CAMPAIGN_PRE_SAVE` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof Campaign`) |
    | `CAMPAIGN_POST_SAVE` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof Campaign`) |
    | `CAMPAIGN_PRE_DELETE` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof Campaign`) |
    | `CAMPAIGN_POST_DELETE` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof Campaign`) |
- Constant `CONFIG_ON_GENERATE` removed from `Mautic\ConfigBundle\ConfigEvents`. The config-generate event is now dispatched by the event object alone (Symfony 4.3+), so its name is the event class. Subscribe to `Mautic\ConfigBundle\Event\ConfigBuilderEvent::class` instead of the constant, e.g. `ConfigBuilderEvent::class => 'onConfigGenerate'`. The `CONFIG_PRE_SAVE` and `CONFIG_POST_SAVE` constants were also removed - see the `ConfigEvents` entry below.
- Class `Mautic\IntegrationsBundle\IntegrationEvents` removed entirely, along with its constants `INTEGRATION_BEFORE_CONTACT_FIELD_CHANGES`, `INTEGRATION_BEFORE_COMPANY_FIELD_CHANGES`, `INTEGRATION_BEFORE_FULL_CONTACT_REPORT_BUILD`, `INTEGRATION_BEFORE_FULL_COMPANY_REPORT_BUILD`, `INTEGRATION_BATCH_SYNC_COMPLETED_INTEGRATION_TO_MAUTIC` and `INTEGRATION_BATCH_SYNC_COMPLETED_MAUTIC_TO_INTEGRATION`. These events are now dispatched by their own event class (all under `Mautic\IntegrationsBundle\Event`). `InternalContactEvent`, `InternalCompanyEvent` and `CompletedSyncIterationEvent` each used to be dispatched under two different constants; they are now `abstract` and each event gets a dedicated subclass, so listener type hints keep working. Subscribe to the event class instead of the constant, e.g. `InternalContactFieldChangesEvent::class => 'onContactFieldChanges'`.

    | Removed `IntegrationEvents` constant | New event class |
    |---|---|
    | `INTEGRATION_BEFORE_CONTACT_FIELD_CHANGES` | `InternalContactFieldChangesEvent` |
    | `INTEGRATION_BEFORE_COMPANY_FIELD_CHANGES` | `InternalCompanyFieldChangesEvent` |
    | `INTEGRATION_BEFORE_FULL_CONTACT_REPORT_BUILD` | `InternalContactFullReportBuildEvent` |
    | `INTEGRATION_BEFORE_FULL_COMPANY_REPORT_BUILD` | `InternalCompanyFullReportBuildEvent` |
    | `INTEGRATION_BATCH_SYNC_COMPLETED_INTEGRATION_TO_MAUTIC` | `IntegrationToMauticSyncCompletedEvent` |
    | `INTEGRATION_BATCH_SYNC_COMPLETED_MAUTIC_TO_INTEGRATION` | `MauticToIntegrationSyncCompletedEvent` |
- Constants `WEBHOOK_PRE_SAVE`, `WEBHOOK_POST_SAVE`, `WEBHOOK_PRE_DELETE`, `WEBHOOK_POST_DELETE` and `WEBHOOK_KILL` removed from `Mautic\WebhookBundle\WebhookEvents`. They used to share one `WebhookEvent` object; `WebhookEvent` is now `abstract`. The kill event is dispatched by its own subclass `Mautic\WebhookBundle\Event\WebhookKillEvent`, so subscribe to that class instead of the constant. The save and delete events now use the generic `Mautic\CoreBundle\Event` lifecycle events, so subscribe e.g. `EntityPostSave::class => 'onWebhookSave'` and guard the entity type at the start of `onWebhookSave()`:

    ```php
    $webhook = $event->getEntity();
    if (!$webhook instanceof Webhook) {
        return;
    }
    ```

    | Removed `WebhookEvents` constant | New event class |
    |---|---|
    | `WEBHOOK_PRE_SAVE` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof Webhook`) |
    | `WEBHOOK_POST_SAVE` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof Webhook`) |
    | `WEBHOOK_PRE_DELETE` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof Webhook`) |
    | `WEBHOOK_POST_DELETE` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof Webhook`) |
    | `WEBHOOK_KILL` | `WebhookKillEvent` |
- Class `Mautic\UserBundle\UserEvents` removed entirely. Its events are now dispatched by their own event class (Symfony 4.3+) instead of the string constant, so subscribe to the event class instead of the constant. `AuthenticationEvent` used to be dispatched under both `USER_PRE_AUTHENTICATION` and `USER_FORM_AUTHENTICATION`; it is now `abstract` and each case has a dedicated subclass (both under `Mautic\UserBundle\Event`), so listener type hints keep working. The `USER_FORM_POST_LOCAL_PASSWORD_AUTHENTICATION` constant was unused (never dispatched) and has been removed with no replacement.

    | Removed `UserEvents` constant | New event class |
    |---|---|
    | `USER_LOGIN` | `LoginEvent` |
    | `USER_PRE_AUTHENTICATION` | `PreAuthenticationEvent` |
    | `USER_FORM_AUTHENTICATION` | `FormAuthenticationEvent` |
    | `USER_LOGOUT` | `LogoutEvent` |
    | `USER_AUTHENTICATION_CONTENT` | `AuthenticationContentEvent` |
    | `USER_PASSWORD_STRENGTH_VALIDATION` | `PasswordStrengthValidateEvent` |
- Class `Mautic\UserBundle\Event\AuthenticationEvent` is now `abstract` and can no longer be instantiated directly. Dispatch `PreAuthenticationEvent` or `FormAuthenticationEvent` instead.
- Constants `SMS_PRE_SAVE`, `SMS_POST_SAVE`, `SMS_PRE_DELETE`, `SMS_POST_DELETE` and `ON_REPLY` removed from `Mautic\SmsBundle\SmsEvents`. Sms save and delete now run through the default `FormModel::dispatchEvent()`, which emits the generic `Mautic\CoreBundle\Event` events; subscribe to the generic event and guard the entity type, e.g. `EntityPostSave::class => 'onPostSave'` with an early `if (!$event->getEntity() instanceof Sms) { return; }`. `ON_REPLY` is now dispatched by its own event class under `Mautic\SmsBundle\Event`.

    | Removed `SmsEvents` constant | New event class |
    |---|---|
    | `SMS_PRE_SAVE` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof Sms`) |
    | `SMS_POST_SAVE` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof Sms`) |
    | `SMS_PRE_DELETE` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof Sms`) |
    | `SMS_POST_DELETE` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof Sms`) |
    | `ON_REPLY` | `ReplyEvent` |
- Unused constants `ON_CAMPAIGN_TRIGGER_ACTION`, `ON_SMS_TOKENS_BUILD`, `DNC_FILTER_CONTACTS_ON_SEND`, `QUEUE_FILTER_CONTACTS_ON_SEND` and `FILTER_CONTACTS_ON_SEND` removed from `Mautic\SmsBundle\SmsEvents`; they had no dispatcher or listener.
- For the removed `Mautic\LeadBundle\LeadEvents` constants below, subscribe to the event class in the table and type-hint that class in the listener. Unqualified class names belong to `Mautic\LeadBundle\Event`. For generic lifecycle events, check the type of `$event->getEntity()` before handling the event. Pre and post events are separate objects. `CompanyEvent`, `ImportEvent`, `LeadListEvent`, `LeadMergeEvent`, `CompanyMergeEvent`, `TagMergeEvent`, `SaveBatchLeadsEvent` and `ContactExportSchedulerEvent` are now `abstract`. Instantiate one of the subclasses instead. `LeadEvent` and `ListChangeEvent` are no longer `final`. `ImportEvent` only covers `IMPORT_BATCH_PROCESSED`.

    | Removed `LeadEvents` constant | New event class |
    |---|---|
    | `LEAD_PRE_SAVE` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof Lead`) |
    | `LEAD_PRE_DELETE` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof Lead`) |
    | `LEAD_PRE_MERGE` | `LeadPreMergeEvent` |
    | `LEAD_POST_MERGE` | `LeadPostMergeEvent` |
    | `LEAD_IDENTIFIED` | `LeadIdentifiedEvent` |
    | `LEAD_LIST_BATCH_CHANGE` | `ListBatchChangeEvent` |
    | `LEAD_PRE_BATCH_SAVE` | `LeadPreBatchSaveEvent` |
    | `LEAD_POST_BATCH_SAVE` | `LeadPostBatchSaveEvent` |
    | `CURRENT_LEAD_CHANGED` | `LeadChangeEvent` |
    | `LIST_PRE_SAVE` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof LeadList`) |
    | `LIST_POST_SAVE` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof LeadList`) |
    | `LIST_PRE_UNPUBLISH` | `ListPreUnpublishEvent` |
    | `LIST_PRE_DELETE` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof LeadList`) |
    | `ON_LIST_DELETE` | `ListDeleteEvent` |
    | `LIST_POST_DELETE` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof LeadList`) |
    | `FIELD_PRE_SAVE` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof LeadField`) |
    | `FIELD_POST_SAVE` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof LeadField`) |
    | `FIELD_PRE_DELETE` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof LeadField`) |
    | `FIELD_POST_DELETE` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof LeadField`) |
    | `NOTE_PRE_SAVE` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof LeadNote`) |
    | `NOTE_POST_SAVE` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof LeadNote`) |
    | `NOTE_PRE_DELETE` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof LeadNote`) |
    | `NOTE_POST_DELETE` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof LeadNote`) |
    | `IMPORT_PRE_SAVE` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof Import`) |
    | `IMPORT_POST_SAVE` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof Import`) |
    | `IMPORT_PRE_DELETE` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof Import`) |
    | `IMPORT_POST_DELETE` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof Import`) |
    | `IMPORT_BATCH_PROCESSED` | `ImportBatchProcessedEvent` |
    | `DEVICE_PRE_SAVE` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof LeadDevice`) |
    | `DEVICE_POST_SAVE` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof LeadDevice`) |
    | `DEVICE_PRE_DELETE` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof LeadDevice`) |
    | `DEVICE_POST_DELETE` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof LeadDevice`) |
    | `TAG_PRE_SAVE` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof Tag`) |
    | `TAG_POST_SAVE` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof Tag`) |
    | `TAG_PRE_DELETE` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof Tag`) |
    | `TAG_POST_DELETE` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof Tag`) |
    | `TAG_PRE_MERGE` | `TagPreMergeEvent` |
    | `TAG_POST_MERGE` | `TagPostMergeEvent` |
    | `COMPANY_PRE_SAVE` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof Company`) |
    | `COMPANY_PRE_DELETE` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof Company`) |
    | `COMPANY_SOFT_DELETE` | `CompanySoftDeleteEvent` |
    | `COMPANY_PRE_MERGE` | `CompanyPreMergeEvent` |
    | `COMPANY_POST_MERGE` | `CompanyPostMergeEvent` |
    | `LIST_FILTERS_CHOICES_ON_GENERATE` | `LeadListFiltersChoicesEvent` |
    | `SEGMENT_DICTIONARY_ON_GENERATE` | `SegmentDictionaryGenerationEvent` |
    | `LIST_FILTERS_ON_FILTERING` | `LeadListFilteringEvent` |
    | `LIST_PRE_PROCESS_LIST` | `ListPreProcessListEvent` |
    | `ON_CLICKTHROUGH_IDENTIFICATION` | `ContactIdentificationEvent` |
    | `POST_CONTACT_EXPORT` | `ContactExportEvent` |
    | `POST_CONTACT_EXPORT_SCHEDULED` | `ContactExportScheduledEvent` |
    | `CONTACT_EXPORT_PREPARE_FILE` | `ContactExportPrepareFileEvent` |
    | `CONTACT_EXPORT_SEND_EMAIL` | `ContactExportSendEmailEvent` |
    | `POST_CONTACT_EXPORT_SEND_EMAIL` | `ContactExportEmailSentEvent` |

- Events behind `LeadEvents::LEAD_POST_SAVE`, `LEAD_POST_DELETE`, `LEAD_POINTS_CHANGE`, `LEAD_COMPANY_CHANGE`, `LEAD_LIST_CHANGE`, `COMPANY_POST_SAVE` and `COMPANY_POST_DELETE` are now dispatched as `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof Lead`), `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof Lead`), `PointsChangeEvent`, `LeadChangeCompanyEvent`, `ListChangeEvent`, `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof Company`), `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof Company`). The constants stay, as they are still used as webhook event type identifiers, but listeners must key on the event class.
- `Mautic\LeadBundle\Field\Dispatcher\FieldSaveDispatcher::dispatchEvent()` is now private. Use `dispatchPreSaveEvent()` or `dispatchPostSaveEvent()` instead.
- Constants `USER_PRE_SAVE`, `USER_POST_SAVE`, `USER_PRE_DELETE`, `USER_POST_DELETE`, `ROLE_PRE_SAVE`, `ROLE_POST_SAVE`, `ROLE_PRE_DELETE` and `ROLE_POST_DELETE` removed from `Mautic\UserBundle\UserEvents`. User and role save and delete now run through their model's default `dispatchEvent()`, which emits the generic `Mautic\CoreBundle\Event` events `EntityPreSave`, `EntityPostSave`, `EntityPreDelete` and `EntityPostDelete`. Subscribe to the generic event and guard the entity type, e.g. `EntityPostSave::class => 'onPostSave'` with an early `if (!$event->getEntity() instanceof User) { return; }`. `Mautic\UserBundle\Security\Provider\UserProvider` dispatches the same `EntityPreSave` / `EntityPostSave` events when it auto-provisions a user during SSO login. All eight dedicated User/Role lifecycle event classes (including `PreSaveUserEvent` and `PostSaveUserEvent`) and the `UserEvent` and `RoleEvent` bases were removed.
- Method `setEntityManager()` and the `protected $em` property removed from `Mautic\CoreBundle\Event\CommonEvent`. The entity manager was set on the event by every model but never read. `Mautic\LeadBundle\Event\LeadListFilteringEvent` was the only reader; it now holds its own `$em` property (unchanged constructor and `getEntityManager()`). Remove any `$event->setEntityManager(...)` calls.
- Legacy `services` config group removed from bundle `Config/config.php` handling. `Mautic\CoreBundle\DependencyInjection\Builder\Metadata\ConfigMetadata` no longer reads a `services` array from `Config/config.php`. Register services as Symfony services in each bundle's `Config/services.php` instead.
- Deprecated method `addLead()` removed from `Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder`. The 28 entities that used it now map their `lead` association with native `#[ORM\ManyToOne]` / `#[ORM\JoinColumn]` attributes (column `lead_id`, unchanged). Any custom entity calling `$builder->addLead(...)` in `loadMetadata()` must declare the mapping with Doctrine attributes instead.
- Column mappings moved from `loadMetadata()` to native Doctrine attributes across 106 entities, so 84 entities (including `Mautic\CoreBundle\Entity\FormEntity`, `Mautic\LeadBundle\Entity\Lead` and `Mautic\LeadBundle\Entity\Company`) no longer declare a public `loadMetadata()`. Where no parent class declares it either, a direct call throws an `Error`. Code that called `loadMetadata()` to read an entity's column mappings now sees only the fields still declared that way and will miss the attribute-mapped columns. Read mappings through `Doctrine\ORM\EntityManagerInterface::getClassMetadata()` instead. The resolved mappings are otherwise unchanged; column order may differ, which only affects freshly created tables.
- Method `addProjectsField()` removed from `Mautic\ProjectBundle\Entity\ProjectTrait`. The 14 entities using the trait now map their `projects` many-to-many association with a native `#[ORM\ManyToMany]` on the trait plus a per-entity `#[ORM\AssociationOverrides]` for the join table and columns (all `*_projects_xref` tables and join columns unchanged). Any custom entity using `ProjectTrait` and calling `self::addProjectsField(...)` in `loadMetadata()` must declare the mapping with Doctrine attributes instead.
- Method `addFiltersMetadata()` removed from `Mautic\CoreBundle\Entity\FiltersEntityTrait`. The `$filters` property now declares its mapping with a native `#[ORM\Column(type: 'array', nullable: true)]` attribute on the trait (column `filters`, unchanged). Any custom entity using `FiltersEntityTrait` and calling `self::addFiltersMetadata(...)` in `loadMetadata()` must remove that call and rely on the attribute mapping instead.
- Method `addTranslationMetadata()` removed from `Mautic\CoreBundle\Entity\TranslationEntityTrait`. The trait now maps its `translationChildren` / `translationParent` associations and the `language` column (column `lang`, unchanged) with native Doctrine attributes. These trait attributes are only read for entities that declare a class-level `#[ORM\Entity]`. Any custom entity using `TranslationEntityTrait` and calling `self::addTranslationMetadata(...)` in `loadMetadata()` must remove that call - and, if the entity is still mapped only via `loadMetadata()` without a class-level `#[ORM\Entity]`, add that attribute so the trait mappings are read. Otherwise the `translationChildren` / `translationParent` associations and the `lang` column are silently dropped, and a schema diff then proposes dropping the `lang` and `translation_parent_id` columns. If a plugin passed a custom language column name to the removed helper, use a class-level `#[ORM\AttributeOverrides]` instead of redeclaring `$language`, keeping the string type and length 191 - this preserves the trait property's serialization groups. If the entity already redeclares `$language`, remove that declaration when possible; otherwise explicitly preserve its ORM column mapping and the required serialization groups.

    ```php
    use Doctrine\ORM\Mapping as ORM;

    #[ORM\AttributeOverrides([
        new ORM\AttributeOverride(
            name: 'language',
            column: new ORM\Column(
                name: 'custom_language',
                type: 'string',
                length: 191,
            ),
        ),
    ])]
    ```

    `language` is the PHP property name; replace `custom_language` with the plugin's existing database column name.
- Method `loadFixedFieldMetadata()` removed from `Mautic\LeadBundle\Entity\CustomFieldEntityTrait`. `Lead` and `Company` now map their fixed core field columns with native `#[ORM\Column]` attributes (columns unchanged) and no longer declare `loadMetadata()`. Any custom entity using `CustomFieldEntityTrait` and calling `self::loadFixedFieldMetadata(...)` in `loadMetadata()` must declare those columns with Doctrine attributes instead.
- Deprecated entity `Mautic\CoreBundle\Entity\Cache` removed with no replacement. It mapped the `cache_items` table but was never read or written anywhere in the codebase.
- Deprecated methods `getResult()` and `setResult()` removed from `Mautic\CampaignBundle\Event\ConditionEvent` and `Mautic\CampaignBundle\Event\DecisionEvent`. Campaign condition/decision listeners must type their event argument as `ConditionEvent` / `DecisionEvent` and use the real API: conditions call `pass()` / `fail()` (read back with `wasConditionSatisfied()`), decisions call `setAsApplicable()` (read back with `wasDecisionApplicable()`). The broken `setChannel()` overrides on both events were also removed. The executioners already read the applicability via `wasConditionSatisfied()` / `wasDecisionApplicable()`, so behaviour is unchanged.
- Deprecated class `Mautic\CampaignBundle\Executioner\Dispatcher\LegacyEventDispatcher` removed. It dispatched the per-contact, deprecated `CampaignExecutionEvent` for campaign actions registered with the legacy `'eventName'`/`'callback'` config keys. `Mautic\CampaignBundle\Executioner\Dispatcher\ActionDispatcher` no longer takes it as a constructor argument and only dispatches the batch `Mautic\CampaignBundle\Event\PendingEvent` for actions declaring `'batchEventName'`. Campaign actions must register `'batchEventName'` and listen on a `PendingEvent` — the `'eventName'`/`'callback'` action path no longer runs.
- Deprecated trait `Mautic\CampaignBundle\Event\EventArrayTrait` removed with no replacement. Read the data from the `Mautic\CampaignBundle\Entity\Event` entity getters instead.
- Deprecated class `Mautic\CoreBundle\Event\SearchHelpEvent` removed. List toolbars no longer display search help, so nothing dispatched it. Supply quick filters through the `quickFilters` toolbar option instead.
- Deprecated constant `Mautic\DynamicContentBundle\DynamicContentEvents::ON_CAMPAIGN_TRIGGER_ACTION` (`mautic.dwc.on_campaign_trigger_action`) removed, replaced by `ON_CAMPAIGN_BATCH_ACTION` (`mautic.dwc.on_campaign_batch_action`). The `dwc.push_content` action now runs on `Mautic\CampaignBundle\Event\PendingEvent`. Switch any registration or listener to `'batchEventName' => DynamicContentEvents::ON_CAMPAIGN_BATCH_ACTION` and iterate `getPending()`, calling `pass()`/`fail()` per log.
- Deprecated constant `Mautic\PageBundle\PageEvents::ON_CAMPAIGN_TRIGGER_ACTION` (`mautic.page.on_campaign_trigger_action`) removed, replaced by `ON_CAMPAIGN_BATCH_ACTION` (`mautic.page.on_campaign_batch_action`). The `tracking.pixel.send` action now runs on `PendingEvent`. Switch to `'batchEventName' => PageEvents::ON_CAMPAIGN_BATCH_ACTION` and a `PendingEvent` listener.
- Deprecated constant `Mautic\PluginBundle\PluginEvents::ON_CAMPAIGN_TRIGGER_ACTION` (`mautic.plugin.on_campaign_trigger_action`) removed, replaced by `ON_CAMPAIGN_BATCH_ACTION` (`mautic.plugin.on_campaign_batch_action`). The `plugin.leadpush` action now runs on `PendingEvent`. Switch to `'batchEventName' => PluginEvents::ON_CAMPAIGN_BATCH_ACTION` and a `PendingEvent` listener.
- Deprecated constant `MauticPlugin\MauticFocusBundle\FocusEvents::ON_CAMPAIGN_TRIGGER_ACTION` (`mautic.focus.on_campaign_trigger_action`) removed, replaced by `ON_CAMPAIGN_BATCH_ACTION` (`mautic.focus.on_campaign_batch_action`). The `focus.show` action now runs on `PendingEvent`. Switch to `'batchEventName' => FocusEvents::ON_CAMPAIGN_BATCH_ACTION` and a `PendingEvent` listener.
- Deprecated form type removed from `Mautic\FormBundle\Entity\Form`. Form types were no longer used, so the `$formType` property, the `getFormType()` method, the `form_type` ORM mapping and the `formType` API field are gone. The `form_type` database column is dropped by a migration. The `formType`/`form_type` key is no longer read from or written to the API, and is dropped from form export payloads.
- Deprecated Mautic v1 theme fallback removed from `Mautic\PageBundle\Controller\PublicController::indexAction()`. Public pages are now rendered solely from `Page::getCustomHtml()`; the legacy path that rendered `Page::getContent()` through a `@themes/<template>/html/page.html.twig` theme template (used when `customHtml` was empty) is gone. The unused `ThemeHelper` argument was dropped from `indexAction()`.
- Deprecated method `Mautic\LeadBundle\Model\LeadModel::isContactable()` removed. Use `Mautic\LeadBundle\Model\DoNotContact::isContactable()` instead.
- Builder helper `Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder::addContact()` removed. Map the `contact` association with Doctrine attributes instead: `#[ORM\ManyToOne(targetEntity: Lead::class)]` plus `#[ORM\JoinColumn(name: 'contact_id', nullable: false, onDelete: 'CASCADE')]`.
- Deprecated constant `MauticPlugin\MauticFocusBundle\FocusEvents::TOKEN_REPLACEMENT` (`mautic.focus_token_replacement`) removed. The focus token replacement is now dispatched as `MauticPlugin\MauticFocusBundle\Event\FocusTokenReplacementEvent` (extends `Mautic\CoreBundle\Event\AbstractTokenReplacementEvent`). Subscribe to the event class instead of the constant, e.g. `FocusTokenReplacementEvent::class => 'onTokenReplacement'`.
- Deprecated class `Mautic\CoreBundle\Controller\FormController` removed (deprecated since 2.3). It was a thin layer over `AbstractStandardFormController` that added the `setStandardParameters()` glue and default getters. Controllers that used no standard-form machinery now extend `Mautic\CoreBundle\Controller\AbstractFormController`; controllers using the standard CRUD/lock helpers now extend `Mautic\CoreBundle\Controller\AbstractStandardFormController` directly and declare their own `getModelName()` and related getters (previously supplied via `setStandardParameters()`). The generic `mautic_core_form_action` route (entity unlock) is now hosted by the new concrete `Mautic\CoreBundle\Controller\LockController`. Any custom controller extending `FormController` must switch to one of these two parents.
- Removed `Mautic\EmailBundle\EmailEvents` constants for events that now dispatch by class name (Symfony 4.3+): dispatch the event object alone and key any subscriber or listener on the event class instead of the string constant. The removed constants and their event class (all in `Mautic\EmailBundle\Event` unless noted):

  | Removed `EmailEvents` constant | Event class |
  | --- | --- |
  | `TOKEN_REPLACEMENT` | `Mautic\CoreBundle\Event\TokenReplacementEvent` |
  | `ON_EMAIL_ADDRESS_TOKEN_REPLACEMENT` | `OnEmailAddressTokenReplacementEvent` |
  | `EMAIL_PRE_SEND` | `EmailPreSendEvent` |
  | `EMAIL_ON_DISPLAY` | `EmailDisplayEvent` |
  | `EMAIL_ON_BUILD` | `EmailOnBuildEvent` |
  | `EMAIL_ON_TOGGLE_PUBLISH` | `Mautic\CoreBundle\Event\EntityTogglePublishEvent` (dispatched for every entity, see above) |
  | `EMAIL_PRE_SAVE` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof Email`) |
  | `EMAIL_POST_SAVE` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof Email`) |
  | `EMAIL_PRE_DELETE` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof Email`) |
  | `EMAIL_POST_DELETE` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof Email`) |
  | `ON_EMAIL_STAT_PRE_SAVE` | `EmailStatEvent` |
  | `ON_EMAIL_STAT_POST_SAVE` | `EmailStatPostSaveEvent` |
  | `ON_EMAIL_EDIT_SUBMIT` | `EmailEditSubmitEvent` |
  | `MONITORED_EMAIL_CONFIG` | `MonitoredEmailEvent` |
  | `EMAIL_ON_REPLY` | `EmailReplyEvent` |
  | `ON_EMAIL_VALIDATION` | `EmailValidationEvent` |
  | `ON_TRANSPORT_WEBHOOK` | `TransportWebhookEvent` |

  `EMAIL_ON_SEND` and `EMAIL_ON_OPEN` are kept, since they double as webhook type identifiers. Constants whose event object is shared under several names or crosses bundle boundaries stay as strings and are unchanged: `EMAIL_PARSE` / `EMAIL_PRE_FETCH` (one reused `ParseEmailEvent`), and the `ON_CAMPAIGN_*`, `ON_SENT_EMAIL_TO_USER` and `ON_DETERMINE_*` registration constants.
- Redundant string service aliases removed; reference the service by its class name instead. Affected ids: `mautic.user.provider` (`Mautic\UserBundle\Security\Provider\UserProvider`), `mautic.security.authentication_handler` (`Mautic\UserBundle\Security\Authentication\AuthenticationHandler`), `mautic.security.saml.username_mapper` (`Mautic\UserBundle\Security\SAML\User\UserMapper`), `mautic.security.saml.entity_descriptor_provider` (`LightSaml\Builder\EntityDescriptor\SimpleEntityDescriptorBuilder`), `mautic.monolog.handler` (`Mautic\CoreBundle\Monolog\Handler\FileLogHandler`), `mautic.helper.paths` (`Mautic\CoreBundle\Helper\PathsHelper`), `mautic.helper.assetgeneration` (`Mautic\CoreBundle\Helper\AssetGenerationHelper`), `mautic.helper.token_builder` (`Mautic\CoreBundle\Helper\BuilderTokenHelper`), `mautic.helper.update_checks` (`Mautic\CoreBundle\Helper\PreUpdateCheckHelper`), `mautic.update.step_provider` (`Mautic\CoreBundle\Update\StepProvider`), `mautic.core.service.local_file_adapter` (`Mautic\CoreBundle\Service\LocalFileAdapterService`), `mautic.asset.upload.error.handler` (`Mautic\AssetBundle\ErrorHandler\DropzoneErrorHandler`), `mautic.cache.adapter.filesystem` / `mautic.cache.adapter.redis` / `mautic.cache.adapter.redis_tag_aware` (the matching `Mautic\CacheBundle\Cache\Adapter\*` classes), `mautic.sms.callback_handler_container` (`Mautic\SmsBundle\Callback\HandlerContainer`), the `mautic.integrations.helper*` ids (the matching `Mautic\IntegrationsBundle\Helper\*` classes), `mautic.integrations.sync.notification.handler_container` (`Mautic\IntegrationsBundle\Sync\Notification\Handler\HandlerContainer`), and the unused `mautic.lead.model.lead_segment_*` / `mautic.lead.model.relative_date` / `mautic.lead.model.random_parameter_name` ids (the matching `Mautic\LeadBundle\Segment\*` classes). Custom cache adapters configured via the `cache_adapter` / `cache_adapter_tag_aware` parameters must now use the adapter's class name as the service id.
- Deprecated method `Mautic\CampaignBundle\EventCollector\Builder\ConnectionBuilder::addDeprecatedAnchorRestrictions()` removed. With it, the campaign event keys `associatedActions`, `associatedDecisions` and `anchorRestrictions` are no longer read. Use the `connectionRestrictions` key instead:

```diff
 $event = [
-    'associatedDecisions' => ['decision1'],
-    'anchorRestrictions'  => ['decision2.top'],
+    'connectionRestrictions' => [
+        'source' => ['decision' => ['decision1']],
+        'anchor' => ['decision2.top'],
+    ],
 ];
```

  On a decision, `associatedActions` maps to `connectionRestrictions['target']['action']`; on an action, `associatedDecisions` maps to `connectionRestrictions['source']['decision']`.
- Deprecated class `Mautic\CoreBundle\Helper\EmojiMap\HtmlToUnicodeEmojiMap` removed with no replacement.
- Deprecated class `Mautic\CoreBundle\Helper\EmojiMap\ShortToUnicodeEmojiMap` removed with no replacement.
- Deprecated class `Mautic\CoreBundle\Helper\EmojiMap\UnicodeToHtmlEmojiMap` removed with no replacement.
- Deprecated class `Mautic\CoreBundle\Helper\EmojiMap\UnicodeToShortEmojiMap` removed with no replacement.
- Class `Mautic\CoreBundle\Helper\EmojiHelper` removed with no replacement. All emoji conversion calls were dropped; emoji are stored and rendered as UTF-8 (`utf8mb4`) directly.
- Emoji sprite stylesheet `app/bundles/CoreBundle/Assets/css/libraries/emoji/` (`_emoji.scss` + `emoji.png`) removed together with its `@import` in `_libraries.scss`. It styled the `span.emoji-sizer`/`.emoji-outer`/`.emoji-inner` markup that `EmojiHelper::toHtml()` used to emit, which is no longer produced. Custom themes relying on those classes must ship their own CSS.
- Bootstrap Glyphicons font files `app/bundles/CoreBundle/Assets/css/libraries/bootstrap/glyphicons-halflings-regular.*` and the `$icon-font-path`, `$icon-font-name` and `$icon-font-svg-id` SCSS variables removed with no replacement. Nothing in core used them. Custom themes referencing them must remove those references. Themes that render Glyphicons icons must ship their own icon font.
- Deprecated constant `Mautic\CampaignBundle\CampaignEvents::ON_EVENT_EXECUTION` (`mautic.campaign_on_event_execution`) removed. Listen to the `Mautic\CampaignBundle\Event\ExecutedEvent` and `FailedEvent` event classes instead.
- Deprecated constant `Mautic\CampaignBundle\CampaignEvents::ON_EVENT_DECISION_TRIGGER` (`mautic.campaign_on_event_decision_trigger`) removed. Listen to `CampaignEvents::ON_EVENT_DECISION_EVALUATION` instead.
- Deprecated class `Mautic\CampaignBundle\Event\CampaignDecisionEvent` removed. It was only dispatched with the removed `ON_EVENT_DECISION_TRIGGER` event. Use `Mautic\CampaignBundle\Event\DecisionEvent` instead.
- Methods `Mautic\CampaignBundle\Executioner\Dispatcher\LegacyEventDispatcher::dispatchExecutionEvents()` and `::dispatchDecisionEvent()` removed, as they only dispatched the removed events.
- Methods `getLegacyEventsArray()` and `getLegacyEventsConfigArray()` removed from `Mautic\CampaignBundle\Event\EventArrayTrait`. They were only used to build the removed `CampaignDecisionEvent`.
- `Mautic\CampaignBundle\Executioner\Dispatcher\DecisionDispatcher` no longer takes `LegacyEventDispatcher` as its second constructor argument.
- Deprecated class `Mautic\CoreBundle\Helper\CacheStorageHelper` removed together with the `mautic.helper.cache_storage` service. Use the CacheBundle instead: inject `Mautic\CacheBundle\Cache\CacheProviderInterface` and call `getSimpleCache()` for the PSR-16 API the helper mimicked.

```diff
-use Mautic\CoreBundle\Helper\CacheStorageHelper;
+use Mautic\CacheBundle\Cache\CacheProviderInterface;

-public function __construct(private CacheStorageHelper $cache)
+public function __construct(private CacheProviderInterface $cache)
 {
 }

 public function getPendingCount(int $id): ?int
 {
-    return $this->cache->get("email|{$id}|pending");
+    return $this->cache->getSimpleCache()->get("email|{$id}|pending");
 }
```

  Mind the behaviour differences:
  - A cache miss now returns `null` instead of `false`, so `false === $value` checks must become `null === $value`.
  - Cached data moves from the `cache_items` database table to the adapter configured by the `cache_adapter` parameter (filesystem by default), so it is dropped by a cache clear. The `cache_items` table and `Mautic\CoreBundle\Entity\Cache` entity are kept, but are no longer written to by Mautic itself.
- `Mautic\PluginBundle\Integration\AbstractIntegration::getCache()` returns `Psr\SimpleCache\CacheInterface` instead of `CacheStorageHelper`, and its 2nd constructor argument is now `Mautic\CacheBundle\Cache\CacheProviderInterface`. Keys stay namespaced per integration, so `$this->cache->set('leadFields', $fields)` in an integration keeps working unchanged.
- `Mautic\DashboardBundle\Event\WidgetDetailEvent`: the legacy filesystem widget cache is gone. `setCacheDir()` and `setCacheTimeout()` were removed, the `$cacheProvider` constructor argument is now required, and `setTemplateData()` lost its 2nd `$skipCache` parameter. Widget data is cached only through `Mautic\CacheBundle\Cache\CacheProviderTagAwareInterface`, with the lifetime taken from `Widget::getCacheTimeout()`.
- `Mautic\DashboardBundle\Factory\WidgetDetailEventFactory` no longer takes `UserHelper`, `CoreParametersHelper` and `PathsHelper` constructor arguments.
- Deprecated class `Mautic\CoreBundle\Session\Storage\Handler\RedisSentinelSessionHandler` removed with no replacement. It was deprecated since Mautic 5.0, slated for removal in 6.0, and had no references left in the codebase.
- Deprecated constants `Mautic\LeadBundle\Segment\OperatorOptions::IN` and `::NOT_IN` removed. Use `OperatorOptions::INCLUDING_ANY` and `OperatorOptions::EXCLUDING_ANY` instead — they carry the identical values `in` and `!in`.
- Deprecated method `Mautic\CoreBundle\Entity\UuidTrait::isValidUuid()` removed. Use `Mautic\CoreBundle\Helper\UuidHelper::isValidUuid()` instead — calling static trait methods directly is deprecated in PHP 8.4+.
- Deprecated service alias `mautic.config.model.sysinfo` removed. Use the FQCN service id `Mautic\ConfigBundle\Model\SysinfoModel` instead.
- Deprecated method `Mautic\NotificationBundle\Helper\NotificationHelper::unsubscribe()` removed with no replacement; it was unused. With it, the `LeadRepository` and `DoNotContact` constructor arguments of `NotificationHelper` were removed as well.
- Deprecated service id `symfony.filesystem` removed. `Symfony\Component\Filesystem\Filesystem` is now registered under its class name, so autowired and FQCN-based usages are unaffected; only container lookups by the `symfony.filesystem` string need updating.
- Deprecated service id `mautic.security` removed. `Mautic\CoreBundle\Security\Permissions\CorePermissions` is now registered under its class name only, so autowired and FQCN-based usages are unaffected; only container lookups by the `mautic.security` string need updating:

    ```diff
    -$security = $container->get('mautic.security');
    +$security = $container->get(Mautic\CoreBundle\Security\Permissions\CorePermissions::class);
    ```
- Deprecated action `Mautic\LeadBundle\Controller\AjaxController::addLeadUtmTagsAction()` (ajax action `lead:addLeadUtmTags`) removed with no replacement. Its only caller, the unused JavaScript function `Mautic.createLeadUtmTag()`, was removed as well.
- Deprecated interface `Mautic\CoreBundle\Entity\PublishStatusIconAttributesInterface` removed with no replacement. Nothing implemented it. Use the `CoreEvents::VIEW_INJECT_CUSTOM_TEMPLATE` event to change template params instead.
- Deprecated method `Mautic\CoreBundle\Helper\AbstractFormFieldHelper::setTranslator()` removed. The translator is autowired via the `#[Required] autowireFormFieldHelper()` method, so there is nothing to pass manually.
- Deprecated method `Mautic\CampaignBundle\Executioner\Scheduler\EventScheduler::reschedule()` removed. Use `EventScheduler::rescheduleLogs()` instead, which takes a `Doctrine\Common\Collections\Collection` of logs. Overrides of `rescheduleLogs()` must accept `Collection` (or a wider type), rather than narrowing the parameter to `ArrayCollection`.
- Deprecated method `Mautic\CoreBundle\Model\VariantModelTrait::convertVariant()` removed. Use `Mautic\CoreBundle\Model\VariantConverterService` instead.
- Deprecated method `Mautic\CoreBundle\Doctrine\GeneratedColumn\GeneratedColumns::getForOriginalDateColumnAndUnit()` removed. Use `getGeneratedColumnForDateColumn()` instead — it takes the table name as its first argument and matches on it, while the removed method ignored the table and returned the last matching column of any table:

```diff
-$generatedColumn = $generatedColumns->getForOriginalDateColumnAndUnit('date_added', 'd');
+$generatedColumn = $generatedColumns->getGeneratedColumnForDateColumn('page_hits', 'date_added', 'd');
```

  `Mautic\CoreBundle\Doctrine\GeneratedColumn\GeneratedColumnsInterface` declares `getGeneratedColumnForDateColumn()` in place of the removed method.
- Support for the legacy `mautic:disable-tracking` HTML attribute in email and page content is removed. Use `data-mautic-disable-tracking="true"` instead:

```diff
-<a href="https://mautic.org" mautic:disable-tracking>Do not track me</a>
+<a href="https://mautic.org" data-mautic-disable-tracking="true">Do not track me</a>
```
- Deprecated constant `Mautic\StageBundle\StageEvents::ON_CAMPAIGN_TRIGGER_ACTION` (`mautic.stage.on_campaign_trigger_action`) removed. The `stage.change` campaign action runs through `StageEvents::ON_CAMPAIGN_BATCH_ACTION`. Listen to that event instead.
- Deprecated constant `Mautic\WebhookBundle\WebhookEvents::ON_CAMPAIGN_TRIGGER_ACTION` (`mautic.webhook.campaign_on_trigger_action`) removed, replaced by `WebhookEvents::ON_CAMPAIGN_BATCH_ACTION` (`mautic.webhook.on_campaign_batch_action`). The `campaign.sendwebhook` action now runs on the batch `Mautic\CampaignBundle\Event\PendingEvent` instead of the per-contact, also-deprecated `CampaignExecutionEvent`. Anything registering the action with `'eventName' => WebhookEvents::ON_CAMPAIGN_TRIGGER_ACTION`, or listening on that event, must switch to `'batchEventName' => WebhookEvents::ON_CAMPAIGN_BATCH_ACTION` and a `PendingEvent` listener — iterate `getPending()` and call `pass()`/`fail()` per log.
- Deprecated method `Mautic\CampaignBundle\Entity\CampaignRepository::fetchEmailIdsById()` removed. Use `Mautic\CampaignBundle\Entity\EventRepository::getCampaignEmailEvents()` instead — mind that it returns campaign event rows, not a flat list of email ids.
- Deprecated method `Mautic\LeadBundle\Field\Dispatcher\FieldDeleteDispatcher::dispatchPreDeleteEvent()` removed. Call `dispatchEvent(LeadEvents::FIELD_PRE_DELETE, $entity)` instead. With it, `FieldDeleteDispatcher` no longer takes `Mautic\LeadBundle\Field\BackgroundSettings` as a constructor argument; the background-processing guard already lives in `LeadFieldDeleter` and `FieldColumnDispatcher`.
- Deprecated constant `Mautic\EmailBundle\EmailEvents::ON_CAMPAIGN_TRIGGER_ACTION` (`mautic.email.on_campaign_trigger_action`) removed. Nothing dispatched it any more — both `email.send` campaign actions run through `EmailEvents::ON_CAMPAIGN_BATCH_ACTION`. Listen to that event instead.
- Deprecated methods `Mautic\CoreBundle\Event\BuilderEvent::addTokensFromHelper()` and `::getTokensFromHelper()` removed. Build the tokens with `Mautic\CoreBundle\Helper\BuilderTokenHelper` yourself and pass them to `BuilderEvent::addTokens()`.
- `Mautic\LeadBundle\Entity\LeadListRepository` no longer uses `OperatorListTrait`, so `getFilterExpressionFunctions()`, `getOperatorsForFieldType()` and `getOperatorChoiceList()` are no longer available on the repository. Use `Mautic\LeadBundle\Provider\TypeOperatorProvider` instead. The trait itself is unchanged.
- Deprecated method `Mautic\CampaignBundle\Entity\CampaignRepository::getCampaignLeadCount()` removed with no replacement. It had no callers left.
- Deprecated constant `Mautic\CoreBundle\Command\ModeratedCommand::MODE_LOCK` (`file_lock`) removed, together with the branch that silently rewrote that mode to `flock`. `--lock_mode=file_lock` now fails with `Unknown locking method specified.` — use `--lock_mode=flock`. The `pid`, `flock` and `redis` modes are unchanged.
- Deprecated method `Mautic\CoreBundle\Controller\CommonController::accessDenied()` removed. Use `throwAccessDenied()` (throws `AccessDeniedHttpException`) or `getAccessDeniedFlash()` instead. Note the removed method always threw as well — its `array` return value was unreachable — so `Mautic\LeadBundle\Controller\NoteController::newAction()` and `::editAction()` lost `array` from their return types.
- Deprecated GrapesJS asset endpoint removed: route `grapesjsbuilder_assets` (`/grapesjsbuilder/assets`), `MauticPlugin\GrapesJsBuilderBundle\Controller\FileManagerController::assetsAction()` and `MauticPlugin\GrapesJsBuilderBundle\Helper\FileManager::getImages()`. Use `grapesjsbuilder_media` (`/grapesjsbuilder/media`), `getMediaAction()` and `getMediaFiles()` instead — the builder JS has been requesting the paginated media endpoint since 5.2. With it, the `data-assets` attribute of the `#grapesjsbuilder_assets` element and the `dataAssets` template parameter are gone.
- Deprecated parameters `$removeEmpty` and `$deprecatedIgnoreNumerical` removed from `Mautic\CoreBundle\Helper\AbstractFormFieldHelper::parseList()`, which now takes the list only. `$removeEmpty` was never read; pass the list to `parseBooleanList()` directly in place of `$deprecatedIgnoreNumerical = true`:

```diff
-$choices = FormFieldHelper::parseList($list, true, true);
+$choices = FormFieldHelper::parseBooleanList($list);
```

- Deprecated route `mautic_receive_sms` (`/sms/receive`) removed. It was a Twilio-specific alias that forwarded to `ReplyController::callbackAction()` with `transport` hardcoded to `twilio`. Point the callback URL configured in Twilio at `/sms/twilio/callback` (route `mautic_sms_callback`) instead.
- Deprecated parameter `$formType` removed from `Mautic\FormBundle\Entity\FormRepository::getFormList()`, together with the `f.formType` filter it applied. With it, the `form_type` option of `Mautic\FormBundle\Form\Type\FormListType` is gone — nothing passed it, so the returned form list is unchanged.
- Deprecated methods `Mautic\CampaignBundle\Entity\Campaign::getOnclickMethod()`, `::getDataAttributes()` and `::getTranslationKeysDataAttributes()` removed. They returned hardcoded publish-status confirmation attributes for the campaign list template, which now passes those values inline. Use the `CoreEvents::VIEW_INJECT_CUSTOM_TEMPLATE` event to change template params instead.
- `Mautic\LeadBundle\Entity\LeadRepository` no longer uses `OperatorListTrait`, so `getFilterExpressionFunctions()`, `getOperatorsForFieldType()` and `getOperatorChoiceList()` are no longer available on it. Use `Mautic\LeadBundle\Provider\TypeOperatorProvider` instead. The trait itself is unchanged.
- Deprecated method `Mautic\LeadBundle\Model\FieldModel::getFieldList()` removed. Use `Mautic\LeadBundle\Field\FieldList::getFieldList()` instead — the removed method only proxied to it. `FieldModel` no longer takes `FieldList` as a constructor argument, and the classes that used the proxy take `FieldList` instead of (or next to) `FieldModel`: `Mautic\LeadBundle\Deduplicate\ContactDeduper`, `Mautic\LeadBundle\Deduplicate\CompanyDeduper` (both via `DeduperTrait`, whose `$fieldModel` property is now `$fieldList`), `Mautic\LeadBundle\Form\Type\LeadFieldsType`, `Mautic\LeadBundle\Services\ContactColumnsDictionary`, `Mautic\LeadBundle\Model\LeadModel` and `Mautic\IntegrationsBundle\Sync\SyncDataExchange\Helper\FieldHelper`.
- Deprecated constructor argument `$operators` removed from `Mautic\LeadBundle\Event\LeadListFiltersOperatorsEvent`; the event now starts with an empty operator list. Subscribe to `LeadEvents::LIST_FILTERS_OPERATORS_ON_GENERATE` and call `addOperator()` instead of passing operators in.
- Deprecated template parameter `public` removed from the legacy Mautic 1 page rendering in `Mautic\PageBundle\Controller\PublicController`. Themes still reading `{{ public }}` in `page.html.twig` must drop it.
- Deprecated public method `getFilterExpressionFunctions()` removed from `Mautic\LeadBundle\Entity\OperatorListTrait` (and its override in `Mautic\LeadBundle\Provider\TypeOperatorProvider`). The trait now resolves its operator list through a protected `getFilterOperators()` seam, so behavior is unchanged: `TypeOperatorProvider` still returns the event-driven `FilterOperatorProvider::getAllOperators()` set, while other consumers keep the static `OperatorOptions` set. Code that called `getFilterExpressionFunctions()` on a trait consumer must use `Mautic\LeadBundle\Provider\TypeOperatorProvider` (e.g. `getOperatorsForFieldType()`) or `Mautic\LeadBundle\Segment\OperatorOptions::getFilterExpressionFunctions()` directly.
- Deprecated method `Mautic\EmailBundle\Helper\MailHelper::validateEmail()` removed. Use `Mautic\EmailBundle\Helper\EmailValidator` instead. Its only caller, `MauticPlugin\MauticCrmBundle\Api\HubspotApi::createLead()`, now validates the address itself, as the API helpers are not built through the container and cannot be given the validator service.
- Deprecated parameters `$shortenUrl` and `$utmTags` removed from `Mautic\PageBundle\Model\RedirectModel::generateRedirectUrl()`, which now takes the redirect and the clickthrough only. Call the public `shortenUrl()` and `applyUtmTags()` methods on the returned URL instead:

```diff
-$url = $redirectModel->generateRedirectUrl($redirect, $clickthrough, true, $utmTags);
+$url = $redirectModel->applyUtmTags($redirectModel->generateRedirectUrl($redirect, $clickthrough), $utmTags);
+$url = $redirectModel->shortenUrl($url);
```

- Deprecated support for `:`-prefixed parameter keys removed from `Mautic\LeadBundle\Segment\Query\QueryBuilder::setParameter()`. Pass the key without the colon — `setParameter('foo', $bar)`, not `setParameter(':foo', $bar)`. The `:foo` placeholder in the query string itself is unchanged.
- Deprecated `models` key in bundle `Config/config.php` `services` removed. Services listed under it are no longer registered with the `mautic.model` tag; register models by their class name and let autowiring resolve them.
- Deprecated method `Mautic\FormBundle\Entity\Form::setFormType()` removed with no replacement. Form types are no longer used; the `form_type` column and its getter are unchanged.
- Deprecated method `Mautic\FormBundle\Entity\Form::isStandalone()` removed with no replacement. All forms can now be used in campaigns, so the standalone/campaign distinction no longer exists.
- Deprecated class `Mautic\CampaignBundle\Event\CampaignScheduledEvent` removed. Its only subclass `Mautic\CampaignBundle\Event\ScheduledEvent` absorbed all of its properties and getters, so the dispatched event keeps the same public API. Code type-hinting or `instanceof`-checking `CampaignScheduledEvent` must target `ScheduledEvent` instead.
- Deprecated constant `Mautic\LeadBundle\LeadEvents::ON_CAMPAIGN_TRIGGER_ACTION` (`mautic.lead.on_campaign_trigger_action`) removed. The eight built-in lead campaign actions (change points, change segments, modify tags, add to company, change company score, change owner, update contact, update primary company) and the internal set-manipulator listener now run on the batch event `LeadEvents::ON_CAMPAIGN_BATCH_ACTION` with a `Mautic\CampaignBundle\Event\PendingEvent` instead of the per-contact, also-deprecated `CampaignExecutionEvent`. Plugins that registered an action with `'eventName' => LeadEvents::ON_CAMPAIGN_TRIGGER_ACTION`, or added a listener on that event, must switch to `'batchEventName' => LeadEvents::ON_CAMPAIGN_BATCH_ACTION` and a `PendingEvent` listener — iterate `getPending()` and call `pass()`/`fail()` per log:

```diff
-'eventName' => LeadEvents::ON_CAMPAIGN_TRIGGER_ACTION,
+'batchEventName' => LeadEvents::ON_CAMPAIGN_BATCH_ACTION,
```

```diff
-public function onAction(CampaignExecutionEvent $event): void
-{
-    $lead = $event->getLead();
-    // ...
-    $event->setResult(true);
-}
+public function onAction(PendingEvent $event): void
+{
+    foreach ($event->getPending() as $log) {
+        $lead = $log->getLead();
+        // ...
+        $event->pass($log);
+    }
+}
```

- The `mautic.<bundle>.model.<name>` service aliases for model classes were removed. Every model is now resolved through `Mautic\CoreBundle\Factory\ModelFactory::getModel()` (keyed by the model's static `getName()`), so these aliases were unused. Inject `ModelFactory` and call `getModel('lead.lead')`, or type-hint the concrete model class directly:

```diff
-$leadModel = $container->get('mautic.lead.model.lead');
+$leadModel = $modelFactory->getModel('lead.lead');
```

  Non-model services that happen to live under the same `mautic.<bundle>.model.*` namespace (e.g. `mautic.lead.model.dnc` was a model but `mautic.report.model.report_exporter` is a helper) are unaffected — only aliases pointing at `MauticModelInterface` models were removed.
- Dead routes removed from bundle route config. `mautic_receive_notification` (`/notification/receive`), `mautic_campaign_import_index` (`/s/campaign/import`) and `mautic_integration_companies` (`/plugin/{integration}/company_data`, CRM plugin) pointed at controller actions that do not exist (`NotificationApiController::receiveAction`, `ImportController::indexAction`, `MauticCrmBundle\Controller\PublicController::companyDataAction`), so they returned an error on every request.

- Method `Mautic\CoreBundle\Doctrine\Mapping\AssociationBuilder::isOwnershipParent()` removed. It wrote an `isOwnershipParent` key into the association mapping, and ORM 3 maps associations onto typed `AssociationMapping` objects that reject unknown keys. Mark the entity class with `#[Mautic\CoreBundle\Entity\Attribute\OwnershipParent]` instead, naming the association that carries the owner:

```diff
+#[OwnershipParent('form')]
 class Field
 {
     public static function loadMetadata(ORM\ClassMetadata $metadata): void
     {
         $builder->createManyToOne('form', 'Form')
-            ->isOwnershipParent()
             ->build();
```

- Classes `Mautic\CoreBundle\Doctrine\Mapping\ManyToManyAssociationBuilder` and `Mautic\CoreBundle\Doctrine\Mapping\OneToManyAssociationBuilder` removed, along with the `ClassMetadataBuilder::createManyToMany()` and `createOneToMany()` overrides that returned them. They only existed to add `orphanRemoval()`, which Doctrine's own builders have carried for years. Both `createManyToMany()` and `createOneToMany()` still work; they now return Doctrine's builders.
- Entity `MauticPlugin\MauticTagManagerBundle\Entity\Tag` removed. It mapped the same `lead_tags` table as `Mautic\LeadBundle\Entity\Tag`, declared no fields of its own and existed only to point at the plugin's repository, and ORM 3 rejects a subclass of a mapped entity that declares no inheritance mapping. Use `Mautic\LeadBundle\Entity\Tag`; the plugin's `TagRepository` is a service and is unchanged.
- Method `Mautic\CoreBundle\Doctrine\Type\GeneratedType::getName()` removed, following DBAL 4's removal of `Doctrine\DBAL\Types\Type::getName()`. A type is identified by the name it is registered under.
- Method `Mautic\PageBundle\Entity\HitRepository::getHitCountForSource()` removed as dead code. Nothing in Mautic has called it since it was added in 2014. Build the query with `createQueryBuilder()` if you need the count.
- Constants `PAGE_ON_BUILD` and `PAGE_ON_DISPLAY` removed from `Mautic\PageBundle\PageEvents`. These events are now dispatched by their own event class (all under `Mautic\PageBundle\Event`). Subscribe to the event class instead of the constant, e.g. `PageBuilderEvent::class => 'onPageBuild'`.

    | Removed `PageEvents` constant | New event class |
    |---|---|
    | `PAGE_ON_BUILD` | `PageBuilderEvent` |
    | `PAGE_ON_DISPLAY` | `PageDisplayEvent` |
- Constant `AGGREGATE_STAT_REQUEST` removed from `Mautic\StatsBundle\StatEvents`. The event is now dispatched by its own event class, `Mautic\StatsBundle\Event\AggregateStatRequestEvent`. Subscribe to the event class instead of the constant, e.g. `AggregateStatRequestEvent::class => 'onStatRequest'`.
- Constants `DASHBOARD_ON_MODULE_LIST_GENERATE`, `DASHBOARD_ON_MODULE_FORM_GENERATE`, `DASHBOARD_ON_MODULE_DETAIL_GENERATE` and `DASHBOARD_ON_MODULE_DETAIL_PRE_LOAD` removed from `Mautic\DashboardBundle\DashboardEvents`. These events are now dispatched by their own event class (all under `Mautic\DashboardBundle\Event`). The two detail events used to share one `WidgetDetailEvent` object; `WidgetDetailEvent` is now `abstract` and each event gets a dedicated subclass, so listener type hints keep working. Subscribe to the event class instead of the constant, e.g. `GenerateWidgetDetailEvent::class => 'onWidgetDetailGenerate'`.

    | Removed `DashboardEvents` constant | New event class |
    |---|---|
    | `DASHBOARD_ON_MODULE_LIST_GENERATE` | `WidgetTypeListEvent` |
    | `DASHBOARD_ON_MODULE_FORM_GENERATE` | `WidgetFormEvent` |
    | `DASHBOARD_ON_MODULE_DETAIL_GENERATE` | `GenerateWidgetDetailEvent` |
    | `DASHBOARD_ON_MODULE_DETAIL_PRE_LOAD` | `PreLoadWidgetDetailEvent` |
- Constants `CLIENT_POST_SAVE`, `CLIENT_POST_DELETE`, `API_ON_ENTITY_PRE_SAVE`, `API_ON_ENTITY_POST_SAVE`, `API_PRE_SERIALIZATION_CONTEXT` and `API_POST_SERIALIZATION_CONTEXT` removed from `Mautic\ApiBundle\ApiEvents`. For client saves and deletes, type-hint the generic event below and check `$event->getEntity() instanceof \Mautic\ApiBundle\Entity\oAuth2\Client`. The remaining event classes are in `Mautic\ApiBundle\Event` and extend `ApiEntityEvent` or `ApiSerializationContextEvent`.

    | Removed `ApiEvents` constant | New event class |
    |---|---|
    | `CLIENT_POST_SAVE` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof Client`) |
    | `CLIENT_POST_DELETE` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof Client`) |
    | `API_ON_ENTITY_PRE_SAVE` | `PreSaveApiEntityEvent` |
    | `API_ON_ENTITY_POST_SAVE` | `PostSaveApiEntityEvent` |
    | `API_PRE_SERIALIZATION_CONTEXT` | `PreSerializationContextEvent` |
    | `API_POST_SERIALIZATION_CONTEXT` | `PostSerializationContextEvent` |
- Unused constants `CLIENT_PRE_SAVE`, `BUILD_ROUTE` and `API_PLATFORM_PERMISSION_CONTEXT` removed from `Mautic\ApiBundle\ApiEvents`; they had no dispatcher or listener.
- Class `Mautic\ApiBundle\ApiEvents` removed; it held only the constants listed above and is now empty. Reference the event classes directly.
- Constants `INTEGRATION_CONFIG_BEFORE_SAVE` and `INTEGRATION_CONFIG_AFTER_SAVE` removed from `Mautic\IntegrationsBundle\IntegrationEvents`. These events are now dispatched by their own event class (all under `Mautic\IntegrationsBundle\Event`). The two events used to share one `ConfigSaveEvent` object; `ConfigSaveEvent` is now `abstract` and each event gets a dedicated subclass, so listener type hints keep working. Subscribe to the event class instead of the constant, e.g. `ConfigAfterSaveEvent::class => 'onConfigAfterSave'`.

    | Removed `IntegrationEvents` constant | New event class |
    |---|---|
    | `INTEGRATION_CONFIG_BEFORE_SAVE` | `ConfigBeforeSaveEvent` |
    | `INTEGRATION_CONFIG_AFTER_SAVE` | `ConfigAfterSaveEvent` |
- Class `Mautic\ConfigBundle\ConfigEvents` removed with its `CONFIG_PRE_SAVE` and `CONFIG_POST_SAVE` constants. These events are now dispatched by their own event class (both under `Mautic\ConfigBundle\Event`). The two events used to share one `ConfigEvent` object; each event now gets a dedicated subclass of `ConfigEvent`, so listener type hints keep working. Subscribe to the event class instead of the constant, e.g. `ConfigPreSaveEvent::class => 'onConfigSave'`.

    | Removed `ConfigEvents` constant | New event class |
    |---|---|
    | `CONFIG_PRE_SAVE` | `ConfigPreSaveEvent` |
    | `CONFIG_POST_SAVE` | `ConfigPostSaveEvent` |
- Constants removed from `Mautic\CampaignBundle\CampaignEvents`. These events are dispatched by their own event class (Symfony 4.3+, all under `Mautic\CampaignBundle\Event`), so the constants were only backwards-compatibility shims and are now gone. Subscribe to the event class instead of the constant, e.g. `CampaignBuilderEvent::class => 'onCampaignBuild'`.

    | Removed `CampaignEvents` constant | New event class |
    |---|---|
    | `ON_CAMPAIGN_DELETE` | `DeleteCampaign` |
    | `CAMPAIGN_ON_BUILD` | `CampaignBuilderEvent` |
    | `CAMPAIGN_ON_TRIGGER` | `CampaignTriggerEvent` |
    | `ON_EVENT_EXECUTED` | `ExecutedEvent` |
    | `ON_EVENT_DELETE` | `DeleteEvent` |
    | `ON_EVENT_EXECUTED_BATCH` | `ExecutedBatchEvent` |
    | `ON_EVENT_SCHEDULED` | `ScheduledEvent` |
    | `ON_EVENT_SCHEDULED_BATCH` | `ScheduledBatchEvent` |
    | `ON_EVENT_FAILED` | `FailedEvent` |
    | `ON_EVENT_DECISION_EVALUATION_RESULTS` | `DecisionResultsEvent` |
    | `ON_CAMPAIGN_FAILURE_NOTIFY` | `NotifyOfFailureEvent` |
    | `ON_CAMPAIGN_UNPUBLISH_NOTIFY` | `NotifyOfUnpublishEvent` |
- Constants removed from `Mautic\DynamicContentBundle\DynamicContentEvents`:
    - `ON_CONTACTS_FILTER_EVALUATE` - the event is dispatched by its event class, so subscribe to `Mautic\DynamicContentBundle\Event\ContactFiltersEvaluateEvent::class` instead.
    - `CATEGORY_PRE_SAVE`, `CATEGORY_POST_SAVE`, `CATEGORY_PRE_DELETE` and `CATEGORY_POST_DELETE` - unused duplicates of the former `Mautic\CategoryBundle\CategoryEvents` constants (same string values); subscribe to the generic entity lifecycle events and guard on `Mautic\CategoryBundle\Entity\Category` instead (see the generic entity lifecycle events entry below).
- Constant `PLUGIN_ON_INTEGRATION_REQUEST` removed from `Mautic\PluginBundle\PluginEvents`; it was unused, with no dispatcher or listener.
- Constants `ADD_DONOT_CONTACT` and `REMOVE_DONOT_CONTACT` removed from `Mautic\LeadBundle\Event\DoNotContactAddEvent` and `DoNotContactRemoveEvent`; they were unused, with no dispatcher or listener.
- Classes `Mautic\PluginBundle\Integration\AbstractSsoFormIntegration` and `Mautic\PluginBundle\Integration\AbstractSsoServiceIntegration` removed. No core or bundled integration extended them; they were helper base classes for third-party SSO plugins, built on the OAuth handling of the deprecated `AbstractIntegration`. The plugin SSO hook itself is unchanged: the login page still lists integrations whose settings enable the `sso_service` feature and links to `/s/sso_login/{integration}`, `Mautic\UserBundle\Security\Authenticator\PluginAuthenticator` still dispatches `Mautic\UserBundle\Event\PreAuthenticationEvent` with the integrations that have `sso_service`, and `SsoAuthenticator` still dispatches `Mautic\UserBundle\Event\FormAuthenticationEvent` with those that have `sso_form`. An SSO plugin listens to those events, runs its own authentication (for OAuth2, for example with the IntegrationsBundle `Auth\Provider\Oauth2ThreeLegged` client), finds or creates the user, and calls `setIsAuthenticated()` on the event. The helpers the removed classes provided (`ssoAuthCallback()`, `getUserRole()` reading the `new_user_role` feature setting, `shouldAutoCreateNewUser()` reading `auto_create_user`, and the matching config form fields) must be implemented in the plugin. A plugin that keeps extending the deprecated `AbstractIntegration` for now must also reproduce the overrides the removed classes provided, because the inherited defaults break SSO: `getSupportedFeatures()` must return `['sso_service']` or `['sso_form']` (the default `[]` leaves the integration out of the SSO lookup on a fresh installation); `getFormSettings()` must return `['requires_callback' => true, 'requires_authorization' => false]` for `sso_service` or `['requires_callback' => false, 'requires_authorization' => false]` for `sso_form`; `getAuthCallbackUrl()` must return the `mautic_sso_login_check` route (with the `integration` parameter), since the inherited one points to `mautic_integration_auth_callback` and the identity provider would return to the wrong place; and `extractAuthKeys()` must return the token response without saving it, since the inherited one stores the logging-in user's token in the shared integration settings and does not return it. `Mautic\UserBundle\Event\AuthenticationEvent` (and so `PreAuthenticationEvent` / `FormAuthenticationEvent`) now types its integrations as `Mautic\PluginBundle\Integration\UnifiedIntegrationInterface`, which both `AbstractIntegration` and IntegrationsBundle integrations implement. For single sign-on without a plugin, use the built-in SAML login.
- Trait `Mautic\CoreBundle\Tests\Twig\TwigIntegrationTestTrait` removed; it was never used.
- Classes and the form theme removed from `MauticEmailMarketingBundle`. The Mailchimp, Constant Contact and iContact integrations moved to the IntegrationsBundle (see "Changed code"):

    | Removed | Replacement |
    |---|---|
    | `MauticPlugin\MauticEmailMarketingBundle\Integration\EmailAbstractIntegration` | `Mautic\IntegrationsBundle\Integration\BasicIntegration`, which the three integrations now extend |
    | `MauticPlugin\MauticEmailMarketingBundle\Api\EmailMarketingApi` | None; each client below stands alone |
    | `MauticPlugin\MauticEmailMarketingBundle\Api\MailchimpApi` | `MauticPlugin\MauticEmailMarketingBundle\Client\MailchimpClient` |
    | `MauticPlugin\MauticEmailMarketingBundle\Api\ConstantContactApi` | `MauticPlugin\MauticEmailMarketingBundle\Client\ConstantContactClient` |
    | `MauticPlugin\MauticEmailMarketingBundle\Api\IcontactApi` | `MauticPlugin\MauticEmailMarketingBundle\Client\IcontactClient` |
    | `@MauticEmailMarketing/FormTheme/EmailMarketing/layout.html.twig` form theme | None; the push action settings use the default form theme |
- Trait `Mautic\IntegrationsBundle\Integration\DefaultConfigFormTrait` removed; each method only returned `null`. Implement `getConfigFormName()` and `getConfigFormContentTemplate()` directly on your integration (return `null` to keep the default).
- Method `Mautic\CampaignBundle\Entity\CampaignRepository::getCampaignLeads()` removed as dead code. Nothing in Mautic calls it, and its `$limit` parameter was typed `bool`, so any truthy limit (such as `50`) became `setMaxResults(1)`, while `false` or `0` returned every row. `CampaignModel::getCampaignLeads()` is unrelated and unchanged.
- Protected methods `Mautic\CoreBundle\Model\FormModel::dispatchEventFromBatch()` and `Mautic\LeadBundle\Model\LeadModel::dispatchEventFromBatch()` removed; `dispatchEvent()` now covers both the single and batch save paths. The only behavioral difference was `LeadEvent::setAlreadyProcessedInBatch()`, whose value is read nowhere, so during batch saves `LeadEvent::isAlreadyProcessedInBatch()` now returns `false` instead of `true`.
- Deprecated method `Mautic\CoreBundle\Entity\CommonRepository::getPublishedByDateExpression()` removed. Use `getPublishedByDateOrmExpression()` for a `Doctrine\ORM\QueryBuilder` or `getPublishedByDateDbalExpression()` for a `Doctrine\DBAL\Query\QueryBuilder`; both take the same arguments.
- Deprecated property `leadField` removed from `Mautic\FormBundle\Entity\Field` together with `getLeadField()` and `setLeadField()`. Use `mappedObject` and `mappedField` (`getMappedObject()`/`getMappedField()`) instead. The `lead_field` column is dropped from the `form_fields` table by a migration, which first copies any value not yet present in `mapped_field` (and the matching `mapped_object`). API impact: form fields in `/api/forms` responses no longer include `leadField`, and a `leadField` sent in a request is ignored - send `mappedObject` (`contact` or `company`) and `mappedField` instead. Custom form field templates must read `field.mappedField` instead of `field.leadField`.
- Per-entity lifecycle event classes removed in favor of four generic events in `Mautic\CoreBundle\Event`: `EntityPreSave`, `EntityPostSave`, `EntityPreDelete`, `EntityPostDelete` (all extending `AbstractEntityEvent`). The default `Mautic\CoreBundle\Model\FormModel::dispatchEvent()` dispatches these, so an entity whose model relies on that default no longer needs its own event class or `dispatchEvent()` override. Models with a custom `dispatchEvent()` emit generic events for the lifecycle actions they delegate to the parent. Subscribe to the generic event and check the entity instance inside the listener:

    ```php
    use Mautic\CoreBundle\Event\EntityPostSave;
    use Mautic\EmailBundle\Entity\Email;

    public static function getSubscribedEvents(): array
    {
        return [EntityPostSave::class => 'onPostSave'];
    }

    public function onPostSave(EntityPostSave $event): void
    {
        $entity = $event->getEntity();
        if (!$entity instanceof Email) {
            return;
        }

        // $event->isNew() tells insert vs update
    }
    ```

    The generic events dispatch by class name only, so a listener fires for every entity saved or deleted through the default `dispatchEvent()` (not those handled by a retained override above); the `instanceof` guard is required. Removed classes and their replacement:

    | Removed event class | Replacement |
    |---|---|
    | `Mautic\EmailBundle\Event\EmailPreSaveEvent` | `EntityPreSave` (check `instanceof Email`) |
    | `Mautic\EmailBundle\Event\EmailPostSaveEvent` | `EntityPostSave` (check `instanceof Email`) |
    | `Mautic\EmailBundle\Event\EmailPreDeleteEvent` | `EntityPreDelete` (check `instanceof Email`) |
    | `Mautic\EmailBundle\Event\EmailPostDeleteEvent` | `EntityPostDelete` (check `instanceof Email`) |
    | `Mautic\EmailBundle\Event\EmailEvent` | generic entity events above |
    | `Mautic\LeadBundle\Event\DevicePreSaveEvent` | `EntityPreSave` (check `instanceof LeadDevice`) |
    | `Mautic\LeadBundle\Event\DevicePostSaveEvent` | `EntityPostSave` (check `instanceof LeadDevice`) |
    | `Mautic\LeadBundle\Event\DevicePreDeleteEvent` | `EntityPreDelete` (check `instanceof LeadDevice`) |
    | `Mautic\LeadBundle\Event\DevicePostDeleteEvent` | `EntityPostDelete` (check `instanceof LeadDevice`) |
    | `Mautic\LeadBundle\Event\LeadDeviceEvent` | generic entity events above |
    | `Mautic\LeadBundle\Event\TagPreSaveEvent` | `EntityPreSave` (check `instanceof Tag`) |
    | `Mautic\LeadBundle\Event\TagPostSaveEvent` | `EntityPostSave` (check `instanceof Tag`) |
    | `Mautic\LeadBundle\Event\TagPreDeleteEvent` | `EntityPreDelete` (check `instanceof Tag`) |
    | `Mautic\LeadBundle\Event\TagPostDeleteEvent` | `EntityPostDelete` (check `instanceof Tag`) |
    | `Mautic\LeadBundle\Event\TagEvent` | generic entity events above |
    | `Mautic\NotificationBundle\Event\NotificationEvent` | generic entity events (check `instanceof Notification`) |
    | `Mautic\UserBundle\Event\PreSaveRoleEvent` | `EntityPreSave` (check `instanceof Role`) |
    | `Mautic\UserBundle\Event\PostSaveRoleEvent` | `EntityPostSave` (check `instanceof Role`) |
    | `Mautic\UserBundle\Event\PreDeleteRoleEvent` | `EntityPreDelete` (check `instanceof Role`) |
    | `Mautic\UserBundle\Event\PostDeleteRoleEvent` | `EntityPostDelete` (check `instanceof Role`) |
    | `Mautic\UserBundle\Event\PreDeleteUserEvent` | `EntityPreDelete` (check `instanceof User`) |
    | `Mautic\UserBundle\Event\PostDeleteUserEvent` | `EntityPostDelete` (check `instanceof User`) |
    | `Mautic\WebhookBundle\Event\WebhookPreSaveEvent` | `EntityPreSave` (check `instanceof Webhook`) |
    | `Mautic\WebhookBundle\Event\WebhookPostSaveEvent` | `EntityPostSave` (check `instanceof Webhook`) |
    | `Mautic\WebhookBundle\Event\WebhookPreDeleteEvent` | `EntityPreDelete` (check `instanceof Webhook`) |
    | `Mautic\WebhookBundle\Event\WebhookPostDeleteEvent` | `EntityPostDelete` (check `instanceof Webhook`) |
    | `Mautic\AssetBundle\Event\AssetPreSaveEvent` | `EntityPreSave` (check `instanceof Asset`) |
    | `Mautic\AssetBundle\Event\AssetPostSaveEvent` | `EntityPostSave` (check `instanceof Asset`) |
    | `Mautic\AssetBundle\Event\AssetPreDeleteEvent` | `EntityPreDelete` (check `instanceof Asset`) |
    | `Mautic\AssetBundle\Event\AssetPostDeleteEvent` | `EntityPostDelete` (check `instanceof Asset`) |
    | `Mautic\AssetBundle\Event\AssetEvent` | generic entity events above |
    | `Mautic\SmsBundle\Event\SmsPreSaveEvent` | `EntityPreSave` (check `instanceof Sms`) |
    | `Mautic\SmsBundle\Event\SmsPostSaveEvent` | `EntityPostSave` (check `instanceof Sms`) |
    | `Mautic\SmsBundle\Event\SmsPreDeleteEvent` | `EntityPreDelete` (check `instanceof Sms`) |
    | `Mautic\SmsBundle\Event\SmsPostDeleteEvent` | `EntityPostDelete` (check `instanceof Sms`) |
    | `Mautic\SmsBundle\Event\SmsEvent` | generic entity events above |
    | `Mautic\LeadBundle\Event\ImportPreSaveEvent` | `EntityPreSave` (check `instanceof Import`) |
    | `Mautic\LeadBundle\Event\ImportPostSaveEvent` | `EntityPostSave` (check `instanceof Import`) |
    | `Mautic\LeadBundle\Event\ImportPreDeleteEvent` | `EntityPreDelete` (check `instanceof Import`) |
    | `Mautic\LeadBundle\Event\ImportPostDeleteEvent` | `EntityPostDelete` (check `instanceof Import`) |
    | `Mautic\LeadBundle\Event\NotePreSaveEvent` | `EntityPreSave` (check `instanceof LeadNote`) |
    | `Mautic\LeadBundle\Event\NotePostSaveEvent` | `EntityPostSave` (check `instanceof LeadNote`) |
    | `Mautic\LeadBundle\Event\NotePreDeleteEvent` | `EntityPreDelete` (check `instanceof LeadNote`) |
    | `Mautic\LeadBundle\Event\NotePostDeleteEvent` | `EntityPostDelete` (check `instanceof LeadNote`) |
    | `Mautic\LeadBundle\Event\LeadNoteEvent` | generic entity events above |
    | `Mautic\LeadBundle\Event\ListPreSaveEvent` | `EntityPreSave` (check `instanceof LeadList`) |
    | `Mautic\LeadBundle\Event\ListPostSaveEvent` | `EntityPostSave` (check `instanceof LeadList`) |
    | `Mautic\LeadBundle\Event\ListPreDeleteEvent` | `EntityPreDelete` (check `instanceof LeadList`) |
    | `Mautic\LeadBundle\Event\ListPostDeleteEvent` | `EntityPostDelete` (check `instanceof LeadList`) |
    | `Mautic\CampaignBundle\Event\CampaignPreSaveEvent` | `EntityPreSave` (check `instanceof Campaign`) |
    | `Mautic\CampaignBundle\Event\CampaignPostSaveEvent` | `EntityPostSave` (check `instanceof Campaign`) |
    | `Mautic\CampaignBundle\Event\CampaignPreDeleteEvent` | `EntityPreDelete` (check `instanceof Campaign`) |
    | `Mautic\CampaignBundle\Event\CampaignPostDeleteEvent` | `EntityPostDelete` (check `instanceof Campaign`) |
    | `Mautic\ApiBundle\Event\ClientPostSaveEvent` | `EntityPostSave` (check `instanceof Client`) |
    | `Mautic\ApiBundle\Event\ClientPostDeleteEvent` | `EntityPostDelete` (check `instanceof Client`) |
    | `Mautic\ApiBundle\Event\ClientEvent` | generic entity events above |
    | `Mautic\LeadBundle\Event\CompanyPreSaveEvent` | `EntityPreSave` (check `instanceof Company`) |
    | `Mautic\LeadBundle\Event\CompanyPostSaveEvent` | `EntityPostSave` (check `instanceof Company`) |
    | `Mautic\LeadBundle\Event\CompanyPreDeleteEvent` | `EntityPreDelete` (check `instanceof Company`) |
    | `Mautic\LeadBundle\Event\CompanyPostDeleteEvent` | `EntityPostDelete` (check `instanceof Company`) |

    `Mautic\LeadBundle\Event\ImportEvent` is kept (still extended by `ImportBatchProcessedEvent`); only its four lifecycle subclasses are removed. `Mautic\CampaignBundle\Event\CampaignEvent` is removed too: `CampaignImportExportSubscriber` no longer dispatches it after importing a campaign, as `CampaignModel::saveEntity()` already dispatches `EntityPostSave` - subscribe to that and check `instanceof Campaign`. Note that `EntityPostSave` fires on every campaign save, not only on import, so a listener that needs import-only behavior must add its own guard. `Mautic\LeadBundle\Event\CompanyEvent` (abstract) is kept too (still extended by `CompanySoftDeleteEvent`, which is unchanged); the `ApiBundle` `ClientModel` only dispatched `post_save`/`post_delete`, so only those two Client event classes existed and are removed.

    The entity setters `Mautic\AssetBundle\Event\AssetEvent::setAsset()`, `Mautic\SmsBundle\Event\SmsEvent::setSms()` and `Mautic\LeadBundle\Event\LeadNoteEvent::setLeadNote()` have no replacement: `AbstractEntityEvent` only exposes `getEntity()`, so a `pre_save` listener must modify the entity in place instead of swapping it.

    Segment save and delete listeners must use the generic event types above and read the `LeadList` with `getEntity()`. Only `ListPreUnpublishEvent` and `ListDeleteEvent` still extend `Mautic\LeadBundle\Event\LeadListEvent` and expose `getList()`.

    Constants `NOTIFICATION_PRE_SAVE`, `NOTIFICATION_POST_SAVE`, `NOTIFICATION_PRE_DELETE` and `NOTIFICATION_POST_DELETE` were removed from `Mautic\NotificationBundle\NotificationEvents`; subscribe to the generic event classes instead.

- Responsive float and text-alignment classes now use Bootstrap 5's mobile-first breakpoint names: `md` starts at 768px, `lg` at 992px and `xl` at 1200px. The old `xs` float classes apply only below 768px, so pair the base float class with `float-md-none`.
    | Removed class | Bootstrap 5 replacement |
    |---|---|
    | `.pull-right-xs` | `.float-end .float-md-none` |
    | `.pull-left-xs` | `.float-start .float-md-none` |
    | `.pull-right-sm` | `.float-md-end` |
    | `.pull-left-sm` | `.float-md-start` |
    | `.pull-right-md` | `.float-lg-end` |
    | `.pull-left-md` | `.float-lg-start` |
    | `.pull-right-lg` | `.float-xl-end` |
    | `.pull-left-lg` | `.float-xl-start` |
    | `.text-right-sm` | `.text-md-end` |
    | `.text-left-sm` | `.text-md-start` |
    | `.text-right-md` | `.text-lg-end` |
    | `.text-left-md` | `.text-lg-start` |
    | `.text-right-lg` | `.text-xl-end` |
    | `.text-left-lg` | `.text-xl-start` |

    | Removed class | Bootstrap class |
    |---|---|
    | `.bdr-a` | `.border` |
    | `.bdr-w-0` | `.border-0` |
    | `.bdr-l` | `.border-start` |
    | `.bdr-r` | `.border-end` |
    | `.bdr-t` | `.border-top` |
    | `.bdr-b` | `.border-bottom` |
    | `.bdr-l-wdh-0` | `.border-start-0` |
    | `.bdr-r-wdh-0` | `.border-end-0` |
    | `.bdr-t-wdh-0` | `.border-top-0` |
    | `.bdr-b-wdh-0` | `.border-bottom-0` |
    | `.bdr-rds-0` | `.rounded-0` |
    | `.bdr-rds`, `.bdr-rds-sm`, `.bdr-rds-lg` | No direct equivalent. The radius comes from Mautic's theme, and in the default brand `.rounded-1` or `.rounded-3` would give a different radius. No callers in the repository. |
    | `.bdr-rds-circle` | `.rounded-circle` |
    | `.ovf-h` | `.overflow-hidden` |
    | `.va-t` | `.align-top` |
    | `.va-m` | `.align-middle` |
    | `.va-b` | `.align-bottom` |
    | `.fs-1` | `.flex-shrink-1` |

    Mautic sets `--bs-border-color` to `--border-subtle`, so Bootstrap border utilities keep Mautic's border colour. A custom theme that replaces `--border-subtle` must also set `--bs-border-color` to keep the same appearance.

    `.fs-1` also sets a large font size in Bootstrap 5. Templates that still use it for flex-shrink must switch to `.flex-shrink-1`.

- The Bootstrap Vertical Tabs stylesheet `app/bundles/CoreBundle/Assets/css/libraries/bootstrap/_bootstrap-vertical-tabs.scss`, its `@import` in `_libraries.scss`, and the `.modal-body.p-0 .tabs-left`/`.tabs-right` border-radius override in `app/bundles/CoreBundle/Assets/css/app/scss/_custom.scss` were removed.

    | Removed class | Replacement |
    |---|---|
    | `.tabs-left` | Bootstrap vertical navigation with `.nav` and `.flex-column`, placed on the left with the surrounding layout |
    | `.tabs-right` | Bootstrap vertical navigation with `.nav` and `.flex-column`, placed on the right with the surrounding layout |
    | `.vertical-text` | None; remove this class. |
    | `vertical` and `verticalTabColWidth` options on `@MauticCore/Helper/tabs.html.twig` | Passing either option is ignored; the helper renders horizontal tabs. Callers must build `.nav.flex-column`, placement, and overflow themselves. |

    The helper no longer adds the `.box-layout` wrapper or the `.col-xs-*`, `.height-auto`, `.border-end`, `.ps-0`, and `.pt-0` classes; callers must build their own grid. For example:

    ```html
    <div class="row">
      <ul class="nav nav-tabs flex-column col-md-3" role="tablist">...</ul>
      <div class="tab-content col-md-9">...</div>
    </div>
    ```

    Tab sorting and the overflow plugin now handle horizontal lists only. `Mautic.activateSortableTabs` sorts along the x axis only, so drag sorting on vertical tabs was removed with no replacement. Do not call `Mautic.activateOverflowTabs` (`$.fn.overflowNavs`) on vertical lists; use Bootstrap's vertical navigation without the plugin or provide a vertical overflow container. The Dynamic Content tabs in the email editor no longer use `.tabs-left`.

    Tab triggers rendered by `@MauticCore/Components/tabs.html.twig` are `<button>` elements with `data-bs-toggle="tab"` and `data-bs-target="#pane-id"`, not links with `href="#pane-id"`. Plugins that select the old `a[href="#..."]` markup stop matching; select `[data-bs-target]` or `[data-bs-toggle="tab"]` instead. The vertical variant places the tab list beside the content from 992px up, instead of 1200px.

- The category templates were replaced as follows:

    | Removed template | Replacement |
    |---|---|
    | `@MauticCore/Modules/category--inline.html.twig` | Include `@MauticCore/Components/category.html.twig` with `type: 'inline'`. |
    | `@MauticCore/Modules/category--expanded.html.twig` | Include `@MauticCore/Components/category.html.twig` with `type: 'expanded'` (the default). |

    Uncategorized items in the expanded type now render their text with `text-secondary`.

- Category colours must be a 3- or 6-digit hex value, with or without `#`, or empty. Saving a category with another value, such as `Blue` or `rgb(255, 0, 0)`, fails with `Enter a valid 3- or 6-digit hex color.`, both in the category form and through the API, so API clients must send a hex or empty value. Existing categories that store another value render with the gray label colour until their colour is changed to a 3- or 6-digit hex value. Existing 4- and 8-digit hex values keep their colour on display.

- Custom typography classes removed in favour of Bootstrap 5 utilities. The `.text-success`, `.text-warning`, `.text-danger` colours and the remaining `.fs-*` sizes now come from the Bootstrap `$utilities` maps in `_bootstrap.scss`, so those class names still work. `.text-danger` now uses the theme error text colour (`--text-error`) instead of a fixed red, and links with `.text-danger`, `.text-success`, `.text-warning` or `.text-white` no longer darken on hover.
    | Removed class | Replacement |
    |---|---|
    | `.fw-b` | `.fw-bold` |
    | `.fw-sb` | `.fw-semibold` |
    | `.fw-n` | `.fw-normal` |
    | `.fw-t` | `.fw-light` |
    | `.tt-u` | `.text-uppercase` |
    | `.ellipsis` | `.text-truncate` + `.d-block` |
    | `.text-help` | `.text-helper` + `.type-helper-text-01` |
    | `.text-white.dark-*` | `.text-secondary`. The colour is not identical: the old classes darkened white. |
    | `.text-twitter`, `.text-facebook`, `.text-google` | No replacement. The `$brand-twitter`, `$brand-facebook` and `$brand-google` SCSS variables were removed too. |
    | `.container-fluid.container-xs`, `.container-fluid.container-sm`, `.container-fluid.container-md`, `.container-fluid.container-lg` | Bootstrap `.px-*` utilities. Only the Mautic padding override of 5, 10, 15 and 20px inside the content body was removed; Bootstrap's own `.container-sm`, `.container-md` and `.container-lg` still exist. The spacing scale has no 10, 15 or 20px, so pick the closest step. |
    | `.fs-1`, `.fs-2`, `.fs-3`, `.fs-4`, `.fs-5`, `.fs-6`, `.fs-8`, `.fs-11`, `.fs-24`, `.fs-26`, `.fs-28`, `.fs-32`, `.fs-34`, `.fs-36`, `.fs-38`, `.fs-44`, `.fs-48`, `.fs-50`, `.fs-52`, `.fs-54`, `.fs-56`, `.fs-base`, `.fs-b-p`, `.fs-u-e`, `.fs-u-p` | No replacement. Remaining sizes: `.fs-10`, `.fs-12`, `.fs-14`, `.fs-16`, `.fs-18`, `.fs-20`, `.fs-22`, `.fs-30`, `.fs-40`, `.fs-42`, `.fs-46` and `.fs-b-e`. |

    The `.light-xs`, `.dark-xs`, `.dark-sm`, `.dark-md` and `.dark-lg` modifiers of `.text-white`, `.text-success`, `.text-warning` and `.text-danger`, and the `text-emphasis-variants` SCSS mixin, were removed.

    The Mautic `.page-header` rules in `_type.scss` (15px padding, top margin, no bottom border), their `.container` and `.container-xs` to `.container-lg` negative-margin resets, the `.content-only .page-header` override and the `.blockquote-reverse` rule were removed. The Bootstrap 3 compatibility stylesheet still defines `.page-header` (bottom margin and 1px bottom border) and `.blockquote-reverse` (right padding and 5px right border), so those now apply. Add your own spacing classes where the old page header spacing is needed.

    The `$blockquote-small-color`, `$blockquote-font-size`, `$blockquote-border-color` and `$page-header-border-color` SCSS variables were removed from `_bootstrap-mautic-custom-variables.scss`. The compatibility stylesheet now supplies `!default` fallbacks, with fixed grey values instead of the theme tokens `var(--text-secondary)` and `var(--border-no-color)`.


- Custom background colour classes removed. Bootstrap's `.bg-*` utilities now apply, with the Carbon colours for `.bg-primary`, `.bg-success`, `.bg-info`, `.bg-warning` and `.bg-danger`. The removed classes also forced the text colour, so add a text utility where the text must stay readable. The `bg-color` SCSS mixin and `app/bundles/CoreBundle/Assets/css/app/scss/components/_colors.scss` (with its `@import` in `app/bundles/CoreBundle/Assets/css/app.scss`) were removed.
    | Removed class | Bootstrap 5 replacement |
    |---|---|
    | `.bg-auto` | `.bg-body` |
    | `.bg-white`, `.bg-transparent` | Same class, now from Bootstrap. No forced text colour. |
    | `.bg-primary` | Same class. Add `.text-on-color`. |
    | `.bg-success`, `.bg-info`, `.bg-warning`, `.bg-danger` | Same class. Add `.text-inverse`. |

- Unused Bootstrap 3 compatibility styles removed from `app/bundles/CoreBundle/Assets/css/libraries/bootstrap/_bootstrap-3-compatibility.scss`, and the `.pager` rule from `app/bundles/CoreBundle/Assets/css/app/scss/components/_pagination.scss`. Classes used together are listed with a plus sign.
    | Removed class | Bootstrap 5 replacement |
    |---|---|
    | `.sr-only` | `.visually-hidden` |
    | `.sr-only-focusable` | `.visually-hidden-focusable` |
    | `.visible-xs-block`, `.visible-xs-inline`, `.visible-xs-inline-block` | `.d-block` / `.d-inline` / `.d-inline-block` with `.d-md-none` (below 768px) |
    | `.visible-sm-block`, `.visible-sm-inline`, `.visible-sm-inline-block` | `.d-md-block` / `.d-md-inline` / `.d-md-inline-block` with `.d-lg-none` (768px–991px) |
    | `.visible-md-block`, `.visible-md-inline`, `.visible-md-inline-block` | `.d-lg-block` / `.d-lg-inline` / `.d-lg-inline-block` with `.d-xl-none` (992px–1199px) |
    | `.visible-lg-block`, `.visible-lg-inline`, `.visible-lg-inline-block` | `.d-xl-block` / `.d-xl-inline` / `.d-xl-inline-block` (1200px and wider) |
    | `.visible-print-block`, `.visible-print-inline`, `.visible-print-inline-block` | `.d-print-block` / `.d-print-inline` / `.d-print-inline-block` |
    | `.hidden-xs`, `.hidden-sm`, `.hidden-md`, `.hidden-lg` | `.hidden-xs`: `.d-none` + `.d-md-block`; `.hidden-sm`: `.d-md-none` + `.d-lg-block`; `.hidden-md`: `.d-lg-none` + `.d-xl-block`; `.hidden-lg`: `.d-xl-none` |
    | `.hidden-print` | `.d-print-none` |
    | `.navbar-default`, `.navbar-inverse` | `.navbar` with `.navbar-dark` or a `.bg-*` utility |
    | `.navbar-fixed-top`, `.navbar-fixed-bottom` | `.fixed-top`, `.fixed-bottom` |
    | `.navbar-static-top` | `.navbar`. Bootstrap 5 navbars are not fixed or sticky by default. |
    | `.navbar-btn`, `.navbar-link`, `.text-justify`, `.text-hide` | No replacement. |
    | `.nav-stacked` | `.flex-column` |
    | `.pager` | `.pagination` and `.page-item` |
    | `.embed-responsive`, `.embed-responsive-16by9`, `.embed-responsive-4by3` | Put `.ratio` with `.ratio-16x9` or `.ratio-4x3` on the wrapper |
    | `.embed-responsive-item` | Remove from the child; the ratio is now defined on the wrapper |
    | `.media-left`, `.media-middle`, `.media-bottom` | Flex utilities such as `.d-flex`, `.align-items-center` and `.flex-shrink-0` |

    `.dropdown-menu-left` (use `.dropdown-menu-start`) and `.carousel-control .icon-prev`/`.icon-next` (use `.carousel-control-prev`/`.carousel-control-next`) only lost their standalone rules. Their rules nested inside other selectors are still in the compatibility file. In a legacy `.navbar-right` dropdown without `data-bs-popper`, retain the left alignment explicitly; `.dropdown-menu-start` alone does not override the navbar's right alignment.

    The removed mixins are `hide-text`, `text-hide`, `img-retina`, `resizable`, `animation-name`, `animation-duration`, `animation-timing-function`, `animation-delay`, `animation-iteration-count`, `animation-direction`, `animation-fill-mode`, `content-columns`, `hyphens`, `scaleX`, `scaleY`, `skew`, `rotate`, `rotateX`, `rotateY`, `perspective-origin`, `transform-origin`, `transition-delay`, `gradient-horizontal`, `gradient-directional`, `gradient-horizontal-three-colors`, `gradient-vertical-three-colors`, `gradient-radial`, and `make-xs-column`, `make-xs-column-offset`, `make-xs-column-push`, `make-xs-column-pull`, `make-sm-column`, `make-sm-column-offset`, `make-sm-column-push`, `make-sm-column-pull`, `make-md-column`, `make-md-column-offset`, `make-md-column-push`, `make-md-column-pull`, `make-lg-column`, `make-lg-column-offset`, `make-lg-column-push`, and `make-lg-column-pull`. They have no direct replacement. Other Bootstrap 3 SCSS mixins and variables remain defined in `_bootstrap-3-compatibility.scss` and `_bootstrap-mautic-custom-variables.scss`.

- More bundles moved to the generic entity lifecycle events. Their models no longer override `dispatchEvent()` and the following `pre_save` / `post_save` / `pre_delete` / `post_delete` constants were removed. Subscribe to `EntityPreSave` / `EntityPostSave` / `EntityPreDelete` / `EntityPostDelete` (`Mautic\CoreBundle\Event`) and guard on the entity instance (e.g. `if (!$event->getEntity() instanceof Category) { return; }`):

    | Removed constants | Entity to check |
    |---|---|
    | `Mautic\CategoryBundle\CategoryEvents::CATEGORY_PRE_SAVE` / `CATEGORY_POST_SAVE` / `CATEGORY_PRE_DELETE` / `CATEGORY_POST_DELETE` | `Mautic\CategoryBundle\Entity\Category` |
    | `Mautic\ChannelBundle\ChannelEvents::MESSAGE_PRE_SAVE` / `MESSAGE_POST_SAVE` / `MESSAGE_PRE_DELETE` / `MESSAGE_POST_DELETE` | `Mautic\ChannelBundle\Entity\Message` |
    | `Mautic\DynamicContentBundle\DynamicContentEvents::PRE_SAVE` / `POST_SAVE` / `PRE_DELETE` / `POST_DELETE` | `Mautic\DynamicContentBundle\Entity\DynamicContent` |
    | `Mautic\FormBundle\FormEvents::FORM_PRE_SAVE` / `FORM_POST_SAVE` / `FORM_PRE_DELETE` / `FORM_POST_DELETE` | `Mautic\FormBundle\Entity\Form` |
    | `Mautic\FormBundle\FormEvents::FIELD_PRE_SAVE` / `FIELD_POST_SAVE` / `FIELD_PRE_DELETE` / `FIELD_POST_DELETE` | `Mautic\FormBundle\Entity\Field` |
    | `Mautic\PageBundle\PageEvents::PAGE_PRE_SAVE` / `PAGE_POST_SAVE` / `PAGE_PRE_DELETE` / `PAGE_POST_DELETE` | `Mautic\PageBundle\Entity\Page` |
    | `Mautic\PointBundle\PointEvents::POINT_PRE_SAVE` / `POINT_POST_SAVE` / `POINT_PRE_DELETE` / `POINT_POST_DELETE` | `Mautic\PointBundle\Entity\Point` |
    | `Mautic\PointBundle\PointEvents::TRIGGER_PRE_SAVE` / `TRIGGER_POST_SAVE` / `TRIGGER_PRE_DELETE` / `TRIGGER_POST_DELETE` | `Mautic\PointBundle\Entity\Trigger` |
    | `Mautic\PointBundle\PointGroupEvents::GROUP_PRE_SAVE` / `GROUP_POST_SAVE` / `GROUP_PRE_DELETE` / `GROUP_POST_DELETE` | `Mautic\PointBundle\Entity\Group` |
    | `Mautic\ReportBundle\ReportEvents::REPORT_PRE_SAVE` / `REPORT_POST_SAVE` / `REPORT_PRE_DELETE` / `REPORT_POST_DELETE` | `Mautic\ReportBundle\Entity\Report` |
    | `Mautic\StageBundle\StageEvents::STAGE_PRE_SAVE` / `STAGE_POST_SAVE` / `STAGE_PRE_DELETE` / `STAGE_POST_DELETE` | `Mautic\StageBundle\Entity\Stage` |
    | `MauticPlugin\MauticFocusBundle\FocusEvents::PRE_SAVE` / `POST_SAVE` / `PRE_DELETE` / `POST_DELETE` | `MauticPlugin\MauticFocusBundle\Entity\Focus` |

    The matching per-entity event classes were only dispatched for these actions and are removed as well: `Mautic\CategoryBundle\Event\CategoryEvent`, `Mautic\ChannelBundle\Event\MessageEvent`, `Mautic\DynamicContentBundle\Event\DynamicContentEvent`, `Mautic\FormBundle\Event\FormEvent`, `Mautic\PointBundle\Event\PointEvent`, `Mautic\PointBundle\Event\TriggerEvent`, `Mautic\PointBundle\Event\GroupEvent`, `Mautic\ReportBundle\Event\ReportEvent`, `Mautic\StageBundle\Event\StageEvent` and `MauticPlugin\MauticFocusBundle\Event\FocusEvent`. `Mautic\FormBundle\Event\FormFieldEvent` and `Mautic\PageBundle\Event\PageEvent` are removed too, as they were only dispatched by the removed `Mautic\FormBundle\Model\FieldModel` and `Mautic\PageBundle\Model\PageModel` `dispatchEvent()` overrides; the unwired `Mautic\PageBundle\EventListener\PageSubscriber::deletePageDraft()` listener that took `PageEvent` is removed with it. Their entity setters (`CategoryEvent::setCategory()`, `DynamicContentEvent::setDynamicContent()`, `FormEvent::setForm()`, `PointEvent::setPoint()`, `TriggerEvent::setTrigger()`, `GroupEvent::setGroup()`, `ReportEvent::setReport()`, `StageEvent::setStage()` and `FocusEvent::setFocus()`) have no replacement: the only entity accessor on `AbstractEntityEvent` is `getEntity()` and there is no setter, so a `pre_save` listener must modify the entity in place instead of swapping it.

    `Mautic\CategoryBundle\CategoryEvents` and `Mautic\PointBundle\PointGroupEvents` are removed too. Their remaining `CATEGORY_ON_BUNDLE_LIST_BUILD` and `SCORE_CHANGE` constants are no longer used, as those events are dispatched by class: subscribe to `Mautic\CategoryBundle\Event\CategoryTypesEvent::class` and `Mautic\PointBundle\Event\GroupScoreChangeEvent::class` instead.
- Contact (`Mautic\LeadBundle\Entity\Lead`) lifecycle events moved to the generic entity events. `Mautic\LeadBundle\Model\LeadModel` no longer overrides `dispatchEvent()`, and `Mautic\LeadBundle\Tracker\ContactTracker` dispatches `EntityPreSave` / `EntityPostSave` when it creates a new visitor. Subscribe to the generic event and check `instanceof Lead`:

    | Removed event class | Replacement |
    |---|---|
    | `Mautic\LeadBundle\Event\LeadPreSaveEvent` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof Lead`) |
    | `Mautic\LeadBundle\Event\LeadPostSaveEvent` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof Lead`) |
    | `Mautic\LeadBundle\Event\LeadPreDeleteEvent` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof Lead`) |
    | `Mautic\LeadBundle\Event\LeadPostDeleteEvent` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof Lead`) |

    `Mautic\LeadBundle\Event\LeadEvent` is kept as the `abstract` base of `LeadIdentifiedEvent`; its unused `isAlreadyProcessedInBatch()` and `setAlreadyProcessedInBatch()` methods are removed. `LeadPreBatchSaveEvent` and `LeadPostBatchSaveEvent` are kept too, but `SaveBatchLeadsEvent::getLeadsEvents()` now returns `Mautic\CoreBundle\Event\AbstractEntityEvent[]` instead of `LeadEvent[]` - use `getEntity()` instead of `getLead()`. `Mautic\LeadBundle\Helper\LeadChangeEventDispatcher::dispatchEvents()` now takes an `EntityPostSave` instead of a `LeadEvent`. `LeadEvent::setLead()` has no replacement on the generic events, so a `pre_save` listener must modify the contact in place instead of swapping it via `setLead()`.

- Custom field (`Mautic\LeadBundle\Entity\LeadField`) lifecycle events moved to the generic entity events. `Mautic\LeadBundle\Model\FieldModel` no longer overrides `dispatchEvent()` and no longer takes a `FieldSaveDispatcher` in its constructor. `Mautic\LeadBundle\Field\LeadFieldSaver` and `LeadFieldDeleter` dispatch the same generic events, so `FieldSaveDispatcher::dispatchPreSaveEvent()` / `dispatchPostSaveEvent()` now return `EntityPreSave` / `EntityPostSave` and `FieldDeleteDispatcher::dispatchPostDeleteEvent()` returns `EntityPostDelete`. Subscribe to the generic event and check `instanceof LeadField` - `Mautic\FormBundle\Entity\Field` goes through the same generic events:

    | Removed event class | Replacement |
    |---|---|
    | `Mautic\LeadBundle\Event\FieldPreSaveEvent` | `Mautic\CoreBundle\Event\EntityPreSave` (check `instanceof LeadField`) |
    | `Mautic\LeadBundle\Event\FieldPostSaveEvent` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof LeadField`) |
    | `Mautic\LeadBundle\Event\FieldPreDeleteEvent` | `Mautic\CoreBundle\Event\EntityPreDelete` (check `instanceof LeadField`) |
    | `Mautic\LeadBundle\Event\FieldPostDeleteEvent` | `Mautic\CoreBundle\Event\EntityPostDelete` (check `instanceof LeadField`) |
    | `Mautic\LeadBundle\Event\LeadFieldEvent` | generic entity events above; `getField()` becomes `getEntity()` and `setField()` has no replacement |

- Message queue (`Mautic\ChannelBundle\Entity\MessageQueue`) lifecycle events moved to the generic entity events. `Mautic\ChannelBundle\Model\MessageQueueModel` now dispatches `Mautic\CoreBundle\Event\EntityPreSave` / `EntityPostSave` / `EntityPreDelete` / `EntityPostDelete` for message queue entities. Subscribe to the generic event and check `instanceof MessageQueue`:

    | Removed | Replacement |
    |---|---|
    | `Mautic\ChannelBundle\Event\MessageQueueEvent` | `Mautic\CoreBundle\Event\EntityPostSave` (check `instanceof MessageQueue`) |
    | `Mautic\ChannelBundle\Event\MessageQueueEvent::getMessageQueue()` | `Mautic\CoreBundle\Event\AbstractEntityEvent::getEntity()` |
    | `Mautic\ChannelBundle\Event\MessageQueueEvent::setMessageQueue()` | None; modify the entity in place |
    | `Mautic\ChannelBundle\ChannelEvents::MESSAGE_QUEUED` | `Mautic\CoreBundle\Event\EntityPostSave` (check `$event->getEntity() instanceof MessageQueue`) |

- The segment list row template `@MauticLead/List/_list_row.html.twig` was removed. The segment list renders its rows through `@MauticLead/List/_list.html.twig` only, so a theme or plugin that overrides the old file no longer has any effect; override `_list.html.twig` instead.

- Unused event name constants removed. Their events are dispatched by event class, so the constants were no longer read anywhere and a listener keyed on them was never called. Key the listener on the event class instead:

    | Removed constant | Event class to listen to |
    |---|---|
    | `Mautic\ChannelBundle\ChannelEvents::ADD_CHANNEL` | `Mautic\ChannelBundle\Event\ChannelEvent` |
    | `Mautic\ChannelBundle\ChannelEvents::CHANNEL_BROADCAST` | `Mautic\ChannelBundle\Event\ChannelBroadcastEvent` |
    | `Mautic\ChannelBundle\ChannelEvents::PROCESS_MESSAGE_QUEUE` | `Mautic\ChannelBundle\Event\MessageQueueProcessEvent` |
    | `Mautic\ChannelBundle\ChannelEvents::PROCESS_MESSAGE_QUEUE_BATCH` | `Mautic\ChannelBundle\Event\MessageQueueBatchProcessEvent` |
    | `MauticPlugin\MauticFocusBundle\FocusEvents::FOCUS_ON_VIEW` | `MauticPlugin\MauticFocusBundle\Event\FocusViewEvent` |
    | `Mautic\FormBundle\FormEvents::FORM_ON_BUILD` | `Mautic\FormBundle\Event\FormBuilderEvent` |
    | `Mautic\FormBundle\FormEvents::ON_FIELD_COLLECT` | `Mautic\FormBundle\Event\FieldCollectEvent` |
    | `Mautic\FormBundle\FormEvents::ON_OBJECT_COLLECT` | `Mautic\FormBundle\Event\ObjectCollectEvent` |
    | `Mautic\LeadBundle\LeadEvents::ADJUST_FILTER_FORM_TYPE_FOR_FIELD` | `Mautic\LeadBundle\Event\FormAdjustmentEvent` |
    | `Mautic\LeadBundle\LeadEvents::COLLECT_FILTER_CHOICES_FOR_LIST_FIELD_TYPE` | `Mautic\LeadBundle\Event\ListFieldChoicesEvent` |
    | `Mautic\LeadBundle\LeadEvents::COLLECT_OPERATORS_FOR_FIELD` | `Mautic\LeadBundle\Event\FieldOperatorsEvent` |
    | `Mautic\LeadBundle\LeadEvents::COLLECT_OPERATORS_FOR_FIELD_TYPE` | `Mautic\LeadBundle\Event\TypeOperatorsEvent` |
    | `Mautic\LeadBundle\LeadEvents::COMPANY_BUILD_SEARCH_COMMANDS` | `Mautic\LeadBundle\Event\CompanyBuildSearchEvent` |
    | `Mautic\LeadBundle\LeadEvents::IMPORT_ON_FIELD_MAPPING` | `Mautic\LeadBundle\Event\ImportMappingEvent` |
    | `Mautic\LeadBundle\LeadEvents::IMPORT_ON_INITIALIZE` | `Mautic\LeadBundle\Event\ImportInitEvent` |
    | `Mautic\LeadBundle\LeadEvents::IMPORT_ON_PROCESS` | `Mautic\LeadBundle\Event\ImportProcessEvent` |
    | `Mautic\LeadBundle\LeadEvents::IMPORT_ON_VALIDATE` | `Mautic\LeadBundle\Event\ImportValidateEvent` |
    | `Mautic\LeadBundle\LeadEvents::LEAD_BUILD_SEARCH_COMMANDS` | `Mautic\LeadBundle\Event\LeadBuildSearchEvent` |
    | `Mautic\LeadBundle\LeadEvents::LEAD_CATEGORY_CHANGE` | `Mautic\LeadBundle\Event\CategoryChangeEvent` |
    | `Mautic\LeadBundle\LeadEvents::LEAD_FIELD_PRE_ADD_COLUMN` | `Mautic\LeadBundle\Field\Event\AddColumnEvent` |
    | `Mautic\LeadBundle\LeadEvents::LEAD_FIELD_PRE_ADD_COLUMN_BACKGROUND_JOB` | `Mautic\LeadBundle\Field\Event\AddColumnBackgroundEvent` |
    | `Mautic\LeadBundle\LeadEvents::LEAD_FIELD_PRE_DELETE_COLUMN` | `Mautic\LeadBundle\Field\Event\DeleteColumnEvent` |
    | `Mautic\LeadBundle\LeadEvents::LEAD_FIELD_PRE_DELETE_COLUMN_BACKGROUND_JOB` | `Mautic\LeadBundle\Field\Event\DeleteColumnBackgroundEvent` |
    | `Mautic\LeadBundle\LeadEvents::LEAD_FIELD_PRE_UPDATE_COLUMN` | `Mautic\LeadBundle\Field\Event\UpdateColumnEvent` |
    | `Mautic\LeadBundle\LeadEvents::LEAD_FIELD_PRE_UPDATE_COLUMN_BACKGROUND_JOB` | `Mautic\LeadBundle\Field\Event\UpdateColumnBackgroundEvent` |
    | `Mautic\LeadBundle\LeadEvents::LEAD_UTMTAGS_ADD` | `Mautic\LeadBundle\Event\LeadUtmTagsEvent` |
    | `Mautic\LeadBundle\LeadEvents::LIST_FILTERS_MERGE` | `Mautic\LeadBundle\Event\LeadListMergeFiltersEvent` |
    | `Mautic\LeadBundle\LeadEvents::LIST_FILTERS_OPERATORS_ON_GENERATE` | `Mautic\LeadBundle\Event\LeadListFiltersOperatorsEvent` |
    | `Mautic\LeadBundle\LeadEvents::LIST_FILTERS_OPERATOR_QUERYBUILDER_ON_GENERATE` | `Mautic\LeadBundle\Event\SegmentOperatorQueryBuilderEvent` |
    | `Mautic\LeadBundle\LeadEvents::LIST_FILTERS_QUERYBUILDER_GENERATED` | `Mautic\LeadBundle\Event\LeadListQueryBuilderGeneratedEvent` |
    | `Mautic\LeadBundle\LeadEvents::SEGMENT_ON_DECORATOR_DELEGATE` | `Mautic\LeadBundle\Event\LeadListFiltersDecoratorDelegateEvent` |
    | `Mautic\LeadBundle\LeadEvents::TIMELINE_ON_GENERATE` | `Mautic\LeadBundle\Event\LeadTimelineEvent` |
    | `Mautic\NotificationBundle\NotificationEvents::NOTIFICATION_ON_SEND` | `Mautic\NotificationBundle\Event\NotificationSendEvent` |
    | `Mautic\PageBundle\PageEvents::ON_CONTACT_TRACKED` | `Mautic\PageBundle\Event\TrackingEvent` |
    | `Mautic\PageBundle\PageEvents::ON_REDIRECT_GENERATE` | `Mautic\PageBundle\Event\RedirectGenerationEvent` |
    | `Mautic\PageBundle\PageEvents::REDIRECT_DO_NOT_TRACK` | `Mautic\PageBundle\Event\UntrackableUrlsEvent` |
    | `Mautic\PageBundle\PageEvents::VIDEO_ON_HIT` | `Mautic\PageBundle\Event\VideoHitEvent` |
    | `Mautic\PointBundle\PointEvents::POINT_ON_ACTION` | `Mautic\PointBundle\Event\PointActionEvent` |
    | `Mautic\ReportBundle\ReportEvents::REPORT_ON_BUILD` | `Mautic\ReportBundle\Event\ReportBuilderEvent` |
    | `Mautic\ReportBundle\ReportEvents::REPORT_ON_COLUMN_COLLECT` | `Mautic\ReportBundle\Event\ColumnCollectEvent` |
    | `Mautic\ReportBundle\ReportEvents::REPORT_ON_DISPLAY` | `Mautic\ReportBundle\Event\ReportDataEvent` |
    | `Mautic\ReportBundle\ReportEvents::REPORT_ON_GENERATE` | `Mautic\ReportBundle\Event\ReportGeneratorEvent` |
    | `Mautic\ReportBundle\ReportEvents::REPORT_ON_GRAPH_GENERATE` | `Mautic\ReportBundle\Event\ReportGraphEvent` |
    | `Mautic\ReportBundle\ReportEvents::REPORT_PERMANENT_FILE_CREATED` | `Mautic\ReportBundle\Event\PermanentReportFileCreatedEvent` |
    | `Mautic\ReportBundle\ReportEvents::REPORT_QUERY_PRE_EXECUTE` | `Mautic\ReportBundle\Event\ReportQueryEvent` |
    | `Mautic\ReportBundle\ReportEvents::REPORT_SCHEDULE_SEND` | `Mautic\ReportBundle\Event\ReportScheduleSendEvent` |
    | `Mautic\StageBundle\StageEvents::STAGE_ON_BUILD` | `Mautic\StageBundle\Event\StageBuilderEvent` |
    | `Mautic\WebhookBundle\WebhookEvents::WEBHOOK_ON_BUILD` | `Mautic\WebhookBundle\Event\WebhookBuilderEvent` |
    | `Mautic\WebhookBundle\WebhookEvents::WEBHOOK_ON_REQUEST` | `Mautic\WebhookBundle\Event\WebhookRequestEvent` |
    | `Mautic\WebhookBundle\WebhookEvents::WEBHOOK_QUEUE_ON_ADD` | `Mautic\WebhookBundle\Event\WebhookQueueEvent` |

    `Mautic\ReportBundle\ReportEvents` had no constants left and is removed too.

    These constants are removed with no replacement, as no event was dispatched for them:

    - `Mautic\LeadBundle\LeadEvents::FILTER_CHOICE_FIELDS`
    - `Mautic\NotificationBundle\NotificationEvents::NOTIFICATION_ON_FORM_ACTION_SEND`
    - `Mautic\StageBundle\StageEvents::STAGE_ON_ACTION`
    - `Mautic\WebhookBundle\WebhookEvents::WEBHOOK_POST_EXECUTE`
    - `Mautic\WebhookBundle\WebhookEvents::WEBHOOK_PRE_EXECUTE`

- `dispatchEvent()` overrides removed from `Mautic\LeadBundle\Model\ImportModel`, `Mautic\LeadBundle\Model\ListModel` and `Mautic\ChannelBundle\Model\MessageQueueModel`. The models dispatch their own events directly, so listeners keep working without a change. A subclass that calls or overrides `dispatchEvent()` with one of these actions must dispatch or listen to the event class instead:

    | Removed action | Event class |
    |---|---|
    | `batch_processed` in `ImportModel` | `Mautic\LeadBundle\Event\ImportBatchProcessedEvent` |
    | `on_list_delete` in `ListModel` | `Mautic\LeadBundle\Event\ListDeleteEvent` |
    | `pre_unpublish` in `ListModel` | `Mautic\LeadBundle\Event\ListPreUnpublishEvent`, dispatched by `ListModel::togglePublishStatus()` |
    | `process_message_queue` in `MessageQueueModel` | `Mautic\ChannelBundle\Event\MessageQueueProcessEvent` |
    | `process_batch_message_queue` in `MessageQueueModel` | `Mautic\ChannelBundle\Event\MessageQueueBatchProcessEvent` |

    `Mautic\CoreBundle\Model\FormModel::togglePublishStatus()` no longer calls `dispatchEvent('pre_unpublish', ...)`. A plugin model override handling that action silently stops running; override `togglePublishStatus()` instead and run that logic before calling the parent, as `ListModel` does. Guard it with `if ($entity->isPublished(false))`, so it runs only when unpublishing; this matches the `expired`, `pending` and `published` statuses the removed action was limited to.

## Changed code

- The tracking script now sends `global_privacy_control` next to `do_not_track`, and Mautic doesn't track a page view that carries either of them as `1` or `true` on `/mtc/event`, `/mtracking.gif` or `/mtc`. Until now the `do_not_track` value was only stored with the page hit. A site that sets `do_not_track: true` itself in `mt('send', 'pageview', {...})` will see those page views skipped, so remove the parameter if they should still be tracked.
- `bin/console mautic:install` now exits with code `1` when installation requirements are not met. It also checks them when started from a later step.
- `geoip2/geoip2` was updated from version 2 to 3. Plugins that read GeoIP2 records directly can no longer use the `raw` property of models or the `record` property of records; use the typed readonly properties or `jsonSerialize()`.
- `giggsey/libphonenumber-for-php` was updated from version 8 to 9. `libphonenumber\PhoneNumberFormat`, `PhoneNumberType` and the other constant classes are now native enums, so pass the enum case instead of an integer. `Mautic\CoreBundle\Helper\PhoneNumberHelper::format()` takes `PhoneNumberFormat $format` and returns `string`.
- `guzzlehttp/guzzle` was updated from version 7 to 8, together with `guzzlehttp/psr7` 3, `guzzlehttp/promises` 3 and `guzzlehttp/oauth-subscriber` 1. `php-http/guzzle7-adapter` was removed. Plugins that use Guzzle should read the [Guzzle upgrade guide](https://github.com/guzzle/guzzle/blob/8.8/UPGRADING.md). The most common changes:
    - `RequestException` has no `getResponse()` and `hasResponse()` methods. Catch `GuzzleHttp\Exception\ResponseException` to read the response.
    - The HTTP method is sent as written, so use `POST` instead of `post`.
    - Header values must be strings. `null` and integers are rejected.
    - `CurlHandler` rejects unknown constructor options. The callable passed to `Mautic\PluginBundle\Integration\AbstractIntegration::setClientFactory()` still receives the cURL options, but must not pass them as `new CurlHandler(['options' => $options])`.
- `barryvdh/elfinder-flysystem-driver` was updated to 0.6, which brings `intervention/image` 4 instead of 2.
- SAML login now uses `robrichards/xmlseclibs` 4, which refuses encrypted assertions that use RSA-1.5 (PKCS#1 v1.5) key transport (`http://www.w3.org/2001/04/xmlenc#rsa-1_5`, `RobRichards\XMLSecLibs\XMLSecurityKey::RSA_1_5`). If your identity provider encrypts assertions with RSA-1.5, switch it to RSA-OAEP (`http://www.w3.org/2001/04/xmlenc#rsa-oaep-mgf1p`, `RobRichards\XMLSecLibs\XMLSecurityKey::RSA_OAEP_MGF1P`) before upgrading, or SAML login fails. xmlseclibs 4 also refuses signatures that use an XPath transform (`http://www.w3.org/TR/1999/REC-xpath-19991116`), encrypted or not; SAML identity providers do not normally use one.
- `Mautic\CoreBundle\Controller\AbstractStandardFormController::deleteStandard()` and `batchDeleteStandard()` now require the model returned for `getModelName()` to extend `Mautic\CoreBundle\Model\FormModel` and throw a `LogicException` otherwise, as `editStandard()` and `newStandard()` already did.
- `Mautic\NotificationBundle\Integration\OneSignalIntegration` now extends `Mautic\IntegrationsBundle\Integration\BasicIntegration` instead of the deprecated `Mautic\PluginBundle\Integration\AbstractIntegration`, so it is no longer an `AbstractIntegration`. Methods that only `AbstractIntegration` provides no longer exist on it, for example `getKeys()`, `getDecryptedApiKeys()`, `getFormSettings()` and `isCoreIntegration()`; it still has `getName()`, `getDisplayName()`, `getIcon()`, `getIntegrationSettings()` and `getSupportedFeatures()`. Load the integration with its API keys decrypted through the new `Mautic\NotificationBundle\Helper\OneSignalIntegrationHelper` (`getIntegration()` / `getPublishedIntegration()`) instead of `Mautic\PluginBundle\Helper\IntegrationHelper::getIntegrationObject('OneSignal')` and `getKeys()` / `getDecryptedApiKeys()`.
- Methods removed from `Mautic\NotificationBundle\Integration\OneSignalIntegration`. The configuration form is now `Mautic\NotificationBundle\Integration\Support\ConfigSupport`:

    | Removed method | Replacement |
    |---|---|
    | `getRequiredKeyFields()` | `Mautic\NotificationBundle\Form\Type\OneSignalKeysType` (the four keys, required while the integration is published) |
    | `appendToForm()` | `Mautic\NotificationBundle\Form\Type\OneSignalFeatureSettingsType` (subdomain name and platforms) |
    | `getSupportedFeatureTooltips()` | None; the IntegrationsBundle config form does not show feature tooltips |
    | `getAuthenticationType()` | None |
- The saved OneSignal feature settings `subdomain_name` and `platforms` moved under `featureSettings['integration']`; a migration moves existing values. Code that read them from the top level of `Mautic\PluginBundle\Entity\Integration::getFeatureSettings()` should call `Mautic\NotificationBundle\Integration\OneSignalIntegration::getIntegrationFeatureSettings()` instead.
- These constructors now take `Mautic\NotificationBundle\Helper\OneSignalIntegrationHelper` instead of `Mautic\PluginBundle\Helper\IntegrationHelper`: `Mautic\NotificationBundle\EventListener\CampaignSubscriber`, `Mautic\NotificationBundle\EventListener\ChannelSubscriber`, `Mautic\NotificationBundle\EventListener\PageSubscriber`, `Mautic\NotificationBundle\EventListener\BuildJsSubscriber`, `Mautic\NotificationBundle\Helper\NotificationHelper` and `Mautic\NotificationBundle\Form\Type\MobileNotificationDetailsType`. `Mautic\NotificationBundle\Api\OneSignalApi` takes it as an additional fourth argument.
- `Mautic\SmsBundle\Integration\TwilioIntegration` now extends `Mautic\IntegrationsBundle\Integration\BasicIntegration` instead of the deprecated `Mautic\PluginBundle\Integration\AbstractIntegration`, so it is no longer an `AbstractIntegration`, and it is no longer `final`. Methods that only `AbstractIntegration` provides no longer exist on it (the table below gives replacements for the ones callers used); it still has `getName()`, `getDisplayName()`, `getIcon()`, `getIntegrationSettings()` and `getSupportedFeatures()`. Instead of `Mautic\PluginBundle\Helper\IntegrationHelper::getIntegrationObject('Twilio')`, get the integration with `Mautic\IntegrationsBundle\Helper\IntegrationsHelper::getIntegration('Twilio')`, which loads its settings with the API keys decrypted. It throws `Mautic\IntegrationsBundle\Exception\IntegrationNotFoundException` when Twilio has no saved settings yet, for example on a fresh installation; catch it instead of checking for `false` as with `getIntegrationObject()`. Publishing Twilio no longer dispatches `Mautic\PluginBundle\Event\PluginIsPublishedEvent`, so a listener can no longer reject the save with a validation message, and there is no replacement for that. A listener to `Mautic\IntegrationsBundle\Event\ConfigBeforeSaveEvent` can call `getIntegrationConfiguration()->setIsPublished(false)` to keep Twilio unpublished, but the other submitted settings are still saved and no message is shown.
- Twilio's API keys no longer dispatch the `Mautic\PluginBundle\PluginEvents` key events. Listen to these events instead:

    | Old event | New event |
    |---|---|
    | `Mautic\PluginBundle\PluginEvents::PLUGIN_ON_INTEGRATION_KEYS_ENCRYPT` | `Mautic\IntegrationsBundle\Event\KeysEncryptionEvent` |
    | `Mautic\PluginBundle\PluginEvents::PLUGIN_ON_INTEGRATION_KEYS_DECRYPT` | `Mautic\IntegrationsBundle\Event\KeysDecryptionEvent` |
- Twilio's settings page no longer dispatches the `Mautic\PluginBundle\Event` integration events. Listen to these events instead:

    | Old event | New event |
    |---|---|
    | `Mautic\PluginBundle\Event\PluginIntegrationEvent` | `Mautic\IntegrationsBundle\Event\ConfigBeforeSaveEvent` before the settings are saved, `Mautic\IntegrationsBundle\Event\ConfigAfterSaveEvent` after. Unlike the old event, `ConfigBeforeSaveEvent` is also dispatched when a published configuration fails validation and is not saved, so put side effects in a `ConfigAfterSaveEvent` listener. An unpublished configuration is saved even with validation errors, and both events are dispatched for it, so a listener that needs valid settings must check them itself |
    | `Mautic\PluginBundle\Event\PluginIntegrationFormDisplayEvent` | `Mautic\IntegrationsBundle\Event\FormLoadEvent`, dispatched before the settings form is built. It gives access to the integration's configuration but not to display settings such as `hide_keys`; change fields with a Symfony form type extension instead |
    | `Mautic\PluginBundle\Event\PluginIntegrationFormBuildEvent` | None; a Symfony form type extension for `Mautic\SmsBundle\Form\Type\TwilioKeysType` or `Mautic\SmsBundle\Form\Type\TwilioFeatureSettingsType` can change the fields |
- Twilio's settings form is now named `integration_config` instead of `integration_details` and posts to the `mautic_integration_config` route (`/s/integration/Twilio/config`). Code or tests that submit Twilio's settings must use the new field names, for example `integration_config[apiKeys][username]` instead of `integration_details[apiKeys][username]`.
- Methods removed from `Mautic\SmsBundle\Integration\TwilioIntegration`. The configuration form is now `Mautic\SmsBundle\Integration\Support\ConfigSupport`:

    | Removed method | Replacement |
    |---|---|
    | `getSecretKeys()` | The Auth Token field in `Mautic\SmsBundle\Form\Type\TwilioKeysType`; leaving it blank keeps the saved token |
    | `getRequiredKeyFields()` | `Mautic\SmsBundle\Form\Type\TwilioKeysType` (Account SID and Auth Token, required while the integration is published) |
    | `appendToForm()` | `Mautic\SmsBundle\Form\Type\TwilioFeatureSettingsType` (Messaging Service SID and frequency fields) |
    | `getAuthenticationType()` | None |
    | `getKeys()` and `getDecryptedApiKeys()` | `getIntegrationConfiguration()->getApiKeys()` on the integration returned by `Mautic\IntegrationsBundle\Helper\IntegrationsHelper::getIntegration('Twilio')` |
    | `getFormSettings()` | None; the settings page is built from `Mautic\SmsBundle\Integration\Support\ConfigSupport` |
    | `makeRequest()` | None; `Mautic\SmsBundle\Integration\Twilio\TwilioTransport` sends messages with the Twilio SDK client |
- The saved Twilio feature settings `messaging_service_sid`, `frequency_number` and `frequency_time` moved under `featureSettings['integration']`; a migration moves existing values. Code that read them from the top level of `Mautic\PluginBundle\Entity\Integration::getFeatureSettings()` should call `Mautic\SmsBundle\Integration\TwilioIntegration::getIntegrationFeatureSettings()` instead.
- The constructor of `Mautic\SmsBundle\Integration\Twilio\Configuration` now takes `Mautic\SmsBundle\Integration\TwilioIntegration` and `Mautic\IntegrationsBundle\Helper\IntegrationsHelper` instead of `Mautic\PluginBundle\Helper\IntegrationHelper`.
- The constructor of `Mautic\IntegrationsBundle\EventListener\ControllerSubscriber` takes two new arguments: a closure that returns `Mautic\PluginBundle\Helper\IntegrationHelper` as the third, and `Mautic\CoreBundle\Security\Permissions\CorePermissions` as the fourth. For a user who may manage plugins, it uses the helper to create the missing integration settings before it opens the IntegrationsBundle settings page.
- The "Push contact to integration" form, campaign and point actions also push to IntegrationsBundle integrations. An integration implements `Mautic\IntegrationsBundle\Integration\Interfaces\PushContactInterface` and offers the `push_lead` feature (`ConfigFormFeaturesInterface::FEATURE_PUSH_LEAD`): `getPushContactConfigFormName()` returns the form type for the action's settings, stored as the action's `config`, and `pushContact()` pushes one contact or throws `Mautic\IntegrationsBundle\Exception\PushContactException`, whose message is reported as the action's error. `Mautic\PluginBundle\EventListener\PushToIntegrationTrait` has a second `#[Required]` method, `autowirePushContactIntegrations(IntegrationsHelper $integrationsHelper)`; a class that uses the trait without autowiring must call it too.
- `MauticPlugin\MauticEmailMarketingBundle\Integration\MailchimpIntegration`, `MauticPlugin\MauticEmailMarketingBundle\Integration\ConstantContactIntegration` and `MauticPlugin\MauticEmailMarketingBundle\Integration\IcontactIntegration` no longer extend the deprecated `Mautic\PluginBundle\Integration\AbstractIntegration`. They extend `Mautic\IntegrationsBundle\Integration\BasicIntegration`, implement `Mautic\IntegrationsBundle\Integration\Interfaces\PushContactInterface`, are no longer `final`, and take their API client, `MauticPlugin\MauticEmailMarketingBundle\Helper\ContactFieldMapper` and the translator as constructor arguments (`MailchimpIntegration` also takes `Mautic\CacheBundle\Cache\CacheProviderInterface`, to cache the merge fields of a list). Their settings page is the IntegrationsBundle one, with config support in `MauticPlugin\MauticEmailMarketingBundle\Integration\Support\MailchimpConfigSupport`, `MauticPlugin\MauticEmailMarketingBundle\Integration\Support\ConstantContactConfigSupport` and `MauticPlugin\MauticEmailMarketingBundle\Integration\Support\IcontactConfigSupport`. `MauticPlugin\MauticEmailMarketingBundle\Form\Type\MailchimpType`, `MauticPlugin\MauticEmailMarketingBundle\Form\Type\ConstantContactType` and `MauticPlugin\MauticEmailMarketingBundle\Form\Type\IcontactType` are now the settings of a push action (they no longer take a `form_area` option, and their constructor arguments changed).
    - Saved push actions keep working: their list, opt-in settings and field mapping are read as they were stored, including mappings saved by the former field matching form.
    - The list and field mapping that the former settings page offered next to the API keys are gone; each push action has its own.
    - Mailchimp connects with an API key. Accounts connected through the former OAuth2 flow keep working with their saved token, but a new OAuth2 connection cannot be made.
    - Constant Contact takes the API key and access token of a V2 application in the settings, instead of the OAuth2 authorization flow. Connections made with the former flow keep their saved token. Constant Contact no longer issues V2 API keys.
    - iContact looks up the account and client folder when its settings do not have them saved, instead of saving them when authorizing.
    - A push that the service rejects with an HTTP error now fails the action with the service's message. Before, Mailchimp error responses in the problem details format counted as a successful push.
- MauticFocusBundle methods declare native parameter types. Passing `null` where it is not allowed, a value PHP cannot coerce to the declared type, or any other type from a file with `declare(strict_types=1)` now throws a `TypeError`; without strict types, scalars are still coerced (for example `'42'` to `42`):
    - `MauticPlugin\MauticFocusBundle\Entity\Focus::setEditor()`, `MauticPlugin\MauticFocusBundle\Entity\Focus::setHtml()` and `MauticPlugin\MauticFocusBundle\Entity\Focus::setHtmlMode()` take `?string`. `MauticPlugin\MauticFocusBundle\Entity\Focus::setCategory()` takes `?Mautic\CategoryBundle\Entity\Category`, and `MauticPlugin\MauticFocusBundle\Entity\Focus::getCategory()` declares that as its return type.
    - `MauticPlugin\MauticFocusBundle\Entity\FocusRepository::findByForm()` takes `int $formId` (it cast the value before).
    - `MauticPlugin\MauticFocusBundle\Entity\FocusRepository::getFocusList()` no longer has the `$currentId` parameter, which it never used; drop the argument.
    - `MauticPlugin\MauticFocusBundle\Entity\StatRepository::getStats()` takes `string $type` and `?\DateTimeInterface $fromDate`.
    - `MauticPlugin\MauticFocusBundle\Helper\TokenHelper::findFocusTokens()` takes `string $content`.
    - `MauticPlugin\MauticFocusBundle\Model\FocusModel::getStats()` takes `?string $unit` and `?string $dateFormat`, and `MauticPlugin\MauticFocusBundle\Model\FocusModel::isLightColor()` takes `string $hex` and `int $level`.
- `MauticPlugin\GrapesJsBuilderBundle\Helper\FileManager::getFullUrl()` declares native parameter types: it takes `string $fileName` and `string $separator`. Passing `null`, a value PHP cannot coerce to `string`, or any other type from a file with `declare(strict_types=1)` now throws a `TypeError`.

- `Mautic\CoreBundle\Model\VariantModelTrait::$inConversion` now has the native `bool` type. A class using the trait that redeclares the property must declare it as `protected bool $inConversion = false;`, otherwise PHP fails with a compile-time error.
- `Mautic\CoreBundle\Command\ModeratedCommand` properties now have native types: `protected string $moderationKey = ''`, `protected string $moderationMode = ''`, `protected ?string $runDirectory = null`, `protected ?float $lockExpiration = null` and `protected ?string $lockFile = null`. A subclass that redeclares any of them must use the same type, otherwise PHP fails with a compile-time error.
- `MauticPlugin\MauticFullContactBundle\Services\FullContact_Base` properties now have native types: `protected string $_baseUri`, `protected string $_version`, `protected string $_resourceUri`, `protected ?string $_webhookUrl = null`, `protected ?string $_webhookId = null`, `protected bool $_webhookJson = false`, `public ?int $response_code = null` and `public ?string $response_json = null`. A subclass that redeclares any of them must use the same type. `FullContact_Base::setWebhookUrl()` now takes `?string $url` and `?string $id = null`; passing a non-string from a file with `declare(strict_types=1)` now throws a `TypeError`.
- `Mautic\LeadBundle\Entity\Lead` contact properties (`$title`, `$firstname`, `$lastname`, `$company`, `$position`, `$email`, `$phone`, `$mobile`, `$address1`, `$address2`, `$city`, `$state`, `$zipcode`, `$country`) are now `?string`, and their getters return `?string`. `Lead::getName()` and `Lead::getSecondaryIdentifier()` return `string`, `Lead::getLeadPhoneNumber()` returns `?string`. A subclass overriding these getters must declare a compatible return type.
- `Mautic\CategoryBundle\Entity\CategoryRepository::getCategoryList()` now types `$search` as `string|array` (a title prefix, or a list of category ids). Passing `null` or an integer now throws a `TypeError`; pass `''` for no search.
- `Mautic\CoreBundle\Model\VariantModelTrait::resetVariants()` now checks for the new `Mautic\CoreBundle\Entity\ResettableVariantsInterface` instead of `method_exists($repo, 'resetVariants')`. A repository that provides `resetVariants()` must implement this interface for variant resetting to run, declaring a compatible signature `resetVariants($relatedIds, string $date): void`. `Mautic\EmailBundle\Entity\EmailRepository::resetVariants()` and `Mautic\PageBundle\Entity\PageRepository::resetVariants()` already implement it and now type the `$date` parameter as `string`. Passing an incompatible value throws a `TypeError`; scalar coercion (e.g. an integer) depends on the caller's `strict_types` mode.
- `Mautic\PluginBundle\Helper\IntegrationHelper::getUserIdentifierField()` now requires its first parameter `$integrationObject` to be a `Mautic\PluginBundle\Integration\AbstractIntegration` (previously untyped), and its return type is now `array`. Callers passing any other type now throw a `TypeError`.
- `Mautic\CoreBundle\Helper\SearchStringHelper::mergeCommands()` now types its first parameter `$filters` as `\stdClass` (previously untyped). Passing any other object now throws a `TypeError`.
- `Mautic\PageBundle\Event\VideoHitEvent::__construct()` now types its `$request` argument as `Symfony\Component\HttpFoundation\Request` (previously untyped), and `getRequest()` returns `Request`. Passing any other value now throws a `TypeError`.
- `Mautic\LeadBundle\Entity\Lead::setUtmTags()` now types its `$utmTags` parameter as `Mautic\LeadBundle\Entity\UtmTag` (previously untyped). Passing any other value now throws a `TypeError`, and a subclass overriding the method must declare a compatible signature.
- `Mautic\FormBundle\Helper\FormFieldHelper::validateFieldValue()` now types its `$f` parameter as `?Mautic\FormBundle\Entity\Field` (previously untyped). Passing any other value now throws a `TypeError`.
- `Mautic\CoreBundle\Model\VariantModelTrait::preVariantSaveEntity()` now types `$entity` as `Mautic\CoreBundle\Entity\VariantEntityInterface&Mautic\CoreBundle\Entity\CommonEntity`. Passing a `VariantEntityInterface` implementation that does not extend `CommonEntity` now throws a `TypeError`.
- Most core event subscribers no longer implement `Symfony\Component\EventDispatcher\EventSubscriberInterface`. Listener methods now carry a `#[AsEventListener]` attribute instead of being declared in `getSubscribedEvents()`, and are registered through service autoconfiguration. Two consequences for plugins:
    - A plugin service that extends an abstract base such as `Mautic\CoreBundle\EventListener\CommonStatsSubscriber` or `Mautic\NotificationBundle\EventListener\CampaignSubscriber` must be an autoconfigured service for its inherited `#[AsEventListener]` methods to register. Services defined with `autoconfigure: true` (the default in Mautic's `config/services.php` loader) get this automatically; a service registered without autoconfiguration no longer receives its events.
    - PHP does not inherit attributes onto an overridden method. A child class that overrides a listener method (e.g. `onStatsFetch()`) loses the `#[AsEventListener]` from the parent, so that override is not registered. Re-add the `#[AsEventListener]` attribute on the overriding method.
    - Execution order at equal priority changes. `RegisterListenersPass` registers `kernel.event_listener` services before `kernel.event_subscriber` ones, and attribute listeners now run in method-declaration order rather than the old `getSubscribedEvents()` array order. A plugin that relied on a core listener running before or after its own at the same priority should set an explicit `priority` on its `#[AsEventListener]`.
- CampaignBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\CampaignBundle\CampaignEvents` string constants. Update any subscriber or listener that keys on one of the converted `CampaignEvents::*` constants (or the raw string name such as `mautic.campaign_on_build`) to key on the event class instead:
- IntegrationsBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\IntegrationsBundle\IntegrationEvents` string constants. Update any subscriber or listener that keys on one of the converted `IntegrationEvents::*` constants to key on the event class instead:
- CoreBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\CoreBundle\CoreEvents` string constants. Update any subscriber or listener that keys on a `CoreEvents::*` constant (or the raw string name such as `mautic.build_menu`) to key on the event class instead:
- `Mautic\LeadBundle\Event\LeadListFilteringEvent` is now dispatched by the event object alone (Symfony 4.3+). Update any subscriber keying on `LeadEvents::LIST_FILTERS_ON_FILTERING` (or the raw string `mautic.list_filters_on_filtering`) to key on `LeadListFilteringEvent::class`.
- `Mautic\UserBundle\Event\AuthenticationContentEvent` is now dispatched by the event object alone (Symfony 4.3+). Update any subscriber keying on `UserEvents::USER_AUTHENTICATION_CONTENT` (or the raw string `mautic.user_authentication_content`) to key on `AuthenticationContentEvent::class`.

    ```diff
     public static function getSubscribedEvents(): array
     {
         return [
    -        CampaignEvents::CAMPAIGN_ON_BUILD => ['onCampaignBuild', 0],
    +        CampaignBuilderEvent::class      => ['onCampaignBuild', 0],
         ];
     }
    ```

    Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, CampaignEvents::CAMPAIGN_ON_BUILD)` becomes `$dispatcher->dispatch($event)`. The `Mautic\CampaignBundle\CampaignEvents` constants for these events have been removed (see the Removed code section); key on the event class.

    Full mapping of old event name to new event class (all in the `Mautic\CampaignBundle\Event` namespace):

    | Old event name | `CampaignEvents` constant | New event class |
    | --- | --- | --- |
    | `mautic.on_campaign_delete` | `CampaignEvents::ON_CAMPAIGN_DELETE` | `DeleteCampaign` |
    | `mautic.campaign_on_build` | `CampaignEvents::CAMPAIGN_ON_BUILD` | `CampaignBuilderEvent` |
    | `mautic.campaign_on_trigger` | `CampaignEvents::CAMPAIGN_ON_TRIGGER` | `CampaignTriggerEvent` |
    | `mautic.campaign_on_event_executed` | `CampaignEvents::ON_EVENT_EXECUTED` | `ExecutedEvent` |
    | `mautic.campaign_on_event_executed_batch` | `CampaignEvents::ON_EVENT_EXECUTED_BATCH` | `ExecutedBatchEvent` |
    | `mautic.campaign_on_event_failed` | `CampaignEvents::ON_EVENT_FAILED` | `FailedEvent` |
    | `mautic.campaign_on_event_scheduled` | `CampaignEvents::ON_EVENT_SCHEDULED` | `ScheduledEvent` |
    | `mautic.campaign_on_event_scheduled_batch` | `CampaignEvents::ON_EVENT_SCHEDULED_BATCH` | `ScheduledBatchEvent` |
    | `mautic.campaign_on_event_decision_evaluation_results` | `CampaignEvents::ON_EVENT_DECISION_EVALUATION_RESULTS` | `DecisionResultsEvent` |
    | `mautic.campaign_failure_notify` | `CampaignEvents::ON_CAMPAIGN_FAILURE_NOTIFY` | `NotifyOfFailureEvent` |
    | `mautic.campaign_unpublish_notify` | `CampaignEvents::ON_CAMPAIGN_UNPUBLISH_NOTIFY` | `NotifyOfUnpublishEvent` |
    -        IntegrationEvents::INTEGRATION_COLLECT_INTERNAL_OBJECTS => ['collectInternalObjects', 0],
    +        InternalObjectEvent::class => ['collectInternalObjects', 0],
    -        CoreEvents::BUILD_MENU => ['onBuildMenu', 9999],
    +        MenuEvent::class => ['onBuildMenu', 9999],
         ];
     }
    ```

    Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, IntegrationEvents::INTEGRATION_COLLECT_INTERNAL_OBJECTS)` becomes `$dispatcher->dispatch($event)`. The `Mautic\IntegrationsBundle\IntegrationEvents` constants are kept for backwards compatibility but are no longer used internally for the events below.

    Full mapping of the converted constants to their event class (all in the `Mautic\IntegrationsBundle\Event` namespace):

    | `IntegrationEvents` constant | New event class |
    | --- | --- |
    | `IntegrationEvents::INTEGRATION_POST_EXECUTE` | `SyncEvent` |
    | `IntegrationEvents::INTEGRATION_CONFIG_FORM_LOAD` | `FormLoadEvent` |
    | `IntegrationEvents::INTEGRATION_CONFIG_ON_GENERATE_AUTH_URL` | `ConfigAuthUrlEvent` |
    | `IntegrationEvents::INTEGRATION_API_KEYS_BEFORE_SAVE` | `KeysSaveEvent` |
    | `IntegrationEvents::INTEGRATION_KEYS_BEFORE_ENCRYPTION` | `KeysEncryptionEvent` |
    | `IntegrationEvents::INTEGRATION_KEYS_AFTER_DECRYPTION` | `KeysDecryptionEvent` |
    | `IntegrationEvents::INTEGRATION_MAUTIC_SYNC_FIELDS_LOAD` | `MauticSyncFieldsLoadEvent` |
    | `IntegrationEvents::INTEGRATION_COLLECT_INTERNAL_OBJECTS` | `InternalObjectEvent` |
    | `IntegrationEvents::INTEGRATION_CREATE_INTERNAL_OBJECTS` | `InternalObjectCreateEvent` |
    | `IntegrationEvents::INTEGRATION_UPDATE_INTERNAL_OBJECTS` | `InternalObjectUpdateEvent` |
    | `IntegrationEvents::INTEGRATION_FIND_INTERNAL_RECORD` | `InternalObjectFindByIdEvent` |
    | `IntegrationEvents::INTEGRATION_BUILD_INTERNAL_OBJECT_ROUTE` | `InternalObjectRouteEvent` |
    | `IntegrationEvents::INTEGRATION_OBJECT_TOKEN_EVENT` | `MappedIntegrationObjectTokenEvent` |
    | `IntegrationEvents::INTEGRATION_FIND_INTERNAL_RECORDS` | `InternalObjectFindEvent` |
    | `IntegrationEvents::INTEGRATION_FIND_OWNER_IDS` | `InternalObjectOwnerEvent` |
    Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, CoreEvents::BUILD_MENU)` becomes `$dispatcher->dispatch($event)`. The `Mautic\CoreBundle\CoreEvents` constants are kept for backwards compatibility but are no longer used internally. Note that listeners for the icon event (`Mautic\CoreBundle\Event\IconEvent`) must now be keyed on `IconEvent::class`, as that event was already dispatched by object.

    Full mapping of old event name to new event class (all in the `Mautic\CoreBundle\Event` namespace):

    | Old event name | `CoreEvents` constant | New event class |
    | --- | --- | --- |
    | `mautic.build_menu` | `CoreEvents::BUILD_MENU` | `MenuEvent` |
    | `mautic.build_route` | `CoreEvents::BUILD_ROUTE` | `RouteEvent` |
    | `mautic.global_search` | `CoreEvents::GLOBAL_SEARCH` | `GlobalSearchEvent` |
    | `mautic.list_stats` | `CoreEvents::LIST_STATS` | `StatsEvent` |
    | `mautic.build_command_list` | `CoreEvents::BUILD_COMMAND_LIST` | `CommandListEvent` |
    | `mautic.on_fetch_icons` | `CoreEvents::FETCH_ICONS` | `IconEvent` |
    | `mautic.build_embeddable_js` | `CoreEvents::BUILD_MAUTIC_JS` | `BuildJsEvent` |
    | `mautic.maintenance_cleanup_data` | `CoreEvents::MAINTENANCE_CLEANUP_DATA` | `MaintenanceEvent` |
    | `mautic.view_inject_custom_buttons` | `CoreEvents::VIEW_INJECT_CUSTOM_BUTTONS` | `CustomButtonEvent` |
    | `mautic.view_inject_custom_content` | `CoreEvents::VIEW_INJECT_CUSTOM_CONTENT` | `CustomContentEvent` |
    | `mautic.view_inject_custom_template` | `CoreEvents::VIEW_INJECT_CUSTOM_TEMPLATE` | `CustomTemplateEvent` |
    | `mautic.view_inject_custom_assets` | `CoreEvents::VIEW_INJECT_CUSTOM_ASSETS` | `CustomAssetsEvent` |
    | `mautic.on_generated_columns_build` | `CoreEvents::ON_GENERATED_COLUMNS_BUILD` | `GeneratedColumnsEvent` |

- PluginBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\PluginBundle\PluginEvents` string constants. Update any subscriber or listener that keys on one of the converted `PluginEvents::*` constants to key on the event class instead:

    ```diff
     public static function getSubscribedEvents(): array
     {
         return [
    -        PluginEvents::ON_PLUGIN_INSTALL => ['onInstall', 0],
    +        PluginInstallEvent::class => ['onInstall', 0],
         ];
     }
    ```

- AssetBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\AssetBundle\AssetEvents` string constants. This covers `ASSET_ON_LOAD` (`AssetLoadEvent`) and `ASSET_ON_REMOTE_BROWSE` (`RemoteAssetBrowseEvent`). The CRUD group `ASSET_PRE_SAVE`, `ASSET_POST_SAVE`, `ASSET_PRE_DELETE` and `ASSET_POST_DELETE` now dispatches the generic `Mautic\CoreBundle\Event` events `EntityPreSave`, `EntityPostSave`, `EntityPreDelete` and `EntityPostDelete` (check `instanceof Asset`); `AssetEvent` was removed. The dead `ASSET_ON_UPLOAD` constant (never dispatched or listened to) has been removed. Update any subscriber or listener that keys on a converted constant to key on the event class instead:

    ```diff
     public static function getSubscribedEvents(): array
     {
         return [
    -        AssetEvents::ASSET_ON_LOAD => ['onAssetDownload', 0],
    +        AssetLoadEvent::class => ['onAssetDownload', 0],
         ];
     }
    ```

    Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, PluginEvents::ON_PLUGIN_INSTALL)` becomes `$dispatcher->dispatch($event)`. The `Mautic\PluginBundle\PluginEvents` constants are kept for backwards compatibility but are no longer used internally for the events below. Constants that share an event class (the `PLUGIN_ON_INTEGRATION_KEYS_ENCRYPT` / `_KEYS_DECRYPT` / `_KEYS_MERGE` group) are unchanged. The unused `PLUGIN_ON_INTEGRATION_REQUEST` constant has been removed (see the Removed code section).

    Full mapping of the converted constants to their event class (all in the `Mautic\PluginBundle\Event` namespace):

    | `PluginEvents` constant | New event class |
    | --- | --- |
    | `PluginEvents::PLUGIN_ON_INTEGRATION_CONFIG_SAVE` | `PluginIntegrationEvent` |
    | `PluginEvents::PLUGIN_ON_INTEGRATION_AUTH_REDIRECT` | `PluginIntegrationAuthRedirectEvent` |
    | `PluginEvents::PLUGIN_ON_INTEGRATION_GET_AUTH_CALLBACK_URL` | `PluginIntegrationAuthCallbackUrlEvent` |
    | `PluginEvents::PLUGIN_ON_INTEGRATION_FORM_DISPLAY` | `PluginIntegrationFormDisplayEvent` |
    | `PluginEvents::PLUGIN_ON_INTEGRATION_FORM_BUILD` | `PluginIntegrationFormBuildEvent` |
    | `PluginEvents::ON_PLUGIN_UPDATE` | `PluginUpdateEvent` |
    | `PluginEvents::ON_PLUGIN_INSTALL` | `PluginInstallEvent` |
    | `PluginEvents::PLUGIN_IS_PUBLISHED_STATE_CHANGING` | `PluginIsPublishedEvent` |

- ChannelBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\ChannelBundle\ChannelEvents` string constants. Update any subscriber or listener that keys on one of the converted `ChannelEvents::*` constants to key on the event class instead:

    ```diff
     public static function getSubscribedEvents(): array
     {
         return [
    -        ChannelEvents::ADD_CHANNEL => ['onAddChannel', 0],
    +        ChannelEvent::class => ['onAddChannel', 0],
         ];
     }
    ```

    Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, ChannelEvents::CHANNEL_BROADCAST)` becomes `$dispatcher->dispatch($event)`. The unused `Mautic\ChannelBundle\ChannelEvents` constants for the events below have been removed (see the Removed code section). `ON_CAMPAIGN_BATCH_ACTION`, which shares `Mautic\CampaignBundle\Event\PendingEvent` across bundles, is unchanged. The `MESSAGE_PRE_SAVE` / `MESSAGE_POST_SAVE` / `MESSAGE_PRE_DELETE` / `MESSAGE_POST_DELETE` constants were removed in favor of the generic entity lifecycle events (see the Removed code section).

    Full mapping of the converted constants to their event class (all in the `Mautic\ChannelBundle\Event` namespace):

    | `ChannelEvents` constant | New event class |
    | --- | --- |
    | `ChannelEvents::ADD_CHANNEL` | `ChannelEvent` |
    | `ChannelEvents::CHANNEL_BROADCAST` | `ChannelBroadcastEvent` |
    | `ChannelEvents::PROCESS_MESSAGE_QUEUE` | `MessageQueueProcessEvent` |
    | `ChannelEvents::PROCESS_MESSAGE_QUEUE_BATCH` | `MessageQueueBatchProcessEvent` |
- DynamicContentBundle's `ON_CONTACTS_FILTER_EVALUATE` event is now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\DynamicContentBundle\DynamicContentEvents::ON_CONTACTS_FILTER_EVALUATE` string constant. Update any subscriber or listener that keys on that constant to key on `Mautic\DynamicContentBundle\Event\ContactFiltersEvaluateEvent::class` instead, e.g. `$dispatcher->dispatch($event, DynamicContentEvents::ON_CONTACTS_FILTER_EVALUATE)` becomes `$dispatcher->dispatch($event)`. The `ON_CONTACTS_FILTER_EVALUATE` constant has been removed (see the Removed code section), together with the unused `CATEGORY_PRE_SAVE` / `CATEGORY_POST_SAVE` / `CATEGORY_PRE_DELETE` / `CATEGORY_POST_DELETE` constants. The `DynamicContentEvent` CRUD constants (`PRE_SAVE` / `POST_SAVE` / `PRE_DELETE` / `POST_DELETE`) were removed in favor of the generic entity lifecycle events (see the Removed code section).
- WebhookBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\WebhookBundle\WebhookEvents` string constants. Update any subscriber or listener that keys on one of the converted `WebhookEvents::*` constants to key on the event class instead:
- PageBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\PageBundle\PageEvents` string constants. Update any subscriber or listener that keys on one of the converted `PageEvents::*` constants (or the raw string name such as `mautic.page_on_hit`) to key on the event class instead:

    ```diff
     public static function getSubscribedEvents(): array
     {
         return [
    -        WebhookEvents::WEBHOOK_ON_BUILD => ['onWebhookBuild', 0],
    +        WebhookBuilderEvent::class => ['onWebhookBuild', 0],
         ];
     }
    ```

    Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, WebhookEvents::WEBHOOK_ON_BUILD)` becomes `$dispatcher->dispatch($event)`. The unused `Mautic\WebhookBundle\WebhookEvents` constants for the events below have been removed (see the Removed code section).

    | `WebhookEvents` constant | New event class (in `Mautic\WebhookBundle\Event`) |
    | --- | --- |
    | `WebhookEvents::WEBHOOK_ON_BUILD` | `WebhookBuilderEvent` |
    | `WebhookEvents::WEBHOOK_QUEUE_ON_ADD` | `WebhookQueueEvent` |
    | `WebhookEvents::WEBHOOK_ON_REQUEST` | `WebhookRequestEvent` |

    -        PageEvents::PAGE_ON_DISPLAY => ['onPageDisplay', 0],
    +        PageDisplayEvent::class => ['onPageDisplay', 0],
         ];
     }
    ```

    Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, PageEvents::PAGE_ON_DISPLAY)` becomes `$dispatcher->dispatch($event)`. The unused `Mautic\PageBundle\PageEvents` constants for the events below have been removed (see the Removed code section). Constants that share an event class stay as string constants: the `DetermineWinnerEvent` pair (`ON_DETERMINE_BOUNCE_RATE_WINNER`, `ON_DETERMINE_DWELL_TIME_WINNER`) are unchanged, as are the campaign constants (`ON_CAMPAIGN_TRIGGER_DECISION`, `ON_CAMPAIGN_BATCH_ACTION`) whose events are shared across bundles.

    Full mapping of the converted constants to their event class (all in the `Mautic\PageBundle\Event` namespace):

    | `PageEvents` constant | New event class |
    | --- | --- |
    | `PageEvents::VIDEO_ON_HIT` | `VideoHitEvent` |
    | `PageEvents::PAGE_ON_HIT` | `PageHitEvent` |
    | `PageEvents::PAGE_ON_DISPLAY` | `PageDisplayEvent` |
    | `PageEvents::REDIRECT_DO_NOT_TRACK` | `UntrackableUrlsEvent` |
    | `PageEvents::ON_REDIRECT_GENERATE` | `RedirectGenerationEvent` |
    | `PageEvents::ON_CONTACT_TRACKED` | `TrackingEvent` |
- The `Mautic\NotificationBundle\Event\NotificationSendEvent` (`NotificationEvents::NOTIFICATION_ON_SEND`) is now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `mautic.notification_on_send` string constant. Update any listener that keys on `NotificationEvents::NOTIFICATION_ON_SEND` to key on `NotificationSendEvent::class` instead. The constant has been removed (see the Removed code section). The `NotificationEvent` CRUD events (`NOTIFICATION_PRE_SAVE` / `POST_SAVE` / `PRE_DELETE` / `POST_DELETE`) share one event object and are still dispatched under their string names.
- DashboardBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\DashboardBundle\DashboardEvents` string constants. Update any subscriber or listener that keys on one of the converted `DashboardEvents::*` constants to key on the event class instead:
- ReportBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\ReportBundle\ReportEvents` string constants. Update any subscriber or listener that keys on one of the converted `ReportEvents::*` constants to key on the event class instead:

    ```diff
     public static function getSubscribedEvents(): array
     {
         return [
    -        DashboardEvents::DASHBOARD_ON_MODULE_LIST_GENERATE => ['onWidgetListGenerate', 0],
    +        WidgetTypeListEvent::class => ['onWidgetListGenerate', 0],
         ];
     }
    ```

    Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, DashboardEvents::DASHBOARD_ON_MODULE_LIST_GENERATE)` becomes `$dispatcher->dispatch($event)`. The `Mautic\DashboardBundle\DashboardEvents` constants are kept for backwards compatibility but are no longer used internally for the events below. The `DASHBOARD_ON_MODULE_DETAIL_GENERATE` / `DASHBOARD_ON_MODULE_DETAIL_PRE_LOAD` pair share the `WidgetDetailEvent` class and are unchanged.

    Full mapping of the converted constants to their event class (all in the `Mautic\DashboardBundle\Event` namespace):

    | `DashboardEvents` constant | New event class |
    | --- | --- |
    | `DashboardEvents::DASHBOARD_ON_MODULE_LIST_GENERATE` | `WidgetTypeListEvent` |
    | `DashboardEvents::DASHBOARD_ON_MODULE_FORM_GENERATE` | `WidgetFormEvent` |
- StageBundle now dispatches its stage-builder event by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\StageBundle\StageEvents::STAGE_ON_BUILD` string constant. Update any subscriber or listener that keys on `StageEvents::STAGE_ON_BUILD` (or the raw string `mautic.stage_on_build`) to key on `Mautic\StageBundle\Event\StageBuilderEvent::class` instead, and drop the redundant second argument when dispatching, e.g. `$dispatcher->dispatch($event, StageEvents::STAGE_ON_BUILD)` becomes `$dispatcher->dispatch($event)`. The `STAGE_ON_BUILD` and `STAGE_ON_ACTION` constants have been removed (see the Removed code section), and `ON_CAMPAIGN_BATCH_ACTION` (a `PendingEvent`) is unchanged. The `STAGE_PRE_SAVE` / `STAGE_POST_SAVE` / `STAGE_PRE_DELETE` / `STAGE_POST_DELETE` constants were removed in favor of the generic entity lifecycle events (see the Removed code section).
- SmsBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\SmsBundle\SmsEvents` string constants. Update any subscriber or listener that keys on one of the converted `SmsEvents::*` constants to key on the event class instead:

    ```diff
     public static function getSubscribedEvents(): array
     {
         return [
    -        SmsEvents::DNC_FILTER_CONTACTS_ON_SEND => ['dncFilter', 0],
    +        DncEvent::class => ['dncFilter', 0],
         ];
     }
    ```

    Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, SmsEvents::SMS_ON_SEND)` becomes `$dispatcher->dispatch($event)`. The remaining `Mautic\SmsBundle\SmsEvents` constants are kept for backwards compatibility. The `SMS_PRE_SAVE`, `SMS_POST_SAVE`, `SMS_PRE_DELETE`, `SMS_POST_DELETE` and `ON_REPLY` constants are removed (see the `SmsEvents` table above); the lifecycle group now dispatches the generic `Mautic\CoreBundle\Event` entity events (check `instanceof Sms`). `ON_CAMPAIGN_REPLY` stays unchanged. The webhook-type identifiers `TOKEN_REPLACEMENT` (shared `CoreBundle` event) and the campaign trigger constants also stay as strings.

    Full mapping of the converted constants to their event class (all in the `Mautic\SmsBundle\Event` namespace):

    | `SmsEvents` constant | New event class |
    | --- | --- |
    | `SmsEvents::SMS_ON_SEND` | `SmsSendEvent` |
    | `SmsEvents::ON_SMS_TOKENS_BUILD` | `TokensBuildEvent` |
    | `SmsEvents::DNC_FILTER_CONTACTS_ON_SEND` | `DncEvent` |
    | `SmsEvents::QUEUE_FILTER_CONTACTS_ON_SEND` | `QueueEvent` |
    | `SmsEvents::FILTER_CONTACTS_ON_SEND` | `FilterEvent` |
    -        ReportEvents::REPORT_ON_BUILD => ['onReportBuilder', 0],
    +        ReportBuilderEvent::class => ['onReportBuilder', 0],
         ];
     }
    ```

    Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, ReportEvents::REPORT_ON_BUILD)` becomes `$dispatcher->dispatch($event)`. The `Mautic\ReportBundle\ReportEvents` class and its constants have been removed (see the Removed code section). The `REPORT_PRE_SAVE` / `REPORT_POST_SAVE` / `REPORT_PRE_DELETE` / `REPORT_POST_DELETE` constants were removed in favor of the generic entity lifecycle events (see the Removed code section).

    Full mapping of the converted constants to their event class (all in the `Mautic\ReportBundle\Event` namespace):

    | `ReportEvents` constant | New event class |
    | --- | --- |
    | `ReportEvents::REPORT_ON_BUILD` | `ReportBuilderEvent` |
    | `ReportEvents::REPORT_ON_GENERATE` | `ReportGeneratorEvent` |
    | `ReportEvents::REPORT_QUERY_PRE_EXECUTE` | `ReportQueryEvent` |
    | `ReportEvents::REPORT_ON_DISPLAY` | `ReportDataEvent` |
    | `ReportEvents::REPORT_ON_GRAPH_GENERATE` | `ReportGraphEvent` |
    | `ReportEvents::REPORT_SCHEDULE_SEND` | `ReportScheduleSendEvent` |
    | `ReportEvents::REPORT_ON_COLUMN_COLLECT` | `ColumnCollectEvent` |
    | `ReportEvents::REPORT_PERMANENT_FILE_CREATED` | `PermanentReportFileCreatedEvent` |

- Several more bundles now dispatch their convertible events by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the bundle's `*Events` string constants. The constants are kept for backwards compatibility but are no longer used internally for the events below, except `PointGroupEvents::SCORE_CHANGE` and `CategoryEvents::CATEGORY_ON_BUNDLE_LIST_BUILD`, which were removed together with their `*Events` classes, and `PointEvents::POINT_ON_ACTION`, which was removed as unused (see the Removed code section). Update any subscriber or listener that keys on a converted constant to key on the event class instead. Constants whose event object is shared across several names (pre-post groups) or whose events cross bundle boundaries stay as string constants and are unchanged. The `pre_save` / `post_save` / `pre_delete` / `post_delete` CRUD constants of the bundles migrated to the generic entity lifecycle events are the exception: they were removed (see the Removed code section). Each new event class lives in its bundle's `Event` namespace.

    | Bundle | `*Events` constant | New event class |
    | --- | --- | --- |
    | EmailBundle | `EmailEvents::EMAIL_ON_OPEN` | `EmailOpenEvent` |
    | EmailBundle | `EmailEvents::EMAIL_ON_REPLY` | `EmailReplyEvent` |
    | EmailBundle | `EmailEvents::ON_TRANSPORT_WEBHOOK` | `TransportWebhookEvent` |
    | EmailBundle | `EmailEvents::ON_EMAIL_VALIDATION` | `EmailValidationEvent` |
    | EmailBundle | `EmailEvents::MONITORED_EMAIL_CONFIG` | `MonitoredEmailEvent` |
    | PointBundle | `PointEvents::POINT_ON_ACTION` | `PointActionEvent` |
    | PointBundle | `PointGroupEvents::SCORE_CHANGE` | `GroupScoreChangeEvent` |
    | UserBundle | `UserEvents::USER_LOGOUT` | `LogoutEvent` |
    | UserBundle | `UserEvents::USER_PASSWORD_STRENGTH_VALIDATION` | `PasswordStrengthValidateEvent` |
    | ApiBundle | `ApiEvents::API_PLATFORM_PERMISSION_CONTEXT` | `ApiPlatformPermissionContextEvent` |
    | CategoryBundle | `CategoryEvents::CATEGORY_ON_BUNDLE_LIST_BUILD` | `CategoryTypesEvent` |
- LeadBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\LeadBundle\LeadEvents` string constants. Update any subscriber or listener that keys on one of the converted `LeadEvents::*` constants to key on the event class instead:

    ```diff
     public static function getSubscribedEvents(): array
     {
         return [
    -        LeadEvents::LEAD_BUILD_SEARCH_COMMANDS => ['onBuildSearchCommands', 0],
    +        LeadBuildSearchEvent::class => ['onBuildSearchCommands', 0],
         ];
     }
    ```

    Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, LeadEvents::LEAD_BUILD_SEARCH_COMMANDS)` becomes `$dispatcher->dispatch($event)`. The unused `Mautic\LeadBundle\LeadEvents` constants for the events below have been removed (see the Removed code section).

    Full mapping of the converted constants to their event class (in `Mautic\LeadBundle\Event`, except the `LEAD_FIELD_PRE_*_COLUMN*` events which live in `Mautic\LeadBundle\Field\Event`):

    | `LeadEvents` constant | New event class |
    | --- | --- |
    | `LeadEvents::LEAD_UTMTAGS_ADD` | `LeadUtmTagsEvent` |
    | `LeadEvents::LEAD_CATEGORY_CHANGE` | `CategoryChangeEvent` |
    | `LeadEvents::CHANNEL_SUBSCRIPTION_CHANGED` | `ChannelSubscriptionChange` |
    | `LeadEvents::LEAD_BUILD_SEARCH_COMMANDS` | `LeadBuildSearchEvent` |
    | `LeadEvents::COMPANY_BUILD_SEARCH_COMMANDS` | `CompanyBuildSearchEvent` |
    | `LeadEvents::ADJUST_FILTER_FORM_TYPE_FOR_FIELD` | `FormAdjustmentEvent` |
    | `LeadEvents::COLLECT_OPERATORS_FOR_FIELD_TYPE` | `TypeOperatorsEvent` |
    | `LeadEvents::COLLECT_OPERATORS_FOR_FIELD` | `FieldOperatorsEvent` |
    | `LeadEvents::COLLECT_FILTER_CHOICES_FOR_LIST_FIELD_TYPE` | `ListFieldChoicesEvent` |
    | `LeadEvents::SEGMENT_ON_DECORATOR_DELEGATE` | `LeadListFiltersDecoratorDelegateEvent` |
    | `LeadEvents::LIST_FILTERS_MERGE` | `LeadListMergeFiltersEvent` |
    | `LeadEvents::LIST_FILTERS_OPERATORS_ON_GENERATE` | `LeadListFiltersOperatorsEvent` |
    | `LeadEvents::LIST_FILTERS_OPERATOR_QUERYBUILDER_ON_GENERATE` | `SegmentOperatorQueryBuilderEvent` |
    | `LeadEvents::LIST_FILTERS_QUERYBUILDER_GENERATED` | `LeadListQueryBuilderGeneratedEvent` |
    | `LeadEvents::IMPORT_ON_INITIALIZE` | `ImportInitEvent` |
    | `LeadEvents::IMPORT_ON_FIELD_MAPPING` | `ImportMappingEvent` |
    | `LeadEvents::IMPORT_ON_PROCESS` | `ImportProcessEvent` |
    | `LeadEvents::IMPORT_ON_VALIDATE` | `ImportValidateEvent` |
    | `LeadEvents::LEAD_FIELD_PRE_ADD_COLUMN` | `Field\Event\AddColumnEvent` |
    | `LeadEvents::LEAD_FIELD_PRE_ADD_COLUMN_BACKGROUND_JOB` | `Field\Event\AddColumnBackgroundEvent` |
    | `LeadEvents::LEAD_FIELD_PRE_UPDATE_COLUMN` | `Field\Event\UpdateColumnEvent` |
    | `LeadEvents::LEAD_FIELD_PRE_UPDATE_COLUMN_BACKGROUND_JOB` | `Field\Event\UpdateColumnBackgroundEvent` |
    | `LeadEvents::LEAD_FIELD_PRE_DELETE_COLUMN` | `Field\Event\DeleteColumnEvent` |
    | `LeadEvents::LEAD_FIELD_PRE_DELETE_COLUMN_BACKGROUND_JOB` | `Field\Event\DeleteColumnBackgroundEvent` |

    `LeadEvents::CHANNEL_SUBSCRIPTION_CHANGED` is still used as the webhook type identifier (its string value) in `WebhookSubscriber`, so the constant remains referenced there even though the event is dispatched and subscribed by class.

    For save, delete and other events previously dispatched under several names, use the `LeadEvents` migration table above. Constants retained as webhook identifiers are listed separately.

- FormBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `Mautic\FormBundle\FormEvents` string constants. Update any subscriber or listener that keys on one of the converted `FormEvents::*` constants to key on the event class instead:

    ```diff
     public static function getSubscribedEvents(): array
     {
         return [
    -        FormEvents::FORM_ON_BUILD => ['onFormBuilder', 0],
    +        FormBuilderEvent::class   => ['onFormBuilder', 0],
         ];
     }
    ```

    Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, FormEvents::FORM_ON_BUILD)` becomes `$dispatcher->dispatch($event)`. The unused `Mautic\FormBundle\FormEvents` constants for the events below have been removed (see the Removed code section).

    Full mapping of the converted constants to their event class (all in the `Mautic\FormBundle\Event` namespace):

    | `FormEvents` constant | New event class |
    | --- | --- |
    | `FormEvents::FORM_ON_SUBMIT` | `SubmissionEvent` |
    | `FormEvents::FORM_ON_BUILD` | `FormBuilderEvent` |
    | `FormEvents::ON_OBJECT_COLLECT` | `ObjectCollectEvent` |
    | `FormEvents::ON_FIELD_COLLECT` | `FieldCollectEvent` |

    `FormEvents::FORM_ON_SUBMIT` is still used as the webhook type identifier (its string value) in `WebhookSubscriber`, so the constant remains referenced there even though the event is dispatched and subscribed by class. Constants that share an event object across several names (`ON_EXECUTE_SUBMIT_ACTION`, `ON_FORM_VALIDATE`, and the campaign action/condition constants whose generic event classes are shared across bundles) are unchanged.

- MauticFocusBundle events are now dispatched by the event object alone, so the event name is the event class (Symfony 4.3+) instead of the `MauticPlugin\MauticFocusBundle\FocusEvents` string constant. The `FOCUS_ON_VIEW` event now dispatches and is subscribed by `MauticPlugin\MauticFocusBundle\Event\FocusViewEvent`; update any listener keyed on `FocusEvents::FOCUS_ON_VIEW` to key on `FocusViewEvent::class`. Dispatching drops the redundant second argument, e.g. `$dispatcher->dispatch($event, FocusEvents::FOCUS_ON_VIEW)` becomes `$dispatcher->dispatch($event)`. The `FocusEvents::FOCUS_ON_VIEW` constant has been removed (see the Removed code section). Note `MauticPlugin\MauticFocusBundle\FocusEventTypes::FOCUS_ON_VIEW` is a separate stat-type identifier and is unchanged.

- `Mautic\CoreBundle\Factory\ModelFactory` now builds its service locator from a `defaultIndexMethod` on the `mautic.model` tag, replacing the removed `Mautic\CoreBundle\DependencyInjection\Compiler\ModelPass`. Every model (a service implementing `Mautic\CoreBundle\Model\MauticModelInterface`) declares its `ModelFactory::getModel()` lookup key via a static `getName()` method:

    ```php
    public static function getName(): string
    {
        return 'lead.lead';
    }
    ```

    A custom model without `getName()` is still registered in the locator, but only under its fully-qualified class name; add the method so `$modelFactory->getModel('yourbundle.yourmodel')` can resolve it. `ModelFactory::getModel()` now resolves keys solely through this method and no longer accepts a fully-qualified class name.

- `Mautic\CoreBundle\Security\Permissions\AbstractPermissions::definePermissions()` was removed. Define the permissions in the constructor instead:

    ```diff
    -public function definePermissions(): void
    +public function __construct()
     {
         $this->addStandardPermissions('categories');
     }
    ```

    Permission classes that already define their permissions in the constructor need no change.

- The resolved Mautic parameters are injected into `AbstractPermissions` by the autowired `setCoreParametersHelper()` method, so `$this->params` is available in every method except the constructor. The `array $params` constructor argument is deprecated and defaults to an empty array; drop it from your permission class:

    ```diff
    -public function __construct(array $params)
    +public function __construct()
     {
    -    parent::__construct($params);
    -
         $this->addStandardPermissions('categories');
     }
    ```

- All permission classes are now registered as services and tagged with `mautic.permissions`, instead of being instantiated on the fly by `Mautic\CoreBundle\Security\Permissions\CorePermissions`. A permission class that is not registered as a service is still instantiated on the fly. Register it in the bundle's `Config/services.php` to have it managed by the container and to autowire other services into it; the `mautic.permissions` tag is added automatically to every `AbstractPermissions` child registered with autoconfiguration enabled:

    ```php
    $services->set(MauticPlugin\AcmeBundle\Security\Permissions\AcmePermissions::class);
    ```

- The query-builder and filter parameters of `Mautic\CoreBundle\Entity\CommonRepository` methods now carry native type declarations instead of docblock-only types: the query builder is `Doctrine\ORM\QueryBuilder|Doctrine\DBAL\Query\QueryBuilder` and the search filter is `\stdClass`. Repositories that extend `CommonRepository` and override these methods (most commonly `addCatchAllWhereClause()` and `addSearchCommandWhereClause()`) must keep their overrides compatible — either drop the parameter types entirely or match the parent exactly. Callers that pass a filter which is not a `\stdClass` will now hit a `TypeError`.

    ```diff
    -    protected function addCatchAllWhereClause($qb, $filter): array
    +    protected function addCatchAllWhereClause(\Doctrine\ORM\QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $qb, \stdClass $filter): array

    -    protected function addSearchCommandWhereClause($q, $filter): array
    +    protected function addSearchCommandWhereClause(\Doctrine\ORM\QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $queryBuilder, \stdClass $filter): array
    ```

- `Mautic\CoreBundle\Entity\CommonRepository::getIdsExpr()` return type was narrowed from `mixed` to `Doctrine\ORM\Query\Expr\Func|string|false`. Overrides must return a compatible type.
- Single-parameter public methods on `*Model` classes now carry native parameter types instead of docblock-only types. This matters if you extend a model - most notably `Mautic\CoreBundle\Model\AbstractCommonModel` or `Mautic\CoreBundle\Model\FormModel` - and override one of the methods below: the override must stay compatible with the parent, so either drop the parameter type or use the parent's type (or a wider one). Callers that pass a value of another type, e.g. `null` to `deleteEntity()` or a non-numeric string to an `int` parameter, now hit a `TypeError`. A new PHPStan rule (`mautic.modelMethodSingleParamMustHaveType`) enforces the type on new model methods.

    Base classes:

    ```diff
     # Mautic\CoreBundle\Model\AbstractCommonModel
    -    public function encodeArrayForUrl($array)
    +    public function encodeArrayForUrl(array $array)

     # Mautic\CoreBundle\Model\FormModel
    -    public function lockEntity($entity): void
    +    public function lockEntity(object $entity): void
    -    public function isLocked($entity): bool
    +    public function isLocked(object $entity): bool
    -    public function isNewEntity($entity): bool
    +    public function isNewEntity(object $entity): bool
    -    public function saveEntity($entity, bool $unlock = true): void
    +    public function saveEntity(object $entity, bool $unlock = true): void
    -    public function saveAndDetachEntity($entity, bool $unlock = true): void
    +    public function saveAndDetachEntity(object $entity, bool $unlock = true): void
    -    public function togglePublishStatus($entity): bool
    +    public function togglePublishStatus(object $entity): bool
    -    public function deleteEntity($entity): void
    +    public function deleteEntity(object $entity): void
    -    public function deleteEntities($ids): array
    +    public function deleteEntities(array $ids): array
    ```

    The `saveEntity()` overrides in `AssetModel`, `CategoryModel`, `MessageModel`, `DashboardModel`, `DynamicContentModel`, `EmailModel`, `Form\FormModel`, `CompanyModel`, `Lead\FieldModel`, `LeadModel`, `ListModel`, `NotificationModel`, `PageModel`, `TriggerModel`, `SmsModel`, `RoleModel`, `UserModel`, `WebhookModel`, `FocusModel` and `MonitoringModel` use the `object` type too.

    The `deleteEntity()` / `deleteEntities()` overrides in `CampaignModel`, `EmailModel`, `Form\FormModel`, `SubmissionModel`, `CompanyModel`, `Lead\FieldModel`, `LeadModel`, `ListModel`, `PageModel` and `RoleModel` use the same `object` / `array` types (the concrete entity stays in the `@param` docblock). Other typed methods per model:

    | Model | Method | New parameter type |
    | --- | --- | --- |
    | `ApiBundle\Model\ClientModel` | `revokeAccess()` | `object` |
    | `CampaignBundle\Model\CampaignModel` | `getLeadSources()` | `Campaign\|int\|string` |
    | `CampaignBundle\Model\CampaignModel` | `getCampaignsByForm()` | `Form\|int` |
    | `CampaignBundle\Model\CampaignModel` | `getCampaignIdsWithDependenciesOnSegment()` | `int` |
    | `CampaignBundle\Model\CampaignModel` | `rebuildCampaignLeads()` | `int` (`$limit`), `int` (`$maxLeads`, was `bool`; pass `0` instead of `false`) |
    | `ChannelBundle\Model\MessageModel` | `getMessageChannels()`, `getChannelMessageByChannelId()` | `int` |
    | `ChannelBundle\Model\MessageQueueModel` | `processMessageQueue()` | `array\|MessageQueue` |
    | `ConfigBundle\Model\SysinfoModel` | `getLogTail()` | `int` |
    | `CoreBundle\Model\NotificationModel` | `setDisableUpdates()` | `bool` |
    | `DashboardBundle\Model\DashboardModel` | `toArray()`, `saveSnapshot()` | `string` |
    | `DashboardBundle\Model\DashboardModel` | `populateWidgetPreviews()` | `array\|Paginator` |
    | `EmailBundle\Model\EmailModel` | `getEmailStatus()`, `removeDoNotContact()` | `string` |
    | `EmailBundle\Model\EmailModel` | `getEmailsIdsWithDependenciesOnSegment()` | `int` |
    | `FormBundle\Model\ActionModel` | `getFormsIdsWithDependenciesOnSegment()` | `int` |
    | `FormBundle\Model\FieldModel` | `getSessionFields()` | `int\|string` |
    | `FormBundle\Model\FormModel` | `getFilterExpressionFunctions()` | `?string` |
    | `LeadBundle\Model\CompanyModel` | `companyMerge()` (both parameters, now also returns `Company`) | `Company` |
    | `LeadBundle\Model\FieldModel` | `reorderFieldsByEntity()` | `LeadField` |
    | `LeadBundle\Model\FieldModel` | `getPublishedFieldArrays()` | `string` |
    | `LeadBundle\Model\FieldModel` | `getFieldListWithProperties()` | `string\|bool` |
    | `LeadBundle\Model\ImportModel` | `getParallelImportLimit()` | `int` |
    | `LeadBundle\Model\IpAddressModel` | `findOneByIpAddress()` | `string` |
    | `LeadBundle\Model\LeadModel` | `disassociateOwner()`, `getLead()` | `int` |
    | `LeadBundle\Model\LeadModel` | `getLeadsByIp()` | `string` |
    | `LeadBundle\Model\LeadModel` | `getLeadDetails()` | `Lead\|int` |
    | `LeadBundle\Model\LeadModel` | `removeFromCategories()` | `array\|LeadCategory` |
    | `LeadBundle\Model\ListModel` | `getUserLists()` | `string` |
    | `LeadBundle\Model\ListModel` | `canNotBeDeleted()` | `array` |
    | `NotificationBundle\Model\NotificationModel` | `getNotificationStatus()` | `string` |
    | `NotificationBundle\Model\NotificationModel` | `getNotificationClickStats()` | `int` |
    | `PageBundle\Model\PageModel` | `setCatInUrl()` | `bool` |
    | `PageBundle\Model\RedirectModel` | `getRedirectById()`, `getRedirectByUrl()`, `createRedirectEntity()` | `string` |
    | `PageBundle\Model\RedirectModel` | `getUtmTagsForUrl()` | `array` |
    | `PluginBundle\Model\IntegrationEntityModel` | `formatListOfContacts()` | `array\|string` |
    | `PointBundle\Model\TriggerEventModel` | `getReportIdsWithDependenciesOnSegment()` | `int` |
    | `PointBundle\Model\TriggerModel` | `getColorForLeadPoints()` | `int` |
    | `ReportBundle\Model\ReportModel` | `getGraphData()`, `getFilterList()`, `getGraphList()` | `string` |
    | `ReportBundle\Model\ReportModel` | `getReportsIdsWithDependenciesOnSegment()` | `int` |
    | `SmsBundle\Model\SmsModel` | `getSmsStatus()` | `string` |
    | `SmsBundle\Model\SmsModel` | `getSmsClickStats()` | `int` |
    | `WebhookBundle\Model\WebhookModel` | `getEventWebooksByType()`, `queueWebhooksByType()` (first parameter) | `string` |
    | `WebhookBundle\Model\WebhookModel` | `processWebhooks()` | `array\|Paginator` |
- The `Mautic\CoreBundle\DependencyInjection\Compiler\ServicePass` compiler pass was removed. It used to read the `services > menus` array from a bundle's `Config/config.php` and wire the menu item (`knp_menu.menu`) and its renderer (`knp_menu.renderer`) automatically. A bundle that registered its own menu must now declare both services explicitly in its `Config/services.php`.

    Before — `Config/config.php`:

    ```php
    'services' => [
        'menus' => [
            'mautic.menu.mybundle' => [
                'alias'   => 'mybundle',
                'options' => ['template' => '@MyBundle/Menu/mybundle.html.twig'],
            ],
        ],
    ],
    ```

    After — `Config/services.php`:

    ```php
    use Knp\Menu\MenuItem;
    use Mautic\CoreBundle\Menu\MenuBuilder;
    use Mautic\CoreBundle\Menu\MenuRenderer;

    use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

    $services->set('mautic.menu.mybundle', MenuItem::class)
        ->factory([service(MenuBuilder::class), 'mybundleMenu'])
        ->tag('knp_menu.menu', ['alias' => 'mybundle']);

    $services->set('mautic.menu_renderer.mybundle', MenuRenderer::class)
        ->args([service('knp_menu.matcher'), service('twig'), ['template' => '@MyBundle/Menu/mybundle.html.twig']])
        ->tag('knp_menu.renderer', ['alias' => 'mybundle']);
    ```

- `Mautic\LeadBundle\Helper\IdentifyCompanyHelper` is now an autowired service instead of a static utility. `CompanyModel` is injected via the constructor, and `identifyLeadsCompany()` and `findCompany()` are now instance methods with the `CompanyModel` parameter dropped. Inject the helper and call it on the instance instead of calling it statically:

    ```diff
    -use Mautic\LeadBundle\Helper\IdentifyCompanyHelper;
    +public function __construct(
    +    private IdentifyCompanyHelper $identifyCompanyHelper,
    +) {
    +}

    -[$company, $companyEntities] = IdentifyCompanyHelper::identifyLeadsCompany($data, $lead, $companyModel);
    +[$company, $companyEntities] = $this->identifyCompanyHelper->identifyLeadsCompany($data, $lead);
    ```

- Doctrine was upgraded to ORM 3.7, DBAL 4.4, doctrine-bundle 3.3, doctrine-migrations-bundle 4.0 and persistence 4.2 (`doctrine/cache` and `doctrine/common` are gone). Plugins that touch Doctrine directly need the same treatment the core bundles got. The changes that reach plugin code most often:

    | Was | Now |
    | --- | --- |
    | `Doctrine\ORM\Mapping\ClassMetadataInfo` | `Doctrine\ORM\Mapping\ClassMetadata` |
    | `Doctrine\ORM\ORMException` | `Doctrine\ORM\Exception\ORMException` (an interface) |
    | `Doctrine\DBAL\Exception` as a class to throw | an interface - throw `Mautic\CoreBundle\Exception\DbalException` |
    | `EntityRepository::$_em` | `getEntityManager()` |
    | `EntityManager::merge()`, cascade `merge` | gone, with no replacement |
    | `ExpressionBuilder::andX()` / `orX()` (DBAL) | `and()` / `or()`, or `CompositeExpression::and()` / `or()` |
    | `CompositeExpression::add()` | immutable - build the composite from the finished list of parts |
    | `Connection::ARRAY_PARAM_OFFSET`, `Connection::PARAM_*_ARRAY` | `Doctrine\DBAL\ArrayParameterType` |
    | `AbstractPlatform::quoteIdentifier()` | `quoteSingleIdentifier()` |
    | `AbstractSchemaManager::listTableColumns()` / `listTableNames()` | `introspectTableColumnsByUnquotedName()` / `introspectTableNames()`, which return lists and name objects |
    | `AbstractAsset::getName()` | `getObjectName()`, whose `toString()` is quoted |
    | `Doctrine\DBAL\Logging\SQLLogger` | a middleware given to the connection when it is built |

- `Doctrine\DBAL\Connection::createQueryBuilder()` returns `Mautic\CoreBundle\Doctrine\Query\QueryBuilder` on every Mautic connection. DBAL 4 made its builder's state private and dropped the query-part API, and Mautic reads a query back after building it - resolving a table name from an alias, attaching an index hint, rewriting a join condition. The returned builder is a `Doctrine\DBAL\Query\QueryBuilder`, so existing type hints keep working, and it keeps `getQueryPart()`, `getQueryParts()` and `resetQueryPart()`. Code that builds its own DBAL builder with `new QueryBuilder($connection)` loses those methods; take the builder from the connection instead.
- `Mautic\LeadBundle\Segment\Query\QueryBuilder` now extends `Mautic\CoreBundle\Doctrine\Query\QueryBuilder` rather than carrying its own copy of the query-part bookkeeping. Its public API is unchanged.
- `Mautic\CoreBundle\Entity\CommonRepository::appendExpression()` takes the list of parts by reference and returns nothing: `appendExpression(array &$parts, $expr): void`. Build the composite from the finished list with the new `createCompositeExpression($queryBuilder, 'and'|'or', $parts)`, which returns `null` when there is nothing to combine. A repository that overrode `addSearchCommandWhereClause()` and appended to a composite needs the same shape:

```diff
-$expr = $q->expr()->andX();
-$expr->add($q->expr()->eq('a.b', ':c'));
+$parts = [];
+$this->appendExpression($parts, $q->expr()->eq('a.b', ':c'));
+$expr = $this->createCompositeExpression($q, 'and', $parts);
```

- `Mautic\CoreBundle\Cache\ResultCacheHelper::getCache()` returns a PSR-6 `CacheItemPoolInterface` instead of a `Doctrine\Common\Cache\CacheProvider`, which doctrine-bundle 3 no longer accepts.
- `Mautic\LeadBundle\Field\SchemaDefinition::getSchemaDefinition()` now returns an explicit `length` for a unique identifier field, where it previously left the length to DBAL. DBAL 4 refuses a VARCHAR without one. The value is the 255 DBAL 3 applied implicitly, so the column is unchanged.
- `Mautic\CoreBundle\Model\FormModel::cleanAlias()` and `Mautic\FormBundle\Entity\SubmissionRepository` check a generated alias against `Mautic\CoreBundle\Doctrine\ReservedWords` instead of the platform's keyword list, which DBAL 4 deprecated with no replacement. The list is the union of the newest MySQL and MariaDB reserved words, so a handful of aliases that were left alone before are now prefixed.
- `Mautic\CoreBundle\Entity\CommonRepository` and `Mautic\CoreBundle\Event\CommonEvent` are now `abstract`. They were only ever used as base classes; if you instantiate either directly, create your own subclass instead.
- `Mautic\CoreBundle\Entity\CommonEntity` and `MauticPlugin\MauticFullContactBundle\Services\FullContact_Base` are now `abstract`. They were only ever used as base classes; if you instantiate either directly, create your own subclass instead.
- All class and interface constants now declare a native type (PHP 8.3 typed class constants), e.g. `public const string NAME = ...`. If a plugin class overrides one of them, add a compatible type to the overriding constant, otherwise PHP fails with "Type of X::NAME must be compatible with Y::NAME". `AbstractMauticMigration::TABLE_NAME` is `?string`, so migrations declare `protected const string TABLE_NAME`.
- Base entity properties now declare native types. A plugin entity that redeclares any of these properties without a compatible type causes a PHP fatal error. Add the matching type to the overriding property:

    | Class | Property | Type |
    | --- | --- | --- |
    | `CoreBundle\Entity\CommonEntity` | `$changes` | `array` |
    | `CoreBundle\Entity\CommonEntity` | `$pastChanges` | `array` |
    | `CoreBundle\Entity\FormEntity` | `$new` | `bool` |

- The public geo properties of `Mautic\CoreBundle\IpLookup\AbstractLookup` now declare native types. A plugin IpLookup service extending it that redeclares any of these properties without a compatible type causes a PHP fatal error. Add the matching type to the overriding property:

    | Property | Type |
    | --- | --- |
    | `$city`, `$region`, `$zipcode`, `$country`, `$isp`, `$organization`, `$timezone`, `$extra` | `?string` |
    | `$latitude`, `$longitude` | `string\|float\|null` |

- `Mautic\EmailBundle\MonitoredEmail\Message` (final) public properties now declare native types: `$id` is `?int`, `$date`, `$subject`, `$fromName`, `$fromAddress`, `$toString`, `$textHtml`, `$fblReport` and `$fblMessage` are `?string`, `$to`, `$cc`, `$replyTo`, `$references` and `$xHeaders` are `array`, `$inReplyTo` is `string|false` and `$returnPath` is `array|false`. PHP may coerce scalar values when the assigning file uses weak typing. For example, assigning `123` to `$subject` stores `"123"` in weak mode and throws a `TypeError` under `declare(strict_types=1)`. Assigning a string to `$to` throws a `TypeError` in either mode. Pass an array keyed by email address with the display name or `null` as the value, for example `["alex@example.com" => null]`. `Message::replaceInternalLinks()` now declares a `?string` return type.

- `Mautic\DashboardBundle\Entity\Widget::getParams()` and `::getTemplateData()` now declare a native `array` return type instead of a `@return array` docblock. If a plugin class extends `Widget` and overrides either method, add the `array` return type to the override, otherwise PHP fails with "Declaration of X::getParams() must be compatible with Widget::getParams(): array".
- Methods in Core and shared base classes, interfaces and traits that documented `@return array` now declare a native return type. If a plugin class implements one of these interfaces or overrides one of these methods, add a compatible return type to the override, otherwise PHP fails with "Declaration of X::method() must be compatible with Y::method(): array". The return type is `array` unless noted:

    | Class | Methods |
    | --- | --- |
    | `CoreBundle\Configurator\Step\StepInterface` | `checkRequirements()`, `checkOptionalSettings()`, `update()` |
    | `CoreBundle\Helper\ThemeHelperInterface`, `CoreBundle\Helper\ThemeHelper` | `getDefaultThemes()`, `getOptionalSettings()`, `getInstalledThemes()` |
    | `CoreBundle\IpLookup\IpLookupFormInterface` | `getConfigFormThemes()` |
    | `CoreBundle\Model\SearchCommandListInterface` | `getCommandList()` |
    | `StatsBundle\Aggregate\Collection\Stats\StatInterface` | `getStats()` |
    | `CoreBundle\Model\AbstractCommonModel` | `getSupportedSearchCommands()`, `getCommandList()`, `getEntities()` (`iterable`) |
    | `CoreBundle\Controller\AbstractFormController` | `refererPostActionVars()` |
    | `CoreBundle\Controller\AbstractStandardFormController` | `afterEntityClone()`, `getEntityFormOptions()`, `getUpdateSelectParams()`, `getViewDateRange()`, `getIndexItems()` |
    | `CoreBundle\Doctrine\AbstractMauticMigration` | `generateKeys()` |
    | `CoreBundle\Security\Permissions\AbstractPermissions` | `getPermissions()`, `getSynonym()`, `getPermissionRatio()` |
    | `CoreBundle\Helper\AbstractFormFieldHelper` | `parseList()` |
    | `CoreBundle\IpLookup\AbstractLookup` | `getDetails()` |
    | `CoreBundle\IpLookup\AbstractLocalDataLookup` | `getConfigFormThemes()` |
    | `CoreBundle\IpLookup\AbstractMaxmindLookup` | `getHeaders()` |
    | `CoreBundle\IpLookup\AbstractRemoteDataLookup` | `getHeaders()`, `getParameters()` |
    | `CoreBundle\Entity\CommonEntity` | `getChanges()` |
    | `CoreBundle\Entity\DynamicContentEntityTrait` | `getDynamicContent()`, `getDefaultDynamicContent()` |
    | `CoreBundle\Entity\FiltersEntityTrait` | `getFilters()` |
    | `CoreBundle\Model\BuilderModelTrait` | `getCommonBuilderComponents()` |
    | `CoreBundle\Event\BuilderEvent` | `getTokens()`, `filterTokens()` |
    | `CoreBundle\Event\TokenReplacementEvent` | `getTokens()` |
    | `ApiBundle\Controller\FetchCommonApiController` | `getWhereFromRequest()` |
    | `EmailBundle\Model\EmailModel` | `getEntities()` (`iterable`), `getBuilderComponents()`, `getEmailSettings()` |
    | `LeadBundle\Model\LeadModel` | `getEntities()` (`iterable`), `getLeadsByIds()`, `getLeadDetails()`, `getPreferredChannel()` |
    | `PageBundle\Entity\Page` | `getContent()` (`?array`) |
    | `PageBundle\Entity\Hit`, `PageBundle\Entity\VideoHit` | `getBrowserLanguages()`, `getQuery()` |
    | `ReportBundle\Entity\Report` | `getColumns()`, `getFilters()`, `getTableOrder()`, `getGraphs()`, `getGroupBy()`, `getAggregators()`, `getSettings()` (`?array`) |
    | `CampaignBundle\Entity\Campaign` | `getChanges()` |
    | `ChannelBundle\Entity\Channel` | `getProperties()` |
    | `ChannelBundle\Entity\MessageQueue` | `getMetadata()` |
    | `CoreBundle\Entity\AuditLog` | `getDetails()` |
    | `CampaignBundle\Controller\CampaignController` | `getIndexItems()` |
    | `CoreBundle\Entity\IpAddress` | `getIpDetails()` (`?array`) |
    | `ApiBundle\Entity\oAuth2\Client` | `getChanges()` |
    | `FormBundle\Entity\Action` | `getChanges()` |
    | `FormBundle\Entity\Field` | `getChanges()` (`?array`) |
    | `UserBundle\Entity\Role` | `getRawPermissions()` (`?array`) |
    | `WebhookBundle\Entity\Webhook` | `getPayload()` (`?array`) |
- `Mautic\ReportBundle\Scheduler\SchedulerInterface` now declares native return types: `isScheduled()`, `isScheduledDaily()`, `isScheduledWeekly()`, `isScheduledMonthly()` and `isScheduledWeekDays()` return `bool`, `getScheduleDay()` and `getScheduleMonthFrequency()` return `?string`. Implementations must declare compatible return types.
- `Mautic\CoreBundle\Security\Permissions\AbstractPermissions::addStandardPermissions()`, `addStandardFormFields()`, `addManagePermission()`, `addManageFormFields()`, `addExtendedPermissions()` and `addExtendedFormFields()` now declare a `void` return type. Overrides in plugin permission classes must declare `: void`.
- Methods in Campaign, Email, Point, Notification, DynamicContent and Sms bundle base classes, entities, events and interfaces that documented `@return array` now declare a native return type. If a plugin class implements one of these interfaces or overrides one of these methods, add a compatible return type to the override, otherwise PHP fails with "Declaration of X::method() must be compatible with Y::method(): array". The return type is `array` unless noted:

    | Class | Methods |
    | --- | --- |
    | `EmailBundle\Entity\EmailReplyRepositoryInterface` | `getByLeadIdForTimeline()` |
    | `CampaignBundle\Event\AbstractLogCollectionEvent` | `getContactIds()` |
    | `CampaignBundle\EventCollector\Accessor\Event\AbstractEventAccessor` | `getFormTypeOptions()`, `getConnectionRestrictions()`, `getExtraProperties()` |
    | `EmailBundle\Stats\Helper\AbstractHelper` | `fetchStats()` |
    | `CampaignBundle\Event\CampaignExecutionEvent` | `getLeadFields()`, `getEvent()`, `getEventArray()`, `getConfig()` |
    | `CampaignBundle\Entity\Event` | `getProperties()` |
    | `CampaignBundle\Entity\LeadEventLog` | `getMetadata()` |
    | `EmailBundle\Entity\Email` | `getContent()` (`array\|string`), `getUtmTags()`, `getHeaders()` |
    | `EmailBundle\Entity\Stat` | `getOpenDetails()` |
    | `EmailBundle\Event\EmailSendEvent` | `getSource()` |
    | `NotificationBundle\Entity\Notification` | `getUtmTags()`, `getMobileSettings()` |
    | `NotificationBundle\Entity\Stat` | `getTokens()`, `getClickDetails()` |
    | `DynamicContentBundle\Entity\Stat` | `getSentDetails()`, `getTokens()` |
    | `SmsBundle\Entity\Stat` | `getTokens()`, `getDetails()` |
    | `PointBundle\Entity\Point`, `PointBundle\Entity\TriggerEvent` | `getProperties()` |
    | `PointBundle\Entity\PointInsight` | `getPointGroups()` |

- Public methods in the Lead, Notification, Sms and Stage bundles now carry native parameter types instead of docblock-only types. Callers that pass a value of another type, e.g. a string to an `int` parameter or `null` to a non-nullable one, now hit a `TypeError`. If you extend one of the non-final classes below and override one of these methods, the override must stay compatible with the parent - either drop the parameter type or use the parent's type (or a wider one).

    | Class | Method | New parameter types |
    | --- | --- | --- |
    | `LeadBundle\Controller\CompanyController`, `FieldController`, `LeadController` | `editAction()` (`$objectId`) | `int` |
    | `LeadBundle\Entity\CompanyRepository` | `getMostCompanies()` | `Mautic\CoreBundle\Doctrine\Query\QueryBuilder`, `int`, `int` |
    | `LeadBundle\Entity\FrequencyRuleRepository` | `getPreferredChannel()` | `int` |
    | `LeadBundle\Entity\ImportRepository` | `getQueryForStatuses()` | `array` |
    | `LeadBundle\Entity\LeadDeviceRepository` | `getByTrackingId()` | `string` |
    | `LeadBundle\Entity\LeadDeviceRepository`, `LeadEventLogRepository`, `LeadNoteRepository`, `ListLeadRepository`, `PointsChangeLogRepository` | `updateLead()` | `int`, `int` |
    | `LeadBundle\Entity\LeadFieldRepository` | `getFieldAliases()`, `getFieldsByType()` | `string` |
    | `LeadBundle\Entity\LeadFieldRepository` | `getPropertyByField()` | `string`, `Mautic\CoreBundle\Doctrine\Query\QueryBuilder` |
    | `LeadBundle\Entity\LeadFieldRepository` | `compareDateValue()` (second parameter) | `string` |
    | `LeadBundle\Entity\LeadRepository` | `applySearchQueryRelationship()` (`$whereExpression`, `$having`) | `string\|Doctrine\DBAL\Query\Expression\CompositeExpression\|null` |
    | `LeadBundle\Entity\MergeRecordRepository` | `moveMergeRecord()` | `int`, `int` |
    | `LeadBundle\Entity\StagesChangeLogRepository` | `getCurrentLeadStage()` | `int` |
    | `LeadBundle\Event\ContactIdentificationEvent` | `setIdentifiedContact()` (second parameter) | `string` |
    | `LeadBundle\Event\LeadListFiltersOperatorsEvent` | `addOperator()` | `string`, `array` |
    | `LeadBundle\Event\ListPreProcessListEvent` | `setResult()` | `bool` |
    | `LeadBundle\Model\FieldModel` | `getLookupResults()` | `string`, `string` |
    | `LeadBundle\Model\ImportModel` | `beginImport()` (third parameter) | `int` |
    | `LeadBundle\Model\ImportModel` | `getFailedRows()` | `?int`, `string` |
    | `LeadBundle\Model\LeadModel` | `organizeFieldsByGroup()` | `iterable` |
    | `LeadBundle\Model\LeadModel` | `getEngagementCount()` (fourth parameter) | `string` |
    | `LeadBundle\Report\FieldsBuilder` | `getLeadFilter()` | `string`, `string` |
    | `LeadBundle\Segment\ContactSegmentService` | `getOrphanedLeadListLeads()` (third parameter) | `?int` |
    | `LeadBundle\Segment\Decorator\Date\TimezoneResolver` | `getDefaultDate()` | `bool` |
    | `LeadBundle\Segment\Query\Expression\ExpressionBuilder` | `notExists()` | `string` |
    | `LeadBundle\Segment\Query\Expression\ExpressionBuilder` | `func()` (second parameter) | `string` |
    | `LeadBundle\Segment\Query\QueryBuilder` | `replaceJoinCondition()` | `string`, `string` |
    | `LeadBundle\Segment\Stat\ChartQuery\SegmentContactsLineChartQuery` | `getDataFromLeadEventLog()` | `string` |
    | `LeadBundle\Tracker\ContactTracker` | `setUseSystemContact()` | `bool` (no longer nullable) |
    | `LeadBundle\Twig\Helper\AvatarHelper` | `createAvatarFromFile()` (second parameter) | `string` |
    | `NotificationBundle\Entity\Notification` | `setName()`, `setButton()`, `setMessage()` | `?string` |
    | `NotificationBundle\Entity\Notification` | `setUtmTags()` | `array` |
    | `NotificationBundle\Entity\Notification` | `setNotificationType()` | `string` |
    | `NotificationBundle\Entity\Notification`, `PushID` | `setMobile()` | `bool` |
    | `NotificationBundle\Entity\PushID` | `setEnabled()` | `bool` |
    | `NotificationBundle\Entity\Stat`, `SmsBundle\Entity\Stat` | `setDateSent()` | `\DateTimeInterface` |
    | `NotificationBundle\Entity\StatRepository` | `getNotificationStatus()` | `string` |
    | `SmsBundle\Entity\Sms` | `setName()` | `?string` |
    | `SmsBundle\Entity\Sms` | `setSmsType()` | `string` |
    | `SmsBundle\Entity\Stat` | `setTrackingHash()` | `string` |
    | `SmsBundle\Entity\Stat` | `setIsFailed()` | `bool` |
    | `SmsBundle\Entity\StatRepository` | `getSmsStatus()` | `string` |
    | `SmsBundle\Sms\TransportChain` | `sendSms()` (second parameter) | `string` |
    | `StageBundle\Entity\LeadStageLog` | `setDateFired()` | `\DateTimeInterface` |
    | `StageBundle\Entity\LeadStageLog` | `setIpAddress()` | `IpAddress` |
    | `StageBundle\Entity\LeadStageLog` | `setLead()` | `Lead` |
    | `StageBundle\Entity\LeadStageLog` | `setStage()` | `Stage` |
    | `StageBundle\Entity\Stage` | `setDescription()` | `?string` |
    | `StageBundle\Entity\Stage` | `setCategory()` | `?Category` |

    `ContactIdentificationEvent::getIdentifier()` now returns `?string` and `ListPreProcessListEvent::getResult()` returns `?bool`.

    When there is no where or having expression, pass `null` to `LeadRepository::applySearchQueryRelationship()`, not `false`. Pass the `ExpressionBuilder::func()` operand as a SQL expression string, e.g. `func('ABS', '-1')` instead of `func('ABS', -1)`.

- More public and protected methods of extendable classes and traits now carry native parameter types instead of untyped parameters. Callers that pass a value of another type, e.g. `null` to a non-nullable parameter or any other type from a file with `declare(strict_types=1)`, now hit a `TypeError`. If you extend one of these classes or use one of these traits and override one of the methods, the override must stay compatible with the parent - either drop the parameter type or use the parent's type (or a wider one).

    | Class | Method | New parameter types |
    | --- | --- | --- |
    | `Mautic\CampaignBundle\Entity\Event` | `getLogByContactAndRotation()` (`$rotation`) | `int\|string\|null` |
    | `Mautic\CampaignBundle\Entity\Event` | `addContactLog()` | `Mautic\CampaignBundle\Entity\LeadEventLog` |
    | `Mautic\CoreBundle\Doctrine\QueryFormatter\AbstractFormatter` | `toDateTime()`, `toDate()`, `toTime()`, `toNumeric()` (`$field`) | `string` |
    | `Mautic\CoreBundle\Entity\DynamicContentEntityTrait` (used by `Mautic\EmailBundle\Entity\Email`) | `setDynamicContent()` | `?array` |
    | `Mautic\EmailBundle\Entity\Email` | `setContent()` | `array\|string` |
    | `Mautic\EmailBundle\Entity\Email` | `setRevision()` | `int` |
    | `Mautic\EmailBundle\Entity\Email` | `setSessionId()` | `int\|string\|null` |
    | `Mautic\FormBundle\Form\Type\SortableListTrait` | `addSortableList()` (`$listName`, `$listData`, `$formName`) | `string`, `?array`, `string` |
    | `Mautic\FormBundle\Model\FormModel` | `setFields()`, `deleteFields()`, `setActions()` (second parameter) | `array` |
    | `Mautic\FormBundle\Model\FormModel` | `populateValuesWithGetParameters()` (`&$formHtml`) | `string` |
    | `Mautic\LeadBundle\Model\CompanyModel` | `organizeFieldsByGroup()` | `iterable` |
    | `Mautic\LeadBundle\Model\CompanyModel` | `removeLeadFromCompany()` | `Mautic\LeadBundle\Entity\Company\|array`, `Mautic\LeadBundle\Entity\Lead\|array\|int\|string` |
    | `Mautic\LeadBundle\Model\CompanyModel` | `importCompany()` (`$owner`) | `int\|string\|null` |
    | `Mautic\LeadBundle\Model\DoNotContact` | `createDncRecord()` (`$channel`, `$reason`) | `array\|string`, `int` |
    | `Mautic\LeadBundle\Model\DoNotContact` | `updateDncRecord()` (`$channel`, `$reason`) | `string`, `int` |
    | `Mautic\NotificationBundle\Entity\Notification`, `Mautic\SmsBundle\Entity\Sms` | `setPublishUp()`, `setPublishDown()` | `?\DateTimeInterface` |
    | `Mautic\NotificationBundle\Entity\Notification`, `Mautic\SmsBundle\Entity\Sms` | `setSentCount()` | `int` |
    | `Mautic\NotificationBundle\Entity\Notification` | `setReadCount()` | `int` |

    `Mautic\EmailBundle\Entity\Email::getSessionId()` now declares the `string|int|null` return type. An override must declare a compatible return type, e.g. `string|int|null` or a narrower one like `?string`; an override without a return type is a fatal error.

- Public methods of these final classes now carry native parameter types as well. They cannot be overridden, but callers that pass a value of another type now get a `TypeError`. Before the call, convert ids to `int` where only `int` is accepted, pass keys, names and phone numbers as `string`, and pass an empty array instead of `null` to `array` parameters. For example, use `$event->setActionFeedback((string) $key, $feedback)` for an integer key.

    | Class | Method | New parameter types |
    | --- | --- | --- |
    | `Mautic\CampaignBundle\Entity\LeadEventLogRepository` | `updateLead()` | `int`, `int` |
    | `Mautic\ChannelBundle\Model\MessageModel` | `getLeadStatsPost()` | `?int $messageId`, `?\DateTime $dateFrom`, `?\DateTime $dateTo`, `?string $channel` |
    | `Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder` | `addNamedField()` | `string $name`, `string $type`, `string $columnName` |
    | `Mautic\CoreBundle\Entity\AuditLogRepository` | `getAuditLogsForLeads()` | `\DateTimeInterface\|string\|null $dateAdded` |
    | `Mautic\CoreBundle\Entity\AuditLogRepository` | `getLogForObject()` | `?\DateTimeInterface $afterDate`, `?string $bundle` |
    | `Mautic\CoreBundle\Event\CustomButtonEvent` | `__construct()` | `?string $location`, `mixed $item` |
    | `Mautic\CoreBundle\Event\CustomButtonEvent` | `addButtons()` | `array\|string\|null $location`, `array\|string\|null $route` |
    | `Mautic\CoreBundle\Event\CustomButtonEvent` | `checkLocationContext()` | `array\|string\|null $location` |
    | `Mautic\CoreBundle\Event\StatsEvent` | `__construct()` | `string $table` |
    | `Mautic\CoreBundle\Event\StatsEvent` | `isLookingForTable()` | `string $table` |
    | `Mautic\CoreBundle\Event\StatsEvent` | `getTableColumns()` | `?string $table` |
    | `Mautic\CoreBundle\Helper\PhoneNumberHelper` | `format()`, `getFormattedNumberList()`, `formatNumericalInternational()`, `formatNumericalNational()` | `string $number` |
    | `Mautic\DynamicContentBundle\Entity\StatRepository` | `getSentStats()` | `int $dynamicContentId` |
    | `Mautic\DynamicContentBundle\Entity\StatRepository`, `Mautic\NotificationBundle\Entity\StatRepository`, `Mautic\SmsBundle\Entity\StatRepository` | `updateLead()` | `int $fromLeadId`, `int $toLeadId` |
    | `Mautic\DynamicContentBundle\Entity\StatRepository`, `Mautic\EmailBundle\Entity\StatRepository`, `Mautic\NotificationBundle\Entity\StatRepository`, `Mautic\SmsBundle\Entity\StatRepository` | `deleteStat()` | `int\|string $id` |
    | `Mautic\EmailBundle\Entity\StatRepository` | `getOpenedStatIds()` | `?int $listId` |
    | `Mautic\EmailBundle\Entity\StatRepository` | `findContactEmailStats()` | `int $leadId`, `int $emailId` |
    | `Mautic\EmailBundle\Entity\StatRepository` | `getSentCountForContacts()` | `int $emailId` |
    | `Mautic\EmailBundle\Helper\EmailValidator` | `isValidFormat()`, `hasValidCharacters()`, `hasValidDomain()` | `string $address` |
    | `Mautic\FormBundle\Event\SubmissionEvent` | `setActionFeedback()` | `string $key`, `mixed $feedback` |
    | `Mautic\FormBundle\Event\SubmissionEvent` | `getActionFeedback()`, `getPostSubmitCallbackResponse()` | `?string $key` |
    | `Mautic\FormBundle\Helper\FormFieldHelper` | `validateFieldValue()` | `string $type`, `mixed $value` |
    | `Mautic\FormBundle\Helper\FormFieldHelper` | `populateField()` | `mixed $value`, `string &$formHtml` |
    | `Mautic\IntegrationsBundle\Entity\ObjectMappingRepository` | `getInternalObject()` | `int\|string\|null $integrationObjectId` |
    | `Mautic\IntegrationsBundle\Entity\ObjectMappingRepository` | `getIntegrationObject()` | `?string $integration`, `int\|string\|null $internalObjectId`, `string $integrationObjectName` |
    | `Mautic\IntegrationsBundle\Helper\TokenParser` | `buildTokenWithDefaultOptions()` | `string $integration`, `string $default`, `string $linkText`, `string $baseURL` |
    | `Mautic\LeadBundle\Entity\CompanyLeadRepository` | `getCompaniesByLeadId()` | `int\|string\|null $leadId`, `int\|string\|null $companyId` |
    | `Mautic\LeadBundle\Entity\CompanyLeadRepository` | `getLatestCompanyForLead()` | `int\|string $leadId` |
    | `Mautic\LeadBundle\Entity\CompanyLeadRepository` | `getCompanyLeadEntity()` | `int $leadId`, `int $companyId` |
    | `Mautic\LeadBundle\Entity\LeadDeviceRepository` | `getDevice()` | `array\|string\|null` for `$deviceNames`, `$deviceBrands`, `$deviceModels` and `$deviceOss`, `int\|string\|null $deviceId` |
    | `Mautic\LeadBundle\Segment\Query\Expression\ExpressionBuilder` | `between()`, `notBetween()` | `string $x`, `array $arr` |
    | `Mautic\LeadBundle\Segment\Query\Expression\ExpressionBuilder` | `exists()` | `string $input` |
    | `Mautic\LeadBundle\Segment\Query\QueryException` | `unknownAlias()`, `nonUniqueAlias()` | `string $alias`, `array $registeredAliases` |
    | `Mautic\NotificationBundle\Entity\StatRepository` | `getSentStats()` | `int $notificationId`, `?int $listId` |
    | `Mautic\PageBundle\Entity\HitRepository` | `updateLeadByTrackingId()` | `int\|string $leadId`, `?string $newTrackingId`, `string $oldTrackingId` |
    | `Mautic\PageBundle\Entity\HitRepository` | `updateLead()` | `int $fromLeadId`, `int $toLeadId` |
    | `Mautic\PluginBundle\Helper\IntegrationHelper` | `getIntegrationCount()` | `array\|string $plugin` |
    | `Mautic\PluginBundle\Helper\IntegrationHelper` | `getUserIdentifierField()` | `array $fields` |
    | `Mautic\PluginBundle\Helper\IntegrationHelper` | `getIconPath()` | `array\|Mautic\PluginBundle\Entity\Plugin\|Mautic\PluginBundle\Integration\UnifiedIntegrationInterface $integration` |
    | `Mautic\PluginBundle\Model\IntegrationEntityModel` | `getSyncedRecords()` | `string $integrationName`, `array\|string $recordList`, `?int $internalEntityId` |
    | `Mautic\PluginBundle\Model\IntegrationEntityModel` | `getMauticContactsById()` | `array\|string $mauticContactIds`, `string $integrationName`, `string $internalObject` |
    | `Mautic\SmsBundle\Entity\StatRepository` | `getSentStats()` | `int $smsId`, `?int $listId` |
    | `Mautic\SmsBundle\Model\SmsModel` | `createStatEntry()` | `array\|string\|null $source`, `int\|string\|null $listId` |
    | `Mautic\SmsBundle\Model\SmsModel` | `getSmsStatByLeadId()` | `int $smsId`, `int $leadId` |
    | `Mautic\UserBundle\Model\UserModel` | `setPreference()` | `string $key`, `mixed $value` |
    | `Mautic\UserBundle\Model\UserModel` | `getPreference()` | `string $key`, `mixed $default` |
    | `Mautic\WebhookBundle\Model\WebhookModel` | `queueWebhooks()` | `array $webhookEvents`, `array $payload` |
    | `Mautic\WebhookBundle\Model\WebhookModel` | `queueWebhook()` | `?Mautic\WebhookBundle\Entity\Event $event` |
    | `Mautic\WebhookBundle\Model\WebhookModel` | `serializeData()` | `array $payload` |

    `Mautic\CoreBundle\Doctrine\QueryFormatter\MysqlFormatter::toNumeric()` now declares the `string` return type. Its `$field` parameter requires a `string`, so pass a column name or SQL expression; `null` now throws a `TypeError`.

- The `$action` parameter of controller helpers now declares a native `string` type: `AbstractStandardFormController::afterEntitySave()`, `afterFormProcessed()`, `beforeEntitySave()`, `beforeFormProcessed()`, `checkActionPermission()`, `getFormEntity()`, `getFormView()`, `getPostActionRedirectArguments()`, `getPostActionControllerAction()` and `getViewArguments()`, `FetchCommonApiController::checkEntityAccess()` and `ListController::changeList()`, plus their overrides in core controllers. Callers that pass a non-string action now get a `TypeError`. Plugin controllers that override one of these methods may keep the parameter untyped or declare `string`.

- Controller methods across bundles now declare native `bool` parameter types for their `$ignorePost`, `$forceTypeSelection`, `$isPost` and `$isClone` flags. Passing `null` now throws a `TypeError` in all callers. Callers in files with `declare(strict_types=1)` also get a `TypeError` for other non-bool values (e.g. `0`/`1`) - cast the argument to `bool`. `$isClone` in `getFormEntity()` is passed by reference, so convert the variable to `bool` before the call (`$isClone = (bool) $isClone;`) instead of casting inline. Plugin controllers that extend these classes and override one of these methods must keep the override compatible - drop the parameter type or use `bool`.

    | Class | Method | New parameter types |
    | --- | --- | --- |
    | `Mautic\ApiBundle\Controller\ClientController` | `editAction()` (`$ignorePost`) | `bool` |
    | `Mautic\AssetBundle\Controller\AssetController` | `editAction()` (`$ignorePost`) | `bool` |
    | `Mautic\CampaignBundle\Controller\CampaignController` | `beforeFormProcessed()` (`$isPost`) | `bool` |
    | `Mautic\CategoryBundle\Controller\CategoryController` | `editAction()` (`$ignorePost`) | `bool` |
    | `Mautic\CoreBundle\Controller\AbstractStandardFormController` | `beforeFormProcessed()` (`$isPost`), `getFormEntity()` (`&$isClone`) | `bool` |
    | `Mautic\DynamicContentBundle\Controller\DynamicContentController` | `editAction()` (`$ignorePost`) | `bool` |
    | `Mautic\FormBundle\Controller\FormController` | `editAction()` (`$ignorePost`, `$forceTypeSelection`) | `bool` |
    | `Mautic\NotificationBundle\Controller\MobileNotificationController` | `editAction()` (`$ignorePost`, `$forceTypeSelection`) | `bool` |
    | `Mautic\NotificationBundle\Controller\NotificationController` | `editAction()` (`$ignorePost`, `$forceTypeSelection`) | `bool` |
    | `Mautic\ReportBundle\Controller\ReportController` | `editAction()` (`$ignorePost`) | `bool` |
    | `Mautic\SmsBundle\Controller\SmsController` | `editAction()` (`$ignorePost`, `$forceTypeSelection`) | `bool` |
    | `Mautic\StageBundle\Controller\StageController` | `editAction()` (`$ignorePost`) | `bool` |
    | `Mautic\UserBundle\Controller\RoleController` | `editAction()` (`$ignorePost`) | `bool` |
    | `Mautic\UserBundle\Controller\UserController` | `editAction()` (`$ignorePost`) | `bool` |
    | `Mautic\WebhookBundle\Controller\WebhookController` | `editAction()` (`$ignorePost`) | `bool` |
    | `MauticPlugin\MauticFocusBundle\Controller\FocusController` | `editAction()` (`$ignorePost`) | `bool` |

- Many more public and protected methods now declare native scalar parameter types (`string`, `int`, `bool`, `float` and their nullable or union forms) inferred from their call sites, replacing docblock-only types. Callers that pass `null` where it is not allowed, a value PHP cannot coerce, or any other type from a file with `declare(strict_types=1)` now hit a `TypeError`. If you extend one of these classes and override a method, keep the override compatible - either drop the parameter type or use the parent's type (or a wider one). Notable contract changes: `ListModel::getSegmentsWithDependenciesOnSegment()` no longer accepts `null` for `$returnProperty` - pass `''` to get entities; `LeadBuildSearchEvent::setString()` now takes a `string` instead of an `array`, and `getString()`/`getCommand()` declare a native `string` return type, so overrides must declare it too.

    | Class | Methods (new parameter types) |
    | --- | --- |
    | `MauticPlugin\MauticCrmBundle\Api\ConnectwiseApi` | `fetchAllRecords()` (`string $endpoint`); `getCampaignMembers()` (`int $page`); `getCompanies()` (`int $page`); `getContacts()` (`int $page`) |
    | `MauticPlugin\MauticCrmBundle\Api\DynamicsApi` | `createLead()` (`string $object`); `createLeads()` (`string $object`, `bool $isUpdate`); `getLeadFields()` (`string $object`); `updateLeads()` (`string $object`) |
    | `MauticPlugin\MauticCrmBundle\Api\HubspotApi` | `createLead()` (`bool $updateLink`); `getLeadFields()` (`string $object`) |
    | `MauticPlugin\MauticCrmBundle\Api\SalesforceApi` | `createObject()` (`string $sfObject`); `getLeads()` (`string $object`); `request()` (`?string $operation`, `string $method`, `bool $isRetry`) |
    | `MauticPlugin\MauticCrmBundle\Api\SugarcrmApi` | `getLeads()` (`string $object`); `request()` (`string $sMethod`, `string $method`, `?string $object`) |
    | `MauticPlugin\MauticCrmBundle\Api\ZohoApi` | `createLead()` (`string $object`); `getLeadFields()` (`string $object`); `updateLead()` (`string $object`) |
    | `MauticPlugin\MauticCrmBundle\Api\Zoho\Mapper` | `getContactIdByKey()` (`int\|string $key`); `setObject()` (`string $object`) |
    | `MauticPlugin\MauticCrmBundle\Integration\ConnectwiseIntegration` | `createActivity()` (`int\|string $cwContactId`, `int $leadId`); `getCampaignMembers()` (`int\|string $campaignId`); `getMappedFields()` (`Lead $lead`); `getRecordList()` (`array $records`, `?string $index`); `getRecords()` (`array $params`, `string $object`); `saveCampaignMembers()` (`array $allCampaignMembers`, `int\|string $campaignId`); `saveSyncedData()` (`string $object`, `string $mauticObjectReference`, `int\|string $integrationEntityId`); `setFields()` (`array $fields`) |
    | `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration` | `getBlankFieldsToUpdateInMautic()` (`?string $object`); `getFieldsByPriority()` (`int $direction`); `limitString()` (`string $fieldType`) |
    | `MauticPlugin\MauticCrmBundle\Integration\HubspotIntegration` | `formatLeadDataForCreateOrUpdate()` (`bool $updateLink`); `getCompanies()` (`int\|string\|false $id`) |
    | `MauticPlugin\MauticCrmBundle\Integration\SalesforceIntegration` | `getCampaignMemberStatus()` (`int\|string $campaignId`), `getCompanies()` (`array\|string\|null $query`, `?array $executed`), `getCompanyName()` (`?string $accountId`, `string $field`, `string $searchBy`), `getMixedLeadFields()` (`string $object`), `pushLeadDoNotContactByDate()` (`string $channel`, `array &$sfRecords`), `pushLeadToCampaign()` (`int\|string $campaignId`, `string $status`, `?array $personIds`), `getSalesforceObjectsByEmails()` (`string $sfObject`) |
    | `MauticPlugin\MauticCrmBundle\Integration\SugarcrmIntegration` | `cleanSugarData()` (`string $object`), `convertMauticToSuiteCrmMultiSelect()` (`string $mauticMultiSelectStringToConvert`), `convertSuiteCrmToMauticMultiSelect()` (`string $suiteCrmMultiSelectStringToConvert`), `getCompanies()` (`?int $executed`), `getObjectDataToUpdate()` (`array $checkEmailsInSugar`, `array $availableFields`, `array $contactSugarFields`, `array $leadSugarFields`, `string $object`) |
    | `MauticPlugin\MauticFocusBundle\Model\FocusModel` | `getContent()` (`string $url`) |
    | `MauticPlugin\MauticFullContactBundle\Services\FullContact_Base` | `setWebhookUrl()` (`bool $json`) |
    | `MauticPlugin\MauticFullContactBundle\Services\FullContact_Location` | `enrichment()` (`bool $includeZeroPopulation`, `string $casing`); `normalizer()` (`bool $includeZeroPopulation`, `string $casing`) |
    | `MauticPlugin\MauticFullContactBundle\Services\FullContact_Name` | `deducer()` (`string $type`, `string $casing`); `normalizer()` (`string $casing`); `parser()` (`string $casing`); `similarity()` (`string $casing`); `stats()` (`string $type`, `string $casing`) |
    | `MauticPlugin\MauticTagManagerBundle\Entity\TagRepository` | `countOccurrences()` (`string $tag`) |
    | `Mautic\ApiBundle\Serializer\Driver\ApiMetadataDriver` | `addGroup()` (`string $group`); `addProperties()` (`bool $addToListGroup`, `bool $useGetter`); `addProperty()` (`string $name`, `?string $serializedName`, `bool $useGetter`); `setGroups()` (`string\|array $groups`, `?string $property`); `setMaxDepth()` (`int $depth`, `?string $property`); `setRoot()` (`string $root`); `setSerializedName()` (`string $name`, `?string $property`); `setSinceVersion()` (`string $version`, `?string $property`); `setUntilVersion()` (`string $version`, `?string $property`) |
    | `Mautic\CampaignBundle\Entity\LeadEventLogRepository` | `hasBeenInCampaignRotation()` (`int $rotation`) |
    | `Mautic\CampaignBundle\EventCollector\Accessor\EventAccessor` | `getAction()` (`string $key`); `getCondition()` (`string $key`); `getDecision()` (`string $key`) |
    | `Mautic\CampaignBundle\EventCollector\Accessor\Event\AbstractEventAccessor` | `getProperty()` (`string $property`) |
    | `Mautic\CampaignBundle\Executioner\Result\Counter` | `advanceEvaluated()` (`int $step`); `advanceEventCount()` (`int $step`); `advanceExecuted()` (`int $step`); `advanceTotalEvaluated()` (`int $step`); `advanceTotalExecuted()` (`int $step`); `advanceTotalScheduled()` (`int $step`) |
    | `Mautic\CampaignBundle\Membership\EventDispatcher` | `dispatchBatchMembershipChange()` (`string $action`); `dispatchMembershipChange()` (`string $action`) |
    | `Mautic\CampaignBundle\Membership\MembershipBuilder` | `build()` (`int $runLimit`) |
    | `Mautic\ChannelBundle\Model\MessageModel` | `getChannelName()` (`string $nameColumn`) |
    | `Mautic\ChannelBundle\Model\MessageQueueModel` | `getQueuedChannelCount()` (`string $channel`); `processFrequencyRules()` (`string $channel`, `int\|string $channelId`, `int $attempts`, `int $priority`); `queue()` (`int $maxAttempts`, `int $priority`) |
    | `Mautic\ConfigBundle\Model\SysinfoModel` | `tail()` (`int $lines`, `int $buffer`) |
    | `Mautic\CoreBundle\Command\ModeratedCommand` | `checkRunStatus()` (`string $moderationKey`) |
    | `Mautic\CoreBundle\Configurator\Configurator` | `addStep()` (`int $priority`); `getStep()` (`int $index`) |
    | `Mautic\CoreBundle\Doctrine\AbstractMauticMigration` | `generatePropertyName()` (`string $type`) |
    | `Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder` | `addBigIntIdField()` (`string $fieldName`, `string $columnName`); `addIdColumns()` (`string $nameColumn`, `string $descriptionColumn` - pass `''` instead of `null` to skip a column); `addNullableField()` (`string $name`, `?string $columnName`) |
    | `Mautic\CoreBundle\ErrorHandler\ErrorHandler` | `handleError()` (`string $file`, `int $line`); `register()` (`string $environment`) |
    | `Mautic\CoreBundle\Menu\MenuHelper` | `createMenuStructure()` (`int $depth`, `int $defaultPriority`, `string $type`); `placeOrphans()` (`int $depth`, `string $type`); `resetOrphans()` (`string $type`); `sortByPriority()` (`int $defaultPriority`) |
    | `Mautic\CoreBundle\Model\FormModel` | `setTimestamps()` (`bool $isNew`) |
    | `Mautic\CoreBundle\Model\NotificationModel` | `clearNotification()` (`?int $limit`); `getNotificationContent()` (`?int $limit`) |
    | `Mautic\CoreBundle\Security\Permissions\CorePermissions` | `getPermissionObject()` (`string $bundle`); `hasEntityAccess()` (`bool\|string $ownPermission`, `bool\|string $otherPermission`, `User\|int\|null $ownerId`) |
    | `Mautic\DynamicContentBundle\Entity\DynamicContentRepository` | `upSentCount()` (`int $increaseBy`) |
    | `Mautic\EmailBundle\Entity\EmailRepository` | `checkDoNotEmail()` (`string $email`) |
    | `Mautic\EmailBundle\Entity\StatRepository` | `getReadCount()` (`array\|int\|null $emailIds`); `getStatusCount()` (`string $column`) |
    | `Mautic\EmailBundle\Helper\MailHelper` | `addCustomHeader()` (`string $name`, `string $value` - use `''` in place of `null` for an empty custom value. An empty value does not suppress `List-Unsubscribe`. With unsubscribe headers enabled, Mautic can generate a link from the message body or add a `mailto:` address during sending when unsubscribe monitoring is configured); `createEmailStat()` (`?int $listId`); `generateBounceEmail()` (`?string $idHash`); `generateUnsubscribeEmail()` (`?string $idHash`); `getTrackableLink()` (`string $url`); `setBody()` (`?string $content`, `?string $charset`); `setPlainText()` (`?string $content`); `setSubject()` (`?string $subject`); `setTemplate()` (`?string $charset`); `setTo()` (`string\|array $addresses`, `?string $name`) |
    | `Mautic\EmailBundle\Model\EmailModel` | `getBestHours()` (`int $timeFormat`); `getEmailGeneralStats()` (`bool $includeVariants`); `getUpcomingEmails()` (`int $limit`); `sendEmailToLists()` (`?int $limit`, `?int $batch`); `setEmailDoNotContact()` (`int $reason`) |
    | `Mautic\EmailBundle\Model\TransportCallback` | `addFailureByAddress()` (`int $dncReason`); `addFailureByContactId()` (`int $dncReason`); `addFailureByHashId()` (`string $hashId`, `int $dncReason`) |
    | `Mautic\EmailBundle\MonitoredEmail\Mailbox` | `clearFlag()` (`string $flag`); `deleteMail()` (`int\|string $mailId`); `fetchUnread()` (`?string $folder`); `getMail()` (`int $mailId`); `getMailboxSettings()` (`?string $bundle`, `string $mailbox`); `isConfigured()` (`?string $bundleKey`, `?string $folderKey`); `markMailAsImportant()` (`int $mailId`); `markMailAsRead()` (`int $mailId`); `markMailAsUnread()` (`int $mailId`); `moveMail()` (`int\|string $mailId`, `string $mailBox`); `saveMail()` (`int $mailId`, `string $filename`); `searchMailbox()` (`string $criteria`); `setConnectionArgs()` (`int $options`, `int $retriesNum`); `setFlag()` (`string $flag`); `setImapPath()` (`?array $settings` - pass `null` instead of `false` to use the current settings); `sortMails()` (`int $criteria`); `switchFolder()` (`string $folder`); `switchMailbox()` (`string $bundle`, `?string $mailbox`) |
    | `Mautic\EmailBundle\MonitoredEmail\Organizer\MailboxContainer` | `addCriteria()` (`string $criteria`, `string $mailbox`) |
    | `Mautic\EmailBundle\MonitoredEmail\Processor\Address` | `parseAddressForStatHash()` (`string $address`); `parseList()` (`string $addresses`) |
    | `Mautic\EmailBundle\MonitoredEmail\Processor\Bounce\BodyParser` | `parse()` (`?string $knownEmail`) |
    | `Mautic\EmailBundle\MonitoredEmail\Processor\Bounce\Mapper\CategoryMapper` | `map()` (`string $category`) |
    | `Mautic\EmailBundle\MonitoredEmail\Processor\Reply` | `createReplyByHash()` (`string $messageId`) |
    | `Mautic\EmailBundle\MonitoredEmail\Processor\Unsubscription\UnsubscribedEmail` | `__construct()` (`?string $contactEmail`, `string $unsubscriptionAddress`) |
    | `Mautic\EmailBundle\MonitoredEmail\Search\ContactFinder` | `find()` (`?string $returnPathEmail`) |
    | `Mautic\EmailBundle\Stat\StatHelper` | `getStat()` (`string $emailAddress`); `storeStat()` (`string $emailAddress`) |
    | `Mautic\EmailBundle\Stats\FetchOptions\EmailStatOptions` | `setUnit()` (`string $unit`) |
    | `Mautic\EmailBundle\Stats\StatHelperContainer` | `getHelper()` (`string $name`) |
    | `Mautic\FormBundle\Entity\SubmissionRepository` | `getMostSubmitted()` (`string $column`, `string $as`) |
    | `Mautic\FormBundle\Exception\ValidationException` | `__construct()` (`string $message`) |
    | `Mautic\FormBundle\Model\FormModel` | `getLeadSubmissions()` (`int $limit`) |
    | `Mautic\FormBundle\Model\SubmissionModel` | `exportResults()` (`string $format`) |
    | `Mautic\InstallBundle\Install\InstallService` | `saveConfiguration()` (`bool $clearCache`) |
    | `Mautic\IntegrationsBundle\Entity\ObjectMappingRepository` | `getIntegrationObject()` (`string $internalObjectName`) |
    | `Mautic\IntegrationsBundle\Sync\DAO\Mapping\ObjectMappingDAO` | `addFieldMapping()` (`string $internalField`, `string $integrationField`, `string $direction`, `bool $isRequired`) |
    | `Mautic\IntegrationsBundle\Sync\DAO\Value\EncodedValueDAO` | `__construct()` (`string $type`, `string $value`) |
    | `Mautic\IntegrationsBundle\Sync\DAO\Value\NormalizedValueDAO` | `__construct()` (`string $type`) |
    | `Mautic\IntegrationsBundle\Sync\Exception\FieldNotFoundException` | `__construct()` (`string $object`) |
    | `Mautic\IntegrationsBundle\Sync\Logger\DebugLogger` | `log()` (`string $integration`, `string $message`) |
    | `Mautic\LeadBundle\Controller\LeadDetailsTrait` | `sanitizeEventFilter()` (`array\|string\|false $filters`) |
    | `Mautic\LeadBundle\Deduplicate\Exception\ValueNotMergeableException` | `__construct()` (`\DateTimeInterface\|array\|string\|int\|float\|bool\|null $newerValue`, `\DateTimeInterface\|array\|string\|int\|float\|bool\|null $olderValue`); `getNewerValue()` and `getOlderValue()` now return `\DateTimeInterface\|array\|string\|int\|float\|bool\|null` |
    | `Mautic\LeadBundle\Deduplicate\Helper\MergeValueHelper` | `getMergeValue()` (`\DateTimeInterface\|array\|string\|int\|float\|bool\|null $newerValue`, `\DateTimeInterface\|array\|string\|int\|float\|bool\|null $olderValue`, `\DateTimeInterface\|array\|string\|int\|float\|bool\|null $currentValue`, `\DateTimeInterface\|array\|string\|int\|float\|bool\|null $defaultValue`), now returns `\DateTimeInterface\|array\|string\|int\|float\|bool\|null` |
    | `Mautic\LeadBundle\Entity\CompanyRepository` | `getAjaxSimpleList()` (`string $valueColumn`); `getCompanies()` (`string $id`) |
    | `Mautic\LeadBundle\Entity\CustomFieldEntityInterface` (and `CustomFieldEntityTrait` used by `Lead` and `Company`) | `addUpdatedField()` (`\DateTimeInterface\|array\|string\|int\|float\|bool\|null $value`); implementations without a type for `$value` stay compatible |
    | `Mautic\LeadBundle\Entity\DoNotContactRepository` | `getChannelList()` (`?string $channel`); `getCount()` (`?string $channel`, `?int $reason`) |
    | `Mautic\LeadBundle\Entity\FrequencyRuleRepository` | `getAppliedFrequencyRules()` (`string $channel`, `?string $defaultFrequencyNumber`, `?string $defaultFrequencyTime`) |
    | `Mautic\LeadBundle\Entity\LeadEventLogRepository` | `getEvents()` (`?string $bundle`, `?string $object`); `getFailedRows()` (`string $bundle`, `string $object`); `getSpecificRows()` (`string $action`, `string $bundle`, `string $object`) |
    | `Mautic\LeadBundle\Entity\LeadFieldRepository` | `compareValue()` (`string $field`, `array\|string\|int\|float\|bool\|null $value`); `getAliases()` (`?string $object`) |
    | `Mautic\LeadBundle\Entity\LeadRepository` | `getLeadsByFieldValue()` (`string $field`); `updateContactPoints()` (`int $tries`); `updateLastActive()` (`?int $leadId`) |
    | `Mautic\LeadBundle\Event\ChannelSubscriptionChange` | `__construct()` (`string $channel`) |
    | `Mautic\LeadBundle\Event\LeadBuildSearchEvent` | `__construct()` (`string $string`, `string $command`); `setString()` (`string $string`); `getString()` and `getCommand()` now return `string` and the `protected` properties are typed, so subclasses must declare matching types |
    | `Mautic\LeadBundle\Event\LeadListFiltersChoicesEvent` | `addChoice()` (`string $object`, `string $choiceKey`) |
    | `Mautic\LeadBundle\Event\LeadTimelineEvent` | `addEventType()` (`string $eventTypeKey`); `addToCounter()` (`string $eventType`, `array\|int $count`); `isApplicable()` (`string $eventType`); `subtractFromCounter()` (`int $count`) |
    | `Mautic\LeadBundle\Event\PointsChangeEvent` | `__construct()` (`int $old`, `int $new`) |
    | `Mautic\LeadBundle\Helper\CustomFieldHelper` | `fixValueType()` (`\DateTimeInterface\|array\|string\|int\|float\|bool\|null $value`), now returns `\DateTimeInterface\|array\|string\|int\|float\|bool\|null` |
    | `Mautic\LeadBundle\Helper\CustomFieldValueHelper` | `normalize()` (`\DateTimeInterface\|array\|string\|int\|float\|bool\|null $value`) |
    | `Mautic\LeadBundle\Model\FieldModel` | `getLookupResults()` (`int $limit`); `reorderFieldsByList()` (`int $start`) |
    | `Mautic\LeadBundle\Model\ImportModel` | `getImportedRowsLineChartData()` (`string $unit`); `isEmptyCsvRow()` (`array $row`); `process()` (`int $limit`) |
    | `Mautic\LeadBundle\Model\LeadModel` | `getLookupResults()` (`string $type`) |
    | `Mautic\LeadBundle\Model\ListModel` | `addLead()` (`int $searchListLead`); `getSegmentsWithDependenciesOnSegment()` (`string $returnProperty`) |
    | `Mautic\LeadBundle\Segment\Decorator\Date\Other\DateDefault` | `__construct()` (`?string $originalValue`) |
    | `Mautic\LeadBundle\Segment\Decorator\Date\Other\DateRelativeInterval` | `__construct()` (`array\|string $originalValue`) |
    | `Mautic\LeadBundle\Segment\Query\Expression\ExpressionBuilder` | `func()` (`string $func`) |
    | `Mautic\LeadBundle\Segment\Query\QueryBuilder` | `addJoinCondition()` (`string $alias`); `addLogic()` (`string $glue`); `getTableAlias()` (`?string $joinType`); `isJoinTable()` (`string $table`) |
    | `Mautic\LeadBundle\Services\ContactSegmentFilterDictionary` | `getFilter()` (`string $filterKey`); `getFilterProperty()` (`string $filterKey`, `string $property`) |
    | `Mautic\NotificationBundle\Entity\NotificationRepository` | `upCount()` (`string $type`, `int $increaseBy`) |
    | `Mautic\NotificationBundle\Model\NotificationModel` | `createStatEntry()` (`?string $source`) |
    | `Mautic\PageBundle\Entity\HitRepository` | `getEmailClickthroughHitCount()` (`int $code`) |
    | `Mautic\PageBundle\Entity\PageRepository` | `upHitCount()` (`int $increaseBy`) |
    | `Mautic\PageBundle\Entity\RedirectRepository` | `upHitCount()` (`int $increaseBy`) |
    | `Mautic\PageBundle\Entity\TrackableRepository` | `getCount()` (`string $channel`, `string $countColumn`); `upHitCount()` (`int $increaseBy`) |
    | `Mautic\PageBundle\Model\TrackableModel` | `getTrackableByUrl()` (`string $channel`); `getTrackableList()` (`string $channel`) |
    | `Mautic\PageBundle\Model\VideoModel` | `hitVideo()` (`string $code`) |
    | `Mautic\PluginBundle\Entity\IntegrationEntityRepository` | `findLeadsToCreate()` (`int\|false $limit`, `string $internalEntity`); `findLeadsToDelete()` (`string $internalEntity`); `findLeadsToUpdate()` (`string $integration`, `string $internalEntity`, `string $leadFields`, `int\|false $limit`); `getIntegrationEntityByLead()` (`?string $integration`); `getIntegrationsEntityId()` (`string $integration`, `?string $integrationEntity`, `string $internalEntity`, `int $start`, `int $limit`); `markAsDeleted()` (`string $integration`, `string $internalEntityType`); `updateErrorLeads()` (`string $internalEntity`) |
    | `Mautic\PluginBundle\Exception\ApiErrorException` | `__construct()` (`string $message`, `int $code`) |
    | `Mautic\PluginBundle\Integration\AbstractIntegration` | `cleanPushData()` (`string $fieldType`); `createIntegrationEntity()` (`string $integrationEntity`, `bool $persist`); `getLastSyncDate()` (`bool $ignoreEntityChanges`); `getLeadDoNotContact()` (`string $channel`); `getRequiredFields()` (`string $fieldType`); `makeRequest()` (`string $method`); `matchFieldName()` (`string $subfield`); `mergeApiKeys()` (`bool $return`); `parseCallbackResponse()` (`bool $postAuthorization`) |
    | `Mautic\PointBundle\Model\PointModel` | `triggerAction()` (`string $type`) |
    | `Mautic\ReportBundle\Crate\ReportDataResult` | `getType()` (`string $column`) |
    | `Mautic\ReportBundle\Event\ReportBuilderEvent` | `addGraph()` (`string $context`, `string $type`, `string $graphId`); `addTable()` (`string $context`, `?string $group`); `getCategoryColumns()` (`string $prefix`); `getIpColumn()` (`string $prefix`); `getLeadColumns()` (`string $prefix`); `getStandardColumns()` (`?string $idLink`) |
    | `Mautic\ReportBundle\Event\ReportGeneratorEvent` | `getFilterValues()` (`string $column`) |
    | `Mautic\ReportBundle\Model\CsvExporter` | `export()` (`?int $page`) |
    | `Mautic\ReportBundle\Model\ExportHandler` | `getHandler()` (`string $fileName`) |
    | `Mautic\ReportBundle\Model\ExportResponse` | `setResponseHeaders()` (`string $fileName`) |
    | `Mautic\ReportBundle\Model\ReportModel` | `buildAvailableReports()` (`string $context`); `getTableData()` (`string $context`) |
    | `Mautic\ReportBundle\Scheduler\Date\DateBuilder` | `getPreviewDays()` (`bool $isScheduled`, `string $scheduleUnit`, `string $scheduleDay`, `string $scheduleMonthFrequency`) |
    | `Mautic\ReportBundle\Scheduler\Model\SendSchedule` | `send()` (`string $csvFilePath`) |
    | `Mautic\ReportBundle\Scheduler\Option\ExportOption` | `__construct()` (`int\|string\|null $reportId`) |
    | `Mautic\SmsBundle\Entity\SmsRepository` | `upCount()` (`string $type`, `int $increaseBy`) |
    | `Mautic\SmsBundle\Exception\NumberNotFoundException` | `__construct()` (`string $number`) |
    | `Mautic\SmsBundle\Sms\TransportChain` | `addTransport()` (`string $alias`, `string $translatableAlias`, `string $integrationAlias`) |
    | `Mautic\StageBundle\Entity\StageRepository` | `getStages()` (`string $id`) |
    | `Mautic\StatsBundle\Aggregate\Calculator` | `getCountsByHour()` (`string $labelFormat`); `getSumsByDay()` (`string $labelFormat`); `getSumsByMonth()` (`string $labelFormat`); `getSumsByWeek()` (`string $labelFormat`); `getSumsByYear()` (`string $labelFormat`) |
    | `Mautic\StatsBundle\Aggregate\Collection\DAO\StatDAO` | `addStat()` (`int $value`) |
    | `Mautic\StatsBundle\Aggregate\Collection\DAO\StatsDAO` | `getYear()` (`int $year`) |
    | `Mautic\UserBundle\Model\UserModel` | `getLookupResults()` (`string $type`) |
    | `Mautic\UserBundle\Security\Provider\UserProvider` | `saveUser()` (`bool $createIfNotExists`) |
    | `Mautic\WebhookBundle\Model\WebhookModel` | `killWebhook()` (`string $reason`) |

- Controller methods across bundles now declare native scalar parameter types based on their docblock and the values their routes and callers pass. Callers in files with `declare(strict_types=1)` that pass another type (e.g. an integer to a `string` id) now get a `TypeError` - cast the argument to the new type. Plugin controllers that extend these classes and override one of these methods must keep the override compatible - drop the parameter type or use the parent's (or a wider) type. For actions that take an `int|string` `$objectId`, pass an integer or string ID. Passing `null` now throws a `TypeError` even without strict typing.

    | Class | Method | New parameter types |
    | --- | --- | --- |
    | `Mautic\ApiBundle\Controller\ClientController` | `newAction()` (`$objectId`) | `int\|string` |
    | `Mautic\CampaignBundle\Controller\CampaignController` | `contactsAction()` (`$objectId`) | `int\|string` |
    | `Mautic\CampaignBundle\Controller\SourceController` | `newAction()` (`$objectId`) | `int\|string` |
    | `Mautic\CategoryBundle\Controller\CategoryController` | `executeCategoryAction()` (`$objectId`, `$objectModel`) | `int\|string`, `string` |
    | `Mautic\ChannelBundle\Controller\MessageController` | `contactsAction()` (`$objectId`) | `int\|string` |
    | `Mautic\CoreBundle\Controller\AbstractStandardFormController` | `getTemplateName()` (`$file`), `getTranslatedString()` (`$string`), `viewStandard()` (`$itemName`) | `string` |
    | `Mautic\CoreBundle\Controller\CommonController` | `forwardWithPost()` (`$controller`), `addFlashMessage()` (`$level`, `$domain`) | `string`, `string`, `string\|false\|null` |
    | `Mautic\DashboardBundle\Controller\DashboardController` | `widgetAction()` (`$widgetId`), `applyDashboardFileAction()` (`$file`) | `int\|string`, `?string` |
    | `Mautic\EmailBundle\Controller\EmailController` | `contactsAction()`, `winnerAction()`, `sendAction()`, `sendExampleAction()` (`$objectId`) | `int\|string` |
    | `Mautic\EmailBundle\Controller\EmailGraphStatsController` | `viewAction()` (`$objectId`) | `int\|string` |
    | `Mautic\FormBundle\Controller\ResultController` | `exportAction()` (`$objectId`) | `int\|string` |
    | `Mautic\FormBundle\Controller\ResultController` | `exportAction()` (`$format`) | `string` |
    | `Mautic\LeadBundle\Controller\Api\LeadApiController` | `applyUtmTagsAction()` (`$method`) | `string` |
    | `Mautic\LeadBundle\Controller\LeadController` | `emailAction()` (`$objectId`) | `int\|string` |
    | `Mautic\LeadBundle\Controller\NoteController` | `executeNoteAction()` (`$objectId`) | `int\|string` |
    | `Mautic\NotificationBundle\Controller\MobileNotificationController` | `contactsAction()` (`$objectId`) | `int\|string` |
    | `Mautic\NotificationBundle\Controller\NotificationController` | `contactsAction()` (`$objectId`) | `int\|string` |
    | `Mautic\PageBundle\Controller\PageController` | `resultsAction()`, `exportAction()` (`$objectId`) | `int\|string` |
    | `Mautic\PageBundle\Controller\PageController` | `exportAction()` (`$format`) | `string` |
    | `Mautic\PluginBundle\Controller\PluginController` | `configAction()` (`$activeTab`) | `string` |
    | `Mautic\ReportBundle\Controller\ReportController` | `viewAction()`, `exportAction()` (`$objectId`) | `int\|string` |
    | `Mautic\ReportBundle\Controller\ReportController` | `exportAction()` (`$format`), `downloadAction()` (`$format`) | `string` |
    | `Mautic\SmsBundle\Controller\SmsController` | `contactsAction()` (`$objectId`) | `int\|string` |
    | `MauticPlugin\MauticFocusBundle\Controller\FocusController` | `indexAction()` (`$page`) | `int` |
    | `MauticPlugin\MauticFullContactBundle\Controller\FullContactController` | `lookupPersonAction()`, `lookupCompanyAction()` (`$objectId`) | `string` |
    | `MauticPlugin\MauticTagManagerBundle\Controller\TagController` | `indexAction()` (`$page`) | `int` |

- Methods across several bundles now declare native `array` parameter types based on the values their callers pass. Callers that pass a value of another type (e.g. a single id instead of an array of ids) now get a `TypeError` - wrap the value in an array. Plugins that extend these classes and override one of these methods must keep the override compatible - drop the parameter type or use the parent's (or a wider) type.

    | Class | Method | New parameter types |
    | --- | --- | --- |
    | `Mautic\CampaignBundle\EventCollector\Accessor\Event\AbstractEventAccessor` | `getProperty()` (`$default`) | `?array` |
    | `Mautic\CampaignBundle\Model\CampaignModel` | `setLeadSources()` (`$deletedSources`) | `array` |
    | `Mautic\CoreBundle\Entity\CommonEntity` | `addChange()` (`$value`) | `array` |
    | `Mautic\LeadBundle\Entity\Lead` | `setSocialCache()` (`$cache`) | `array` |
    | `Mautic\LeadBundle\Segment\Query\Expression\ExpressionBuilder` | `between()` (`$arr`) | `array` |
    | `Mautic\PageBundle\Entity\HitRepository` | `getEmailClickthroughHitCount()` (`$emailIds`) - a single id is no longer wrapped automatically | `array` |
    | `Mautic\PageBundle\Entity\PageRepository` | `checkPageUniqueAlias()` (`$ignoreIds`) | `array` |
    | `Mautic\PageBundle\Model\PageModel` | `getDeviceGranularityData()` (`$filters`) | `array` |
    | `Mautic\PluginBundle\Integration\AbstractIntegration` | `populateCompanyData()` (`$config`), `getLeadDoNotContactByDate()` (`$params`) | `array` |
    | `Mautic\WebhookBundle\Model\WebhookModel` | `queueWebhooksByType()`, `queueWebhook()` (`$payload`) | `array` |

- Helper methods across bundles now declare native scalar parameter types based on their docblock and the literal values their callers pass. Callers that pass `null` to a non-nullable parameter, or another type from a file with `declare(strict_types=1)` (e.g. an integer to a `string` parameter), now get a `TypeError` - cast the argument to the new type. Plugins that implement `RandomHelperInterface` or extend these classes and override one of these methods must keep the override compatible - drop the parameter type or use the parent's (or a wider) type; an override of `PieChart::buildFullLabel()` or `SeriesPieChart::buildFullLabel()` must also return `string`.

    | Class | Method | New parameter types |
    | --- | --- | --- |
    | `Mautic\CoreBundle\Doctrine\Helper\ColumnSchemaHelper` | `setName()` (`$table`) | `string` |
    | `Mautic\CoreBundle\Helper\BundleHelper` | `getBundleConfig()` (`$configKey`) | `string` |
    | `Mautic\CoreBundle\Helper\Chart\AbstractChart` | `truncate()` (`$length`, `$append`) | `int`, `string` |
    | `Mautic\CoreBundle\Helper\Chart\BarChart` | `setDataset()` (`$order`), `generateColors()` (`$datasetId`) | `?int`, `int` |
    | `Mautic\CoreBundle\Helper\Chart\PieChart` | `setDataset()` (`$value`), `buildFullLabel()` (`$label`, `$value`, returns `string`) | `int`, `string`, `int` |
    | `Mautic\CoreBundle\Helper\Chart\SeriesPieChart` | `buildFullLabel()` (`$label`, `$value`, returns `string`) | `string`, `int` |
    | `Mautic\CoreBundle\Helper\ClickthroughHelper` | `decodeArrayFromUrl()` (`$string`) | `string` |
    | `Mautic\CoreBundle\Helper\ColorHelper` | `toRgba()` (`$alpha`) | `float\|int` |
    | `Mautic\CoreBundle\Helper\CoreParametersHelper` | `get()` (`$name`) | `string` |
    | `Mautic\CoreBundle\Helper\DateTimeHelper` | `toLocalString()` (`$format`), `getDiff()` (`$format`), `buildInterval()` (`$interval`, `$unit`), `modify()` (`$string`), `validateMysqlDateTimeUnit()` (`$unit`) | `?string`, `?string`, `int`, `string`, `string`, `string` |
    | `Mautic\CoreBundle\Helper\FileHelper` | `convertPHPSizeToBytes()` (`$sSize`) | `string` |
    | `Mautic\CoreBundle\Helper\InputHelper` | `email()` (`$value`), `transliterate()` (`$value`) | `string`, `?string` |
    | `Mautic\CoreBundle\Helper\Language\Installer` | `install()` (`$languageCode`) | `string` |
    | `Mautic\CoreBundle\Helper\PathsHelper` | `getSystemPath()` (`$name`) | `string` |
    | `Mautic\CoreBundle\Helper\PhoneNumberHelper` | `formatDelimitedNational()` (`$delimiter`) | `string` |
    | `Mautic\CoreBundle\Helper\RandomHelper\RandomHelperInterface` | `generate()` (`$length`, `$charlist`) | `int`, `string` |
    | `Mautic\CoreBundle\Helper\SearchStringHelper` | `parseSearchString()` (`$input`) | `string` |
    | `Mautic\CoreBundle\Helper\Serializer` | `decode()` (`$serializedString`) | `string` |
    | `Mautic\CoreBundle\Helper\UpdateHelper` | `fetchPackage()` (`$package`) | `string` |
    | `Mautic\CoreBundle\Helper\UrlHelper` | `getUrlsFromPlaintext()` (`$text`), `isValidUrl()` (`$url`) | `string` |
    | `Mautic\CoreBundle\Twig\Helper\AssetsHelper` | `getOverridableUrl()`, `getUrl()` (`$path`), `addScript()` (`$location`, `$name`), `addScriptDeclaration()` (`$script`, `$location`), `addCustomDeclaration()` (`$declaration`, `$location`), `outputScripts()` (`$location`), `includeScript()` (`$onLoadCallback`, `$alreadyLoadedCallback`), `getCountryFlag()` (`$class`) | `string`, `?string` for `$name` |
    | `Mautic\CoreBundle\Twig\Helper\ButtonHelper` | `renderButtons()` (`$dropdownHtml`, `$closingDropdownHtml`) | `string` |
    | `Mautic\CoreBundle\Twig\Helper\FormatterHelper` | `_()` (`$type`, `$round`), `arrayToString()` (`$delimiter`), `simpleArrayToHtml()` (`$delimeter`), `simpleCsvToArray()` (`$type`, now defaults to `'string'`) | `string`, `int`, `string`, `string`, `string` |
    | `Mautic\CoreBundle\Twig\Helper\GravatarHelper` | `getImage()` (`$size`) | `string` |
    | `Mautic\DynamicContentBundle\Helper\DynamicContentHelper` | `getDwcsBySlotName()` (`$slotName`, `$publishedOnly`) | `string`, `bool` |
    | `Mautic\EmailBundle\Helper\EmailValidator` | `validate()` (`$address`), `doPluginValidation()` (`$address`) | `?string`, `string` |
    | `Mautic\EmailBundle\Helper\MailHelper` | `queue()` (`$returnMode`), `attachFile()` (`$contentType`), `setBody()` (`$contentType`) | `string`, `?string`, `string` |
    | `Mautic\EmailBundle\Stats\Helper\AbstractHelper` | `limitQueryToCreator()` (`$emailIdColumn`) | `string` |
    | `Mautic\FormBundle\Helper\FormFieldHelper` | `populateField()` (`$formName`) | `string` |
    | `Mautic\FormBundle\Helper\FormUploader` | `getCompleteFilePath()` (`$fileName`) | `string` |
    | `Mautic\LeadBundle\Helper\CustomFieldHelper` | `fixValueType()` (`$type`) | `string` |
    | `Mautic\LeadBundle\Helper\CustomFieldValueHelper` | `normalize()` (`$type`) | `?string` |
    | `Mautic\PageBundle\Helper\TrackingHelper` | `displayInitCode()` (`$service`) | `string` |
    | `Mautic\PluginBundle\Helper\Cleaner` | `clean()` (`$fieldType`) | `string` |
    | `Mautic\PluginBundle\Helper\IntegrationHelper` | `getIntegrationObjects()` (`$alphabetical`, `$publishedOnly`), `getIntegrationObject()` (`$name`), `getSocialProfileUrlRegex()` (`$find`), `getUserProfiles()` (`$refresh`, `$persistLead`, `$returnSettings`), `clearIntegrationCache()` (`$integration`) | `bool`, `string`, `bool`, `bool`, `string\|false` |
    | `Mautic\StatsBundle\Aggregate\Helper\CalculatorHelper` | `getWeekLabel()` (`$labelFormat`) | `string` |
    | `MauticPlugin\MauticFullContactBundle\Helper\LookupHelper` | `lookupContact()`, `lookupCompany()` (`$notify`, `$checkAuto`) | `bool` |

- Public methods across several bundles now carry native `array` parameter types for `$parameters` arguments instead of docblock-only types. Plugins that extend these classes and override these methods must keep their overrides compatible - either drop the parameter type or use the parent's type (or a wider one). Callers that pass a value of another type (e.g. `null` to a non-nullable `array` parameter) now hit a `TypeError`.

    | Class | Method | New parameter types |
    | --- | --- | --- |
    | `PluginBundle\Integration\AbstractIntegration` | `makeRequest()` (`$parameters`) | `array` |
    | `PluginBundle\Integration\AbstractIntegration` | `prepareRequest()` (`$parameters`) | `array` |
    | `ApiBundle\Controller\CommonApiController` | `prePopulateForm()` (`$parameters`) | `array` |
    | `ApiBundle\Controller\CommonApiController` | `preSaveEntity()` (`$parameters`) | `array` |
    | `ApiBundle\Controller\CommonApiController` | `processForm()` (`$parameters`) | `?array` |
    | `ApiBundle\Controller\CommonApiController` | `processBatchForm()` (`$params`) | `?array` |
    | `ApiBundle\Controller\FetchCommonApiController` | `getBatchEntities()` (`$parameters`) | `array` |
    | `CoreBundle\Entity\CommonRepository` | `parseSearchFilters()` (`&$parameters`) | `array` |
    | `PluginBundle\Helper\oAuthHelper` | `getAuthorizationHeader()` (`$parameters`) | `array` |
    | `FormBundle\Entity\Field` | `setCustomParameters()` (`$customParameters`) | `array` |
    | `LeadBundle\Segment\Query\QueryBuilder` | `setParametersPairs()` (`$parameters`, `$filterParameters`) | `array\|string`, `array\|string\|bool\|null` |
    | `LeadBundle\Controller\FrequencyRuleTrait` | `getFrequencyRuleForm()` (`&$viewParameters`) | `array` |
    | `LeadBundle\Controller\Api\CustomFieldsApiControllerTrait` | `setCustomFieldValues()` (`$parameters`) | `array` |

- The constructor of `Mautic\PluginBundle\Helper\oAuthHelper` now requires `Mautic\PluginBundle\Integration\AbstractIntegration` instead of `Mautic\PluginBundle\Integration\UnifiedIntegrationInterface` for `$integration`. `UnifiedIntegrationInterface` declares no methods, and the helper calls `getClientIdKey()`, `getClientSecretKey()`, `getDecryptedApiKeys()`, `getAuthTokenKey()` and `getAuthCallbackUrl()`, which only `AbstractIntegration` provides. An integration that implemented these methods itself without extending `AbstractIntegration` now fails with a `TypeError`. Migrate it to IntegrationsBundle.

- Methods in `Mautic\PluginBundle\Integration\AbstractIntegration` and `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration` that documented `@return array` now declare a native `array` return type. Most third-party integrations extend one of these classes, so if yours overrides one of the methods below, add the `array` return type to the override, otherwise PHP fails with "Declaration of X::method() must be compatible with AbstractIntegration::method(): array":

    | Class | Methods |
    | --- | --- |
    | `AbstractIntegration` | `encryptApiKeys()`, `decryptApiKeys()`, `getSecretKeys()`, `getRefreshTokenKeys()`, `getRequiredKeyFields()`, `prepareRequest()`, `cleanUpFields()`, `getRequiredFields()`, `populateLeadData()`, `populateCompanyData()`, `populateMauticLeadData()`, `matchUpData()`, `getFormNotes()`, `getFormDisplaySettings()`, `getFormLeadFields()`, `getFormCompanyFields()`, `dispatchIntegrationKeyEvent()`, `formatMatchedFields()` |
    | `CrmAbstractIntegration` | `getFormFieldsByObject()`, `getPriorityFieldsForMautic()`, `getPriorityFieldsForIntegration()`, `getFieldsByPriority()`, `cleanPriorityFields()`, `prepareFieldsForPush()` |

- Further methods that documented `@return array` now declare a native `array` (or `?array`) return type. If you extend one of these classes or implement the interface and override the method, add the matching return type to the override, otherwise PHP fails with an incompatible-declaration error:

    | Class or interface | Method | Return type |
    | --- | --- | --- |
    | `Mautic\CoreBundle\Helper\ThemeHelperInterface` / `ThemeHelper` | `getInstalledThemes()` | `array` |
    | `Mautic\CoreBundle\Controller\AbstractStandardFormController` | `getIndexItems()` | `array` |
    | `Mautic\PluginBundle\Integration\AbstractIntegration` | `mergeApiKeys()` | `?array` |
    | `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration` | `getSyncTimeframeDates()` | `array` |
    | `Mautic\CoreBundle\Entity\IpAddress` | `getIpDetails()` | `?array` |
    | `Mautic\DynamicContentBundle\Entity\DynamicContent` | `getUtmTags()` | `?array` |
    | `Mautic\EmailBundle\Entity\Stat` | `getTokens()` | `?array` |
    | `Mautic\LeadBundle\Entity\Import` | `getProperties()` | `?array` |
    | `Mautic\LeadBundle\Entity\LeadEventLog` | `getProperties()` | `?array` |
    | `Mautic\PointBundle\Entity\TriggerEvent` | `getChanges()` | `?array` |
    | `Mautic\ReportBundle\Entity\Report` | `getSettings()` | `?array` |
    | `Mautic\UserBundle\Entity\Role` | `getRawPermissions()` | `?array` |

- The following overridable methods no longer pass the listed parameters by reference. Remove `&` from the corresponding parameters in plugin overrides to avoid incompatible-declaration errors:

    | Class | Methods | Parameters no longer passed by reference |
    | --- | --- | --- |
    | `Mautic\PluginBundle\Integration\AbstractIntegration` | `appendToForm()` | `$builder` |
    | `Mautic\CoreBundle\Security\Permissions\AbstractPermissions` | `addCustomFormFields()`, `addStandardFormFields()`, `addManageFormFields()`, `addExtendedFormFields()` | `$builder` |
    | `Mautic\CoreBundle\Security\Permissions\AbstractPermissions` | `parseForJavascript()` | `$perms` |
    | `Mautic\ApiBundle\Controller\CommonApiController` | `prePopulateForm()` | `$entity` |
    | `Mautic\CoreBundle\Entity\CommonRepository` | `getIdsExpr()` | `$queryBuilder` |
    | `Mautic\CoreBundle\Model\FormModel`, `Mautic\LeadBundle\Model\LeadModel` | `dispatchBatchEvent()` | `$entitiesBatchParams` |
    | `Mautic\EmailBundle\Model\EmailModel` | `limitQueryToCreator()` | `$q` |
    | `Mautic\CoreBundle\Helper\Chart\AbstractChart` | `addOneUnitMinusOneSec()` | `$date` |

    Object mutations still affect the same object, but reassigning these parameters no longer replaces the caller's variable. Changes to the arrays in `parseForJavascript()` and `dispatchBatchEvent()` no longer propagate to the caller through a reference. Use the return value of `addOneUnitMinusOneSec()`, especially when passing a `DateTimeImmutable`.

- Additional extension points now declare native parameter types. Keep plugin overrides compatible by accepting the parent's type or a wider type. Update callers that pass values outside these types:

    | Class or trait | Method | New parameter types |
    | --- | --- | --- |
    | `Mautic\CoreBundle\Entity\CommonRepository` | `buildWhereClauseFromArray()` | `?Doctrine\ORM\Query\Expr\Composite $expr = null` |
    | `Mautic\CoreBundle\Entity\TranslationEntityTrait` | `getAccumulativeTranslationCount()` | `string $getter`, `?Mautic\CoreBundle\Entity\TranslationEntityInterface $variantParent = null` |
    | `Mautic\CoreBundle\Controller\AbstractStandardFormController` | `getUpdateSelectParams()` | `string $updateSelect`, `object $entity`, `string $nameMethod = 'getName'`, `string $groupMethod = 'getLanguage'` |
    | `Mautic\CoreBundle\Controller\AbstractStandardFormController` | `indexStandard()` | `?int $page = null` |
    | `Mautic\CoreBundle\Security\Permissions\AbstractPermissions` | `isGranted()` | `array $userPermissions` |
    | `Mautic\CoreBundle\Security\Permissions\AbstractPermissions` | `addStandardFormFields()`, `addManageFormFields()`, `addExtendedFormFields()` | `array $data` |
    | `Mautic\CoreBundle\Security\Permissions\AbstractPermissions` | `addStandardPermissions()`, `addExtendedPermissions()`, `addStandardFormFields()`, `addExtendedFormFields()` | `bool $includePublish = true` |
    | `Mautic\CoreBundle\Security\Permissions\AbstractPermissions` | `analyzePermissions()` | `bool $isSecondRound = false` |

- Additional methods now declare native return types. Plugin overrides and interface implementations must declare a compatible return type:

    | Class or trait | Method | Return type |
    | --- | --- | --- |
    | `Mautic\CoreBundle\Entity\TranslationEntityTrait` | `getAccumulativeTranslationCount()` | `int` |
    | `Mautic\LeadBundle\Controller\LeadAccessTrait` | `checkLeadAccess()` | `Symfony\Component\HttpFoundation\Response\|Mautic\LeadBundle\Entity\Lead` |
    | `Mautic\CampaignBundle\Entity\LeadEventLog` | `getLead()` | `?Mautic\LeadBundle\Entity\Lead` |
    | `Mautic\CampaignBundle\Entity\LeadEventLog` | `getCampaign()` | `?Mautic\CampaignBundle\Entity\Campaign` |
    | `Mautic\CampaignBundle\Entity\LeadEventLog` | `getIpAddress()` | `?Mautic\CoreBundle\Entity\IpAddress` |
    | `Mautic\CampaignBundle\Entity\Event` | `getCampaign()` | `?Mautic\CampaignBundle\Entity\Campaign` |
    | `Mautic\EmailBundle\Event\EmailSendEvent` | `getPlainText()`, `getSubject()` | `?string` |
    | `Mautic\LeadBundle\Entity\Lead` | `getManipulator()` | `?Mautic\LeadBundle\DataObject\LeadManipulator` |
    | `Mautic\CoreBundle\Doctrine\QueryFormatter\AbstractFormatter` | `createFormatter()` | `self` (`AbstractFormatter`) |
    | `Mautic\CoreBundle\Controller\AbstractStandardFormController` | `getControllerBase()`, `getTemplateName()`, `getTranslatedString()` | `string` |
    | `Mautic\CoreBundle\IpLookup\AbstractLocalDataLookup` | `getConfigFormService()` | `string` |
    | `Mautic\CoreBundle\IpLookup\AbstractLocalDataLookup` | `getDataDir()` | `?string` |
    | `Mautic\CoreBundle\IpLookup\AbstractMaxmindLookup` | `getAttribution()` | `string` |
    | `Mautic\CoreBundle\IpLookup\AbstractMaxmindLookup` | `getUrl()` | `string` |
    | `Mautic\LeadBundle\Segment\Decorator\Date\Day\DateDayAbstract` | `getModifierForBetweenRange()` | `string` |
    | `Mautic\LeadBundle\Segment\Decorator\Date\Day\DateDayAbstract` | `getOperatorForBetweenRange()` | `string` |
    | `Mautic\LeadBundle\Segment\Decorator\Date\Month\DateMonthAbstract` | `getModifierForBetweenRange()` | `string` |
    | `Mautic\LeadBundle\Segment\Decorator\Date\Month\DateMonthAbstract` | `getOperatorForBetweenRange()` | `string` |
    | `Mautic\LeadBundle\Segment\Decorator\Date\Week\DateWeekAbstract` | `getModifierForBetweenRange()` | `string` |
    | `Mautic\LeadBundle\Segment\Decorator\Date\Week\DateWeekAbstract` | `getOperatorForBetweenRange()` | `string` |
    | `Mautic\LeadBundle\Segment\Decorator\Date\Year\DateYearAbstract` | `getModifierForBetweenRange()` | `string` |
    | `Mautic\LeadBundle\Segment\Decorator\Date\Year\DateYearAbstract` | `getOperatorForBetweenRange()` | `string` |

- Use the return types listed below in place of the previous untyped declarations. Implementations and overrides must declare a compatible return type, otherwise PHP raises an incompatible-signature error: `Mautic\CoreBundle\Helper\Chart\ChartInterface::render(): array`, `Mautic\IntegrationsBundle\Sync\SyncService\SyncServiceInterface::processIntegrationSync(): void`, `Mautic\LeadBundle\Tracker\Service\DeviceTrackingService\DeviceTrackingServiceInterface::clearTrackingCookies(): void`, `Mautic\LeadBundle\Segment\Decorator\Date\DateOptionAbstract::modifyBaseDate(): void`, `Mautic\CoreBundle\Doctrine\AbstractMauticMigration::suppressNoSQLStatementError(): void`, `Mautic\CoreBundle\EventListener\CommonStatsSubscriber::addRestrictedRepostories(): static`, `Mautic\CoreBundle\EventListener\CommonStatsSubscriber::addContactRestrictedRepositories(): static`, `Mautic\CoreBundle\Helper\AbstractFormFieldHelper::parseChoiceList(): array`, `Mautic\CoreBundle\Helper\Chart\ChartQuery::modifyCountQuery(): Mautic\CoreBundle\Doctrine\Query\QueryBuilder`, `Mautic\LeadBundle\Controller\ImportController::getLineCountLimit(): ?int`, `Mautic\PageBundle\Helper\TrackingHelper::getAnonymizeIp(): bool` and `Mautic\DashboardBundle\Event\WidgetFormEvent::getForm(): ?array`.
- `Mautic\CoreBundle\Entity\VariantEntityInterface` and `VariantEntityTrait` now declare `getVariantStartDate(): ?\DateTimeInterface` and `setVariantStartDate(?\DateTimeInterface $variantStartDate): static`. The date getter's return type and setter's parameter type were previously `mixed`. Update implementations and overrides accordingly; pass a mutable `DateTimeInterface` or `null`, not a `DateTimeImmutable` or another value.
- Setters of string entity columns now declare a native `?string` parameter (previously untyped or `@param mixed`). Callers in files with `declare(strict_types=1)` that pass a non-string value (e.g. an integer) now get a `TypeError`; pass a string (`null` only where the column is nullable):
    - `Mautic\AssetBundle\Entity\Download::setSource()`
    - `Mautic\CoreBundle\Entity\FormEntity::setModifiedByUser()`
    - `Mautic\CoreBundle\Entity\FormEntity::setCheckedOutByUser()`
    - `Mautic\EmailBundle\Entity\Copy::setSubject()`
    - `Mautic\EmailBundle\Entity\Email::setFromAddress()`
    - `Mautic\EmailBundle\Entity\Email::setFromName()`
    - `Mautic\EmailBundle\Entity\Email::setReplyToAddress()`
    - `Mautic\EmailBundle\Entity\Email::setBccAddress()`
    - `Mautic\EmailBundle\Entity\Email::setEmailType()`
    - `Mautic\FormBundle\Entity\Field::setLeadField()`
    - `Mautic\FormBundle\Entity\Form::setTemplate()`
    - `Mautic\LeadBundle\Entity\Lead::setTitle()`
    - `Mautic\LeadBundle\Entity\Lead::setFirstname()`
    - `Mautic\LeadBundle\Entity\Lead::setLastname()`
    - `Mautic\LeadBundle\Entity\Lead::setPosition()`
    - `Mautic\LeadBundle\Entity\Lead::setPhone()`
    - `Mautic\LeadBundle\Entity\Lead::setMobile()`
    - `Mautic\LeadBundle\Entity\Lead::setAddress1()`
    - `Mautic\LeadBundle\Entity\Lead::setAddress2()`
    - `Mautic\LeadBundle\Entity\Lead::setCity()`
    - `Mautic\LeadBundle\Entity\Lead::setState()`
    - `Mautic\LeadBundle\Entity\Lead::setZipcode()`
    - `Mautic\LeadBundle\Entity\Lead::setCountry()`
    - `Mautic\LeadBundle\Entity\Lead::setCompany()` - it stores the company name, so pass `$company->getName()` instead of a `Company` entity
    - `Mautic\LeadBundle\Entity\Lead::setEmail()`
    - `Mautic\LeadBundle\Entity\LeadDevice::setDevice()`
    - `Mautic\LeadBundle\Entity\LeadDevice::setDeviceModel()`
    - `Mautic\LeadBundle\Entity\LeadField::setGroup()`
    - `Mautic\NotificationBundle\Entity\Stat::setTrackingHash()`
    - `Mautic\NotificationBundle\Entity\Stat::setSource()`
    - `Mautic\PageBundle\Entity\Page::setCustomHtml()`
    - `Mautic\PluginBundle\Entity\Plugin::setDescription()`
    - `Mautic\PluginBundle\Entity\Plugin::setVersion()`
    - `Mautic\PluginBundle\Entity\Plugin::setAuthor()`
    - `Mautic\PointBundle\Entity\Trigger::setColor()`
    - `Mautic\ReportBundle\Entity\Report::setDescription()`
    - `MauticPlugin\MauticFocusBundle\Entity\Focus::setDescription()`
    - `MauticPlugin\MauticFocusBundle\Entity\Focus::setName()`
    - `MauticPlugin\MauticFocusBundle\Entity\Focus::setType()`
    - `MauticPlugin\MauticFocusBundle\Entity\Focus::setStyle()`
    - `MauticPlugin\MauticFocusBundle\Entity\Focus::setWebsite()`
    - `MauticPlugin\MauticFocusBundle\Entity\Focus::setCache()`
    - `MauticPlugin\MauticFocusBundle\Entity\Stat::setType()`
- Setters of JSON/array entity columns now declare a native `array` parameter (previously `@param mixed`). Passing `null` or any other non-array value now throws a `TypeError`; pass an array (`[]` for empty): `Mautic\NotificationBundle\Entity\Stat::setTokens()`, `Mautic\NotificationBundle\Entity\Stat::setClickDetails()`, `Mautic\PluginBundle\Entity\Integration::setSupportedFeatures()` and `Mautic\PluginBundle\Entity\Integration::setFeatureSettings()`.
- Setters of boolean entity columns now declare a native `?bool` parameter (previously untyped): `Mautic\FormBundle\Entity\Field::setSaveResult()`, `Mautic\FormBundle\Entity\Field::setIsAutoFill()`, `Mautic\FormBundle\Entity\Form::setInKioskMode()`, `Mautic\FormBundle\Entity\Form::setRenderStyle()`, `Mautic\LeadBundle\Entity\LeadField::setIsUniqueIdentifier()`, `Mautic\LeadBundle\Entity\LeadField::setIsUniqueIdentifer()`, `Mautic\LeadBundle\Entity\LeadField::setIsPubliclyUpdatable()`, `Mautic\NotificationBundle\Entity\Stat::setIsClicked()`, `Mautic\PluginBundle\Entity\Integration::setIsPublished()`, `Mautic\PluginBundle\Entity\Plugin::setIsMissing()` and `Mautic\PointBundle\Entity\Trigger::setTriggerExistingLeads()`. Callers in files with `declare(strict_types=1)` that pass a non-boolean value (e.g. `0`/`1` or `'yes'`) now get a `TypeError`; pass `true` or `false` (`null` only where the column is nullable) instead.
- Setters of integer entity columns now declare a native `?int` parameter (previously untyped): `Mautic\AssetBundle\Entity\Download::setSourceId()`, `Mautic\ChannelBundle\Entity\MessageQueue::setChannelId()`, `Mautic\LeadBundle\Entity\DoNotContact::setChannelId()`, `Mautic\NotificationBundle\Entity\Stat::setRetryCount()`, `Mautic\NotificationBundle\Entity\Stat::setSourceId()`, `Mautic\NotificationBundle\Entity\Stat::setClickCount()`, `Mautic\PageBundle\Entity\Page::setVariantHits()`, `Mautic\PointBundle\Entity\Point::setDelta()`, `Mautic\PointBundle\Entity\Trigger::setPoints()` and `MauticPlugin\MauticFocusBundle\Entity\Stat::setTypeId()`. `MauticPlugin\MauticFocusBundle\Entity\Focus::setForm()` now declares `Form|int|null`. Callers in files with `declare(strict_types=1)` that pass a numeric string (e.g. `'123'`) now get a `TypeError`, and a non-numeric string (e.g. `''` or `'abc'`) throws in any mode; cast to `int` first, or pass `null` where the column is nullable.
- Entity methods across bundles now declare native scalar parameter types (previously untyped with a `@param` docblock). Setters whose docblock was non-nullable no longer accept `null`; setters that receive `null` from forms, API payloads or models keep a nullable type. Callers that pass `null` to a non-nullable parameter, or a value of another type in files with `declare(strict_types=1)`, now get a `TypeError` - pass a value of the declared type instead. Plugins that extend these classes and override one of the methods must keep the override compatible - drop the parameter type or use the parent's (or a wider) type. Affected methods:
    - `Mautic\ApiBundle\Entity\oAuth2\Client`: `isChanged(string $prop)`, `setName(?string $name)`
    - `Mautic\AssetBundle\Entity\Download`: `setCode(int $code)`, `setTrackingId(?string $trackingId)`
    - `Mautic\CampaignBundle\Entity\Campaign`: `setDescription(?string $description)`, `addLead(?int $key)`, `setAllowRestart(?bool $allowRestart)`
    - `Mautic\CampaignBundle\Entity\Lead`: `setManuallyRemoved(bool $manuallyRemoved)`, `setManuallyAdded(bool $manuallyAdded)`, `setRotation(int $rotation)`
    - `Mautic\CampaignBundle\Entity\LeadEventLog`: `setIsScheduled(bool $isScheduled)`, `setRotation(int $rotation)`
    - `Mautic\CampaignBundle\Entity\Result\CountResult`: `__construct(?int $count, ?int $minId, ?int $maxId)`
    - `Mautic\CategoryBundle\Entity\Category`: `setTitle(?string $title)`, `setAlias(?string $alias)`, `setDescription(?string $description)`, `setColor(?string $color)`, `setBundle(string $bundle)`
    - `Mautic\ChannelBundle\Entity\Channel`: `setChannel(string $channel)`, `setChannelId(int|string|null $channelId)`, `setIsEnabled(bool $isEnabled)`
    - `Mautic\ChannelBundle\Entity\Message`: `setName(?string $name)`, `setDescription(?string $description)`
    - `Mautic\ChannelBundle\Entity\MessageQueue`: `setAttempts(int $attempts)`, `setChannel(string $channel)`, `setMaxAttempts(int $maxAttempts)`, `setPriority(int $priority)`, `setStatus(string $status)`
    - `Mautic\CoreBundle\Entity\AuditLog`: `setUserId(int $userId)`, `setObject(string $object)`, `setAction(string $action)`, `setIpAddress(string $ipAddress)`, `setBundle(string $bundle)`, `setUserName(string $userName)`
    - `Mautic\CoreBundle\Entity\FormEntity`: `setCreatedBy(User|int|null $createdBy)`, `setCreatedByUser(?string $createdByUser)`
    - `Mautic\CoreBundle\Entity\Notification`: `setType(?string $type)`, `setMessage(?string $message)`, `setIsRead(?bool $isRead)`
    - `Mautic\DashboardBundle\Entity\Widget`: `setWidth(int $width)`, `setHeight(int $height)`, `setOrdering(?int $ordering)`, `setTemplate(?string $template)`, `setErrorMessage(string $errorMessage)`, `setCached(bool $cached)`
    - `Mautic\DynamicContentBundle\Entity\DynamicContent`: `setContent(?string $content)`, `setIsCampaignBased(bool $isCampaignBased)`, `setSlotName(?string $slotName)`
    - `Mautic\EmailBundle\Entity\Email`: `setName(?string $name)`, `setDescription(?string $description)`, `setReadCount(?int $readCount)`, `setSubject(?string $subject)`, `setTemplate(?string $template)`, `setSentCount(?int $sentCount)`, `setVariantSentCount(int $variantSentCount)`, `setVariantReadCount(int $variantReadCount)`, `setPlainText(?string $plainText)`, `setCustomHtml(?string $customHtml)`
    - `Mautic\EmailBundle\Entity\Stat`: `setIsRead(bool $isRead)`, `setTrackingHash(?string $trackingHash)`, `setRetryCount(?int $retryCount)`, `setIsFailed(bool $isFailed)`, `setEmailAddress(?string $emailAddress)`, `setViewedInBrowser(bool $viewedInBrowser)`, `setSource(?string $source)`, `setSourceId(?int $sourceId)`, `setOpenCount(?int $openCount)`, `addOpenDetails(array|string $details)`
    - `Mautic\FormBundle\Entity\Action`: `setType(string $type)`, `setName(?string $name)`
    - `Mautic\FormBundle\Entity\Field`: `setLabel(string $label)`, `setAlias(string $alias)`, `setType(string $type)`, `setIsRequired(bool $isRequired)`, `setOrder(int $order)`
    - `Mautic\FormBundle\Entity\Form`: `setName(?string $name)`, `setDescription(?string $description)`, `getDescription(bool $truncate = false, ?int $length = 45)`, `setPostActionProperty(?string $postActionProperty)`, `setAlias(string $alias)`, `setProgressiveProfilingLimit(?int $progressiveProfilingLimit)`
    - `Mautic\FormBundle\Entity\Submission`: `setReferer(string $referer)`
    - `Mautic\IntegrationsBundle\Entity\FieldChange`: `setIntegration(string $integration)`
    - `Mautic\IntegrationsBundle\Entity\ObjectMapping`: `setIntegration(string $integration)`, `setInternalObjectName(string $internalObjectName)`, `setInternalObjectId(int $internalObjectId)`, `setIntegrationObjectName(string $integrationObjectName)`, `setIntegrationObjectId(int|string|null $integrationObjectId)`, `setIntegrationReferenceId(?string $integrationReferenceId)`
    - `Mautic\LeadBundle\Entity\Company`: `setScore(?int $score)`, `setName(?string $name)`, `setEmail(?string $email)`, `setAddress1(?string $address1)`, `setAddress2(?string $address2)`, `setPhone(?string $phone)`, `setCity(?string $city)`, `setState(?string $state)`, `setZipcode(?string $zipcode)`, `setCountry(?string $country)`, `setWebsite(?string $website)`, `setIndustry(?string $industry)`, `setDescription(?string $description)`
    - `Mautic\LeadBundle\Entity\DoNotContact`: `setReason(int $reason)`, `setChannel(string $channel)`
    - `Mautic\LeadBundle\Entity\FrequencyRule`: `setFrequencyNumber(int|string|null $frequencyNumber)`, `setFrequencyTime(?string $frequencyTime)`, `setChannel(string $channel)`
    - `Mautic\LeadBundle\Entity\Import`: `setDefault(string $key, array|int|bool|null $value)`, `setDir(string $dir)`, `setStatus(int $status)`, `setStatusInfo(string $info)`
    - `Mautic\LeadBundle\Entity\Lead`: `setId(int $id)`, `adjustPoints(int $points, string $operator)`, `setPoints(?int $points)`, `stageChangeLogEntry(?string $name)`, `addCompanyChangeLogEntry(?string $type, ?string $name)`, `setNewlyCreated(bool $newlyCreated)`, `setPreferredProfileImage(?string $source)`, `setTitle(?string $title)`, `setFirstname(?string $firstname)`, `setLastname(?string $lastname)`, `setPhone(?string $phone)`, `setMobile(?string $mobile)`, `setAddress1(?string $address1)`, `setAddress2(?string $address2)`, `setCity(?string $city)`, `setState(?string $state)`, `setZipcode(?string $zipcode)`, `setTimezone(?string $timezone)`, `setCountry(?string $country)`, `setEmail(?string $email)`, `setPrimaryCompany(?array $primaryCompany)`
    - `Mautic\LeadBundle\Entity\LeadCategory`: `setManuallyRemoved(bool $manuallyRemoved)`
    - `Mautic\LeadBundle\Entity\LeadDevice`: `setClientInfo(array|string|null $clientInfo)`, `setDeviceBrand(?string $brand)`, `setDeviceOsName(string $deviceOsName)`, `setTrackingId(string $trackingId)`
    - `Mautic\LeadBundle\Entity\LeadEventLog`: `setObject(string $object)`, `setAction(string $action)`, `addProperty(string $key)`, `setBundle(string $bundle)`
    - `Mautic\LeadBundle\Entity\LeadField`: `setLabel(?string $label)`, `setName(string $label)`, `setType(string $type)`, `setDefaultValue(array|string|null $defaultValue)`, `setIsRequired(bool $isRequired)`, `setObject(?string $object)`, `setAlias(?string $alias)`
    - `Mautic\LeadBundle\Entity\LeadList`: `setName(?string $name)`, `setDescription(?string $description)`, `setPublicName(?string $publicName)`, `setIsGlobal(bool|int|string|null $isGlobal)`, `setAlias(?string $alias)`, `setIsPreferenceCenter(bool|int|string|null $isPreferenceCenter)`
    - `Mautic\LeadBundle\Entity\LeadNote`: `setText(?string $text)`
    - `Mautic\LeadBundle\Entity\ListLead`: `setManuallyRemoved(bool $manuallyRemoved)`, `setManuallyAdded(bool $manuallyAdded)`
    - `Mautic\LeadBundle\Entity\PointsChangeLog`: `setType(string $type)`, `setActionName(?string $actionName)`
    - `Mautic\NotificationBundle\Entity\Notification`: `setHeading(?string $heading)`
    - `Mautic\PageBundle\Entity\Hit`: `setCode(int $code)`, `setReferer(?string $referer)`, `setUrl(string $url)`, `setUrlTitle(string $urlTitle)`, `setTrackingId(string $trackingId)`, `setSource(string $source)`
    - `Mautic\PageBundle\Entity\Page`: `setTitle(?string $title)`, `setAlias(?string $alias)`, `setHits(int $hits)`, `setRevision(int $revision)`, `setMetaDescription(?string $metaDescription)`, `setRedirectUrl(?string $redirectUrl)`, `setIsPreferenceCenter(bool|int|string|null $isPreferenceCenter)`, `setTemplate(?string $template)`
    - `Mautic\PageBundle\Entity\Redirect`: `setRedirectId(?string $redirectId)`, `setUrl(string $url)`, `setHits(int $hits)`, `setUniqueHits(int $uniqueHits)`
    - `Mautic\PageBundle\Entity\Trackable`: `setChannel(string $channel)`, `setHits(int $hits)`, `setUniqueHits(int $uniqueHits)`
    - `Mautic\PluginBundle\Entity\Integration`: `setName(?string $name)`
    - `Mautic\PluginBundle\Entity\IntegrationEntity`: `setIntegration(string $integration)`, `setIntegrationEntity(?string $integrationEntity)`, `setInternalEntity(?string $internalEntity)`
    - `Mautic\PluginBundle\Entity\Plugin`: `setName(string $name)`, `setBundle(string $bundle)`
    - `Mautic\PointBundle\Entity\Point`: `setType(?string $type)`, `setName(?string $name)`, `setRepeatable(bool $repeatable)`
    - `Mautic\PointBundle\Entity\PointInsight`: `setDescription(?string $description)`, `setInsightType(?string $insightType)`, `setInsightAction(?string $insightAction)`, `setCustomField(?string $customField)`
    - `Mautic\PointBundle\Entity\Trigger`: `setName(?string $name)`
    - `Mautic\ReportBundle\Entity\Report`: `setName(?string $name)`, `setSource(string $source)`, `setIsScheduled(bool $isScheduled)`, `setToAddress(?string $toAddress)`, `setScheduleUnit(?string $scheduleUnit)`, `setScheduleDay(?string $scheduleDay)`, `setScheduleMonthFrequency(?string $scheduleMonthFrequency)`
    - `Mautic\SmsBundle\Entity\Sms`: `setMessage(string $message)`
    - `Mautic\StageBundle\Entity\Stage`: `setWeight(?int $type)`, `setName(?string $name)`
    - `Mautic\UserBundle\Entity\IdEntry`: `setEntityId(string $entityId)`, `setId(string $id)`
    - `Mautic\UserBundle\Entity\Permission`: `setBundle(string $bundle)`, `setBitwise(int $bitwise)`, `setName(string $name)`
    - `Mautic\UserBundle\Entity\Role`: `setName(?string $name)`, `setDescription(?string $description)`
    - `Mautic\UserBundle\Entity\User`: `setPassword(string $password)`, `setPlainPassword(?string $plainPassword)`, `setCurrentPassword(?string $currentPassword)`, `setFirstName(?string $firstName)`, `setLastName(?string $lastName)`, `setEmail(?string $email)`, `setPosition(?string $position)`, `setTimezone(?string $timezone)`, `setSignature(?string $signature)`
    - `Mautic\UserBundle\Entity\UserToken`: `setAuthorizator(string $authorizator)`, `setOneTimeOnly(bool $oneTimeOnly)`
    - `Mautic\WebhookBundle\Entity\Log`: `setStatusCode(int|string $statusCode)` - passing `null`, an array or (with `strict_types`) a float now throws a `TypeError`; the value is stored as a string, so `getStatusCode()` returns a string (e.g. `'200'`) even when an int was passed - compare with `== 200` or cast to `int`
    - `Mautic\WebhookBundle\Entity\Webhook`: `setName(?string $name)`, `setWebhookUrl(?string $webhookUrl)`, `setSecret(?string $secret)`
    - `Mautic\WebhookBundle\Entity\WebhookQueue`: `setPayload(string $payload)`
    - `MauticPlugin\GrapesJsBuilderBundle\Entity\GrapesJsBuilder`: `setCustomMjml(?string $customMjml)`
- The `POST /api/contacts/{leadId}/points/{operator}/{delta}` API route now requires a numeric `{delta}` (e.g. `5` or `-5`). A non-numeric value such as `abc` used to be treated as `0` and changed nothing; it now returns a 404.
- These getters now declare a native return type, so overrides must declare the same (or a narrower) return type: `Mautic\DashboardBundle\Entity\Widget::getTemplate(): ?string`, `Mautic\DashboardBundle\Entity\Widget::getErrorMessage(): ?string`, `Mautic\DashboardBundle\Entity\Widget::isCached(): bool`, `Mautic\LeadBundle\Entity\Lead::getPrimaryCompany(): ?array`, `Mautic\LeadBundle\Entity\Lead::isNewlyCreated(): bool`, `Mautic\ReportBundle\Scheduler\Entity\SchedulerEntity::isScheduled(): bool`, `Mautic\UserBundle\Entity\User::getPlainPassword(): ?string`, `Mautic\UserBundle\Entity\User::getCurrentPassword(): ?string`.
- Setters of datetime entity columns now declare a native `?\DateTimeInterface` parameter (previously untyped): `Mautic\LeadBundle\Entity\Lead::setDateIdentified()` and `setLastActive()`, `Mautic\LeadBundle\Entity\LeadDevice::setDateAdded()`, `Mautic\LeadBundle\Entity\LeadNote::setDateTime()`, `Mautic\NotificationBundle\Entity\Stat::setDateClicked()`, `Mautic\PointBundle\Entity\LeadPointLog::setDateFired()`, `Mautic\PointBundle\Entity\LeadTriggerLog::setDateFired()`, `Mautic\UserBundle\Entity\User::setLastLogin()` and `setLastActive()`, `MauticPlugin\MauticFocusBundle\Entity\Focus::setPublishUp()` and `setPublishDown()` and `MauticPlugin\MauticFocusBundle\Entity\Stat::setDateAdded()`. Passing anything other than a `DateTimeInterface` or `null` (e.g. a date string) now throws a `TypeError`; wrap the value in `new \DateTime(...)` instead.
- `Mautic\LeadBundle\Controller\FrequencyRuleTrait` now declares `protected array $leadLists = []` (previously untyped and initialized to `null`) and `protected bool $isPublicView = false`. Any class that redeclares these trait properties must use compatible types and defaults; code must no longer assign `null` to `$leadLists`.
- `Mautic\CoreBundle\Test\AbstractMauticTestCase::$router` now has the native type `Symfony\Component\Routing\RouterInterface`. Plugin tests that redeclare this protected property must use the same type, and assigned test doubles must implement that interface.
- `Mautic\CoreBundle\Test\AbstractMauticTestCase::$em` now has the native type `Doctrine\ORM\EntityManagerInterface` instead of `Doctrine\ORM\EntityManager`. Plugin tests that redeclare this protected property must use the same type, and tests that pass `$this->em` to code typed with `EntityManager` should type that code with `EntityManagerInterface`.

- Methods with a parameter named `$entity` now declare a native type on it instead of only a `@param` docblock: `object`, `object|array` (where an array is also accepted, e.g. `createForm()`), or `?object` (where the value may be null). A new PHPStan rule (`mautic.entityParamMustHaveType`) enforces this type on new code. If you extend one of these classes and override such a method, an untyped `$entity` override stays compatible with PHP - leaving a parameter untyped is always a valid widening, so no incompatible-declaration error occurs. Add the matching native type to satisfy the PHPStan rule and to keep the signature aligned with the parent; just do not declare a type narrower than the parent, which would break PHP compatibility:

    ```diff
    -public function createForm($entity, $action = null, $options = []): FormInterface
    +public function createForm(object|array $entity, $action = null, $options = []): FormInterface

    -protected function dispatchEvent($action, &$entity, bool $isNew = false, ?Event $event = null): ?Event
    +protected function dispatchEvent($action, object &$entity, bool $isNew = false, ?Event $event = null): ?Event
    ```

    Affected base classes include `Mautic\CoreBundle\Model\FormModel` (`createForm()`, `dispatchEvent()`, `setTimestamps()`, `unlockEntity()`, `getUserContactSubject()`), `Mautic\ApiBundle\Controller\CommonApiController` (`createEntityForm()`, `processForm()`, `prePopulateForm()`, `preSaveEntity()`, `processBatchForm()`, `saveEntity()`, `setCategory()`), `Mautic\ApiBundle\Controller\FetchCommonApiController` (`checkEntityAccess()`, now `?object`), `Mautic\CoreBundle\Controller\AbstractStandardFormController` and `AbstractFormController` (`afterEntityClone()`, `afterEntitySave()`, `afterFormProcessed()`, `beforeEntitySave()`, `beforeFormProcessed()`, `checkActionPermission()`, `setOptimisticLockVersion()`, `checkOptimisticLockVersion()`, `isLocked()`, `canEdit()`), `Mautic\CoreBundle\Entity\CommonRepository` (`checkUniqueAlias()`) and `Mautic\CoreBundle\Model\VariantModelTrait` (`resetVariants()`).

- A few `$entity` parameters that never held an entity object were renamed to describe their real value: `Mautic\CoreBundle\Form\DataTransformer\IdToEntityModelTransformer::transform()` and `Mautic\LeadBundle\Form\DataTransformer\TagEntityModelTransformer::reverseTransform()` now take `$value`, and `Mautic\CampaignBundle\EventListener\CampaignImportExportSubscriber::updateFormRelatedData()` / `getSubDependencies()` now take `$entityName`. Only callers that passed these by name (named arguments) are affected.

- The API controller form hooks gained native types on their remaining parameters: `$form` is now `Symfony\Component\Form\FormInterface`, and `$action` / `$method` are now `string`. This affects `Mautic\ApiBundle\Controller\CommonApiController::prePopulateForm()`, `preSaveEntity()` and `processForm()`. A subclass overriding one of these (`EmailApiController`, `FormApiController`, `CompanyApiController`, `DeviceApiController`, `FieldApiController`, `LeadApiController`, `NoteApiController`, `CampaignApiController`, `TriggerApiController`, `RoleApiController`, `UserApiController`, `WebhookApiController`, …) keeps working with untyped parameters - leaving them untyped is a valid widening, so PHP raises no incompatible-declaration error. Add the matching native types to satisfy the PHPStan rule and stay aligned with the parent:

    ```diff
    -protected function preSaveEntity(object &$entity, $form, array $parameters, $action = 'edit')
    +protected function preSaveEntity(object &$entity, FormInterface $form, array $parameters, string $action = 'edit')
    ```

    `CommonApiController` and `FetchCommonApiController` also renamed their `@template`/`@extends` generic type parameter from `E` to `TEntity`; this only matters for static-analysis consumers that referenced the generic by name.
- Many getters and setters now declare a native return type promoted from their `@return` docblock (entity getters returning the related entity, fluent setters returning `static`, and similar). A subclass that overrides one of these methods must declare the matching native return type, otherwise PHP raises an incompatible-signature error.

- The `$options` parameter of `createForm()` now declares the native `array` type (previously only a `@param array` docblock). This affects `Mautic\CoreBundle\Model\FormModel::createForm()` and every model override across the bundles (`LeadModel`, `EmailModel`, `PageModel`, `CampaignModel`, `ReportModel`, …). If you extend one of these and override `createForm()`, an untyped `$options` override stays compatible with PHP - leaving a parameter untyped is a valid widening, so no incompatible-declaration error occurs. Add `array $options` to satisfy the `mautic.nativeTypeForArrayOrIterableDocblock` PHPStan rule and keep the signature aligned with the parent:

    ```diff
    -public function createForm(object|array $entity, $action = null, $options = []): FormInterface
    +public function createForm(object|array $entity, $action = null, array $options = []): FormInterface
    ```

- `Mautic\CoreBundle\Helper\ThemeHelperInterface` methods `setDefaultTheme()`, `createThemeHelper()`, `delete()`, `checkForTwigTemplate()`, `getInstalledThemes()`, `getTheme()` and `zip()` gained native `string` parameter types (and `createThemeHelper()`/`getTheme()` a native `ThemeHelper` return type) promoted from their `@param`/`@return` docblocks. Any class implementing `ThemeHelperInterface` must add the matching native types to its method signatures, otherwise PHP raises an incompatible-signature error.

- Several parameters previously documented only as `@param array|null` now declare the native `?array` type. Callers that passed a value of another type (e.g. a scalar), which the method ignored before, now hit a `TypeError`; pass an array or `null`. Affected methods: `Mautic\CoreBundle\Helper\InputHelper::url()` (`$allowedProtocols`), `Mautic\EmailBundle\Entity\EmailRepository::getEmailPendingQuery()` and `Mautic\EmailBundle\Entity\EmailRepository::getEmailPendingLeads()` (`$variantIds`), `Mautic\FormBundle\Entity\Field::showForContact()` (`$submissions`), `Mautic\PluginBundle\Integration\AbstractIntegration::getMauticLead()` (`$socialCache`) and `MauticPlugin\MauticCrmBundle\Integration\SugarcrmIntegration::getCompanies()` (`$query`). The `mautic.nativeTypeForArrayOrIterableDocblock` PHPStan rule enforces this only on the method that declares the parameter, not on overrides. The `getMauticLead()` overrides in `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration`, `MauticPlugin\MauticCrmBundle\Integration\HubspotIntegration` and `MauticPlugin\MauticCrmBundle\Integration\SugarcrmIntegration` also received the `?array $socialCache` type to stay aligned with the parent, but this is optional: if you extend one of the non-final classes and override such a method, leaving the parameter untyped stays compatible with PHP (a valid widening) and the rule does not flag it.

- `MauticPlugin\MauticCrmBundle\Integration\Salesforce\ResultsPaginator` constructor now types `$salesforceBaseUrl` as native `string` (previously documented only via `@param string`). Passing `null` now throws a `TypeError`; pass the Salesforce instance URL. `getNextResultsUrl()` now declares a `?string` return type.

- The `$action` parameter of `dispatchEvent()` now declares the native `string` type (previously untyped). This affects `Mautic\CoreBundle\Model\FormModel::dispatchEvent()` and every model override across the bundles (`LeadModel`, `EmailModel`, `CampaignModel`, `FocusModel`, …). Passing a non-string value now throws a `TypeError`. If you extend one of these and override `dispatchEvent()`, an untyped `$action` override stays compatible with PHP - leaving a parameter untyped is a valid widening. Add `string $action` to keep the signature aligned with the parent:

    ```diff
    -protected function dispatchEvent($action, object &$entity, bool $isNew = false, ?Event $event = null): ?Event
    +protected function dispatchEvent(string $action, object &$entity, bool $isNew = false, ?Event $event = null): ?Event
    ```

- Association setters previously documented as `@param mixed` now declare their target entity as native type. Passing anything else (e.g. an ID, or `null` to a non-nullable parameter) now throws a `TypeError`; pass the entity, or `EntityManager::getReference()` if you only have an ID:
    - `Mautic\LeadBundle\Entity\CompanyLead::setLead(Lead $lead)`
    - `Mautic\LeadBundle\Entity\LeadCategory::setLead(Lead $lead)`
    - `Mautic\LeadBundle\Entity\ListLead::setLead(Lead $lead)`
    - `Mautic\PointBundle\Entity\LeadPointLog::setLead(Lead $lead)` and `setPoint(Point $point)`
    - `Mautic\PointBundle\Entity\LeadTriggerLog::setLead(Lead $lead)` and `setEvent(TriggerEvent $event)`
    - `MauticPlugin\MauticFocusBundle\Entity\Stat::setFocus(Focus $focus)`
- Several parameters previously documented only as `@param mixed` now declare an exact native type. Callers that pass an incompatible value now hit a `TypeError`. Scalars may still be coerced, depending on the caller's `strict_types` setting:
    - `Mautic\ChannelBundle\Model\MessageQueueModel::processFrequencyRules()` types `$messageQueue` as `?array`. This also applies to the `resend_message_queue` option passed through `Mautic\EmailBundle\Model\EmailModel::sendEmail()`. Passing `false` for "no queue" now throws; pass `null` instead.
    - `Mautic\CoreBundle\Controller\FormThemeTrait::setFormTheme()` types `$themes` as `array|string|null`. An object holding template paths (e.g. a custom form field's `formTheme` forwarded by `Mautic\FormBundle\Controller\FieldController`) is no longer cast to an array; pass an array or a string.
    - `Mautic\CoreBundle\ErrorHandler\ErrorHandler::setDisplayErrors()` types `$displayErrors` as `bool`. Passing `null`, or an integer from a `strict_types` file, now throws; pass an explicit boolean.
    - `Mautic\IntegrationsBundle\Entity\ObjectMappingRepository::updateIntegrationObject()` types `$oldObjectId` and `$newObjectId` as `int|string|null`. The sync DAOs type object ids the same way: `Mautic\IntegrationsBundle\Sync\DAO\Sync\Order\OrderDAO::remapObject()` and `Mautic\IntegrationsBundle\Sync\DAO\Sync\Report\ReportDAO::remapObject()` take `int|string $oldObjectId` and `int|string|null $newObjectId`, `Mautic\IntegrationsBundle\Sync\DAO\Sync\Order\ObjectChangeDAO::setObjectId()` takes `int|string|null`, `Mautic\IntegrationsBundle\Sync\DAO\Mapping\ObjectMappingDAO::getMappedInternalObjectId()` takes `int|string`, and the constructors `Mautic\IntegrationsBundle\Sync\DAO\Sync\Report\ObjectDAO::__construct()` (`$objectId`), `Mautic\IntegrationsBundle\Sync\DAO\Sync\Order\ObjectChangeDAO::__construct()` (`$objectId`, `$mappedId`) and `Mautic\IntegrationsBundle\Sync\DAO\Mapping\UpdatedObjectMappingDAO::__construct()` (`$integrationObjectId`) take `int|string|null`. Any other value (e.g. a `float` or an object) now throws; pass the object id as `int` or `string`, and `null` only where the signature allows it.
    - `Mautic\PluginBundle\Integration\AbstractIntegration::matchUpData()` types `$data` as `array|object`. Passing `null` or a scalar now throws; pass the API response as an array or object. An override that leaves `$data` untyped stays compatible.
    - `Mautic\PluginBundle\Integration\AbstractIntegration::cleanIdentifier()` types `$identifier` as `string|array`. Passing `null` now throws; pass a string or an array identifier.
    - `Mautic\CoreBundle\Helper\InputHelper::_()` types `$mask` as `array|string`. Passing `null` now throws; omit the argument to use the default `'clean'` mask.
    - `MauticPlugin\MauticCrmBundle\Api\SalesforceApi::getLeads()` types `$query` as `string|array`. Passing `null` now throws; pass a SOQL query string or an array to build the query.
    - `Mautic\EmailBundle\Helper\MailHelper::setLead()` types `$lead` as `array` and `Mautic\EmailBundle\Helper\MailHelper::getLead()` returns `?array`. Passing a `Mautic\LeadBundle\Entity\Lead` entity now throws; pass the contact's field array instead (e.g. `$lead->getProfileFields()`).
    - `Mautic\CoreBundle\Helper\InputHelper::url()` types `$defaultProtocol` as `?string`. Passing `false` from a file with `declare(strict_types=1)` now throws a `TypeError`; without strict types it is coerced to `''` and still falls back to `http`. Pass `null` to fall back to `http`, or a protocol string.
    - `Mautic\CoreBundle\Twig\Extension\ContentExtension::getCustomContent()` (Twig function `customContent()`) types `$context` as `?string`. Pass a string context or `null`.
    - `Mautic\CoreBundle\Twig\Helper\FormatterHelper::simpleCsvToArray()` types `$csv` as `?string`. Pass a comma-separated string or `null`.
    - `Mautic\PluginBundle\Entity\IntegrationEntityRepository::getIntegrationsEntityId()` types `$startDate` and `$endDate` as `?string`. Passing a `\DateTimeInterface` now throws; pass a date string or `null`.
    - `MauticPlugin\MauticFocusBundle\Model\FocusModel::addStat()` types `$type` as `string`. Passing `null` now throws; pass a stat type such as `Stat::TYPE_FORM`.
    - `Mautic\CoreBundle\Helper\ArrayHelper::getValue()` and `Mautic\CoreBundle\Helper\ArrayHelper::pickValue()` type `$key` as `int|string`. Passing `null`, which previously looked up the `''` key, now throws; pass `''` explicitly or skip the call.
    - `Mautic\FormBundle\Entity\Field::setSessionId()` types `$sessionId` as `int|string|null` and `Mautic\FormBundle\Entity\Field::getSessionId()` declares the `int|string|null` return type. Pass the session id as `int` or `string`. If you extend `Field`, an override of `getSessionId()` needs a return type compatible with `int|string|null` (a narrower one like `: string` is fine), and an override of `setSessionId()` must keep `$sessionId` untyped or typed as `int|string|null`, otherwise PHP raises a fatal error.
    - `Mautic\CoreBundle\Twig\Extension\ButtonExtension::addButtonsFromTemplate()` (Twig function `buttonsAddFromTemplate()`) types `$item` as `?object`. Passing an array or scalar now throws; pass the entity. The `edit`, `clone`, `abtest` and `delete` buttons call methods on `$item`, so `null` is only valid when none of these are enabled.
    - `Mautic\CoreBundle\Twig\Extension\ButtonExtension::addButtonsFromTemplate()` (Twig function `buttonsAddFromTemplate()`) now links the `abtest` button to the variant parent only when `$item` implements `Mautic\CoreBundle\Entity\VariantEntityInterface`. Previously any object with a `getVariantParent()` method was used. Implement `VariantEntityInterface` on custom variant entities, otherwise the A/B test link points to the item itself instead of its parent.
    - `Mautic\PointBundle\Model\PointModel::triggerAction()` types `$eventDetails` as `?object`. Passing an array or scalar now throws; pass an object or `null`. The value is passed through to the point action callback, so callbacks that typed it as `array` must accept `?object` instead.
    - `MauticPlugin\MauticFocusBundle\Model\FocusModel::addStat()` types `$data` as `?object`. Passing an array or scalar now throws. `Stat::TYPE_CLICK` requires the page hit and `Stat::TYPE_FORM` the form submission; pass `null` only for `Stat::TYPE_NOTIFICATION`, which does not use `$data`.
    - `Mautic\CoreBundle\Twig\Helper\ButtonHelper::setLocation()` types `$location` as `?string`.
    - `Mautic\EmailBundle\MonitoredEmail\Processor\Bounce\BouncedEmail::setType()` types `$bounceType` as `?string`, and `getType()` now declares a `?string` return type.
    - `Mautic\EmailBundle\MonitoredEmail\Search\Result::setEmail()` types `$email` as `string`. Passing `null` now throws; pass the email address. `getEmail()` now declares a `?string` return type.
    - `Mautic\LeadBundle\Entity\Lead::setColor()` types `$color` as `string`. Passing `null` now throws; pass a color string. `getColor()` now declares a `?string` return type, so a subclass overriding it must declare `?string` (or `string`).
    - `Mautic\NotificationBundle\Event\NotificationSendEvent::__construct()` and `setHeading()` type `$heading` as `?string`, and `getHeading()` now declares a `?string` return type.
    - `Mautic\PluginBundle\Entity\Integration::setName()` types `$name` as `string`. Passing `null` now throws; pass the integration name.
    - `Mautic\CoreBundle\Model\FormModel::unlockEntity()` types `$extra` as `array|string|false|null`.
    - `Mautic\CoreBundle\ErrorHandler\ErrorHandler::setMainLogger()` types `$mainLogger` as `Psr\Log\LoggerInterface`.
    - `Mautic\CoreBundle\Helper\AbstractFormFieldHelper::parseList()`, `parseListForChoices()` and `parseBooleanList()` type `$list` as `array|string|int|float|bool|null`. Passing an object now throws.
    - `Mautic\CoreBundle\Helper\ListParser\ListParserInterface::parse()` and its implementations type `$list` as `array|string|int|float|bool|null`. A custom implementation must declare the same type, or leave `$list` untyped.
    - `Mautic\CoreBundle\Twig\Helper\FormatterHelper::_()` types `$val` as `array|string|int|float|bool|\DateTimeInterface|null` and `Mautic\CoreBundle\Twig\Extension\FormatterExtension::_()` (Twig function `format()`) as `array|string|int|float|bool|null`. `FormatterHelper::normalizeStringValue()` types `$string` as `string`.
    - `Mautic\CoreBundle\Helper\Tree\NodeInterface::addParam()` and `getParam()` type `$value` and `$default` as `?string`, as does `Mautic\CoreBundle\Helper\Tree\IntNode`. A custom implementation must declare the same type, or leave it untyped.
    - `Mautic\CoreBundle\Twig\Helper\DateHelper::toText()` and `Mautic\CoreBundle\Twig\Extension\DateExtension::toText()` (Twig function `dateToText()`) type `$datetime` as `string|int|\DateTimeInterface|null`. `[]` used to return `''` and now throws. `false` used to return `''` too; it now throws for callers with `declare(strict_types=1)` and is coerced to `0` for non-strict callers. Pass `null` instead.
    - `Mautic\CoreBundle\Event\AbstractTokenReplacementEvent::__construct()` types `$passthrough` as `?Mautic\EmailBundle\Entity\Email`, which also types the promoted `protected $passthrough` property. Property types are invariant, so a subclass that redeclares the property must declare it as `protected ?Email $passthrough`.
    - `Mautic\CampaignBundle\Entity\ChannelInterface::setChannel()`, `Mautic\CampaignBundle\Entity\Event::setChannel()` and `Mautic\CampaignBundle\Entity\LeadEventLog::setChannel()` type `$channel` as `?string`. A custom implementation must declare the same type, or leave `$channel` untyped.
    - `Mautic\IntegrationsBundle\Sync\VariableExpresser\VariableExpresserHelperInterface::encodeVariable()` and `Mautic\IntegrationsBundle\Sync\VariableExpresser\VariableExpresserHelper::encodeVariable()` type `$var` as `\DateTime|string|int|float|bool|null`. Any other value already threw and now hits a `TypeError` instead. A custom implementation must declare the same type, or leave `$var` untyped.
    - `Mautic\ConfigBundle\Mapper\Helper\ConfigHelper::bindNestedConfigValues()` types `$defaults` as `array|string|int|float|bool|null`. Passing an object now throws.
    - `Mautic\PointBundle\Model\PointModel::triggerAction()` types `$typeId` as `string|int|null`.
    - `MauticPlugin\MauticCrmBundle\Api\SalesforceApi::getCampaignMembers()` types `$modifiedSince` as `?string`.
    - `Mautic\PluginBundle\Integration\AbstractIntegration::getMauticLead()` and its overrides in `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration` and `MauticPlugin\MauticCrmBundle\Integration\HubspotIntegration` type `$data` as `array|string`. Passing an object now throws; pass an array or a JSON string.
    - `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration::limitString()` types `$value` as `array|string|int|float|bool|null`.
    - `Mautic\PluginBundle\Integration\AbstractIntegration::prepareFieldsForSync()` and its overrides in `MauticPlugin\MauticCrmBundle\Integration\SalesforceIntegration`, `MauticPlugin\MauticCrmBundle\Integration\SugarcrmIntegration` and `MauticPlugin\MauticCrmBundle\Integration\ZohoIntegration` type `$object` as `array|string|null`. An override that leaves `$object` untyped stays compatible.
- Methods that implicitly returned `null` (a bare `return;` or no return at the end) now return `null` explicitly and declare a native return type:
    - `Mautic\PluginBundle\Integration\AbstractIntegration::getMauticLead()` and its override in `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration` now return `?Mautic\LeadBundle\Entity\Lead`. A plugin integration that overrides `getMauticLead()` must declare `: ?Lead` (or the narrower `: Lead`), otherwise PHP fails with a fatal incompatible-declaration error. Callers must handle `null`.
    - `Mautic\ReportBundle\Model\ReportModel::exportResults()` now returns `StreamedResponse|Response|null` - `null` when a `$handle` is passed and the results are written to it. It also types `$format` as `string` and `$page` as `?int`; pass the page number as an integer.

### Native parameter and return types for plugin extension points

The following changes promote documented types to native PHP types, including changes from #17842, #17895, #17894, #17891, #17890, #17841, #17969, #17968, #17856, #18031, #18032, #18033, #18030, #18029, #17496, #18087, #18149 and #18161. Update callers to pass the declared types: an `array` parameter rejects `null`, scalars and collection objects with a `TypeError`; use `[]` for an empty array, or convert a collection to an array where appropriate. An `iterable` parameter accepts arrays and `\Traversable` objects.

For overridden methods and interface implementations, keep parameter types compatible with the parent: an untyped parameter remains valid, but narrowing `iterable` to `array` does not. Newly declared return types must also be present (or have a compatible narrower type) in overrides. Preserve the rest of each method's signature, including default values and references.

#### Nullable dates and categories

- `setPublishUp()` and `setPublishDown()` on `Mautic\CampaignBundle\Entity\Campaign`, `Mautic\ChannelBundle\Entity\Message`, `Mautic\EmailBundle\Entity\Email` and `Mautic\PageBundle\Entity\Page` now take `?\DateTimeInterface`.
- `Mautic\CoreBundle\Entity\FormEntity::setDateAdded()`, `setDateModified()` and `setCheckedOut()` now take `?\DateTimeInterface`, including when inherited by plugin entities. Pass a `\DateTime`/`\DateTimeImmutable` object or `null`, rather than a date string.
- `setCategory()` on `Mautic\CampaignBundle\Entity\Campaign`, `Mautic\ChannelBundle\Entity\Message`, `Mautic\EmailBundle\Entity\Email`, `Mautic\FormBundle\Entity\Form`, `Mautic\NotificationBundle\Entity\Notification`, `Mautic\PointBundle\Entity\Point`, `Mautic\PointBundle\Entity\PointInsight`, `Mautic\PointBundle\Entity\Trigger` and `Mautic\SmsBundle\Entity\Sms` now takes `?Mautic\CategoryBundle\Entity\Category`. Pass a category entity (or an entity reference), or `null` to clear it, rather than an ID.

#### Native types in the Salesforce API client

The following classes are final; update callers rather than overrides.

| Class | Member | New type |
| --- | --- | --- |
| `MauticPlugin\MauticCrmBundle\Api\SalesforceApi` | `request()` `$object`, `$queryUrl` | `?string` |
| `MauticPlugin\MauticCrmBundle\Api\SalesforceApi` | `getLeadFields()` `$object`, `getCampaignMembers()` `$queryUrl` | `?string` |
| `MauticPlugin\MauticCrmBundle\Api\SalesforceApi` | `updateObject()` `$sfObject`, `$sfObjectId` | `string` |
| `MauticPlugin\MauticCrmBundle\Api\SalesforceApi` | `createLeadActivity()`, `checkCampaignMembership()` `$object` | `string` |
| `MauticPlugin\MauticCrmBundle\Api\SalesforceApi` | `getCampaignMembers()`, `checkCampaignMembership()`, `getCampaignMemberStatus()` `$campaignId` | `int\|string` |
| `MauticPlugin\MauticCrmBundle\Api\SalesforceApi` | `getCompaniesByName()`, `getCompaniesById()` `$requiredFieldString` | `string` |
| `MauticPlugin\MauticCrmBundle\Api\Salesforce\Helper\RequestUrl` | `get()` `$apiUrl` and return | `string` |
| `MauticPlugin\MauticCrmBundle\Api\Salesforce\Helper\RequestUrl` | `get()` `$queryUrl`, `$operation`, `$object` | `?string` |
| `MauticPlugin\MauticCrmBundle\Integration\Salesforce\CampaignMember\Fetcher` | `getQueryForUnknownObjects()` `$object` | `string` |
| `MauticPlugin\MauticCrmBundle\Integration\Salesforce\Object\Contact`, `MauticPlugin\MauticCrmBundle\Integration\Salesforce\Object\Lead` | `__construct()` `$id`, `$campaignId`; `getId()`, `getCampaignId()` return | `string` |
| `MauticPlugin\MauticCrmBundle\Integration\Salesforce\Object\Contact`, `MauticPlugin\MauticCrmBundle\Integration\Salesforce\Object\Lead` | `__construct()` `$isDeleted`, `getisDeleted()` return | `bool` |

#### Entity arrays and return types

`Mautic\LeadBundle\Entity\LeadList::getFilters()` now returns `array`. `Mautic\CampaignBundle\Entity\Event::getContactLog()` now returns `iterable`, while `setContactLog()` takes `array $contactLog`. Overrides must declare compatible return types; callers must not assume that an iterable return value is an array.

The following entity setters now require arrays.

| Class | Setters with native `array` parameters |
| --- | --- |
| `Mautic\CoreBundle\Entity\IpAddress` | `setIpDetails()` |
| `Mautic\EmailBundle\Entity\Email` | `setUtmTags()`, `setHeaders()` |
| `Mautic\LeadBundle\Entity\Company` | `setSocialCache()` |
| `Mautic\LeadBundle\Entity\Lead` | `setFrequencyRules()` |
| `Mautic\LeadBundle\Entity\LeadField` | `setProperties()` |
| `Mautic\LeadBundle\Entity\UtmTag` | `setQuery()` |
| `Mautic\FormBundle\Entity\Action` | `setProperties()` |
| `Mautic\FormBundle\Entity\Field` | `setProperties()`, `setValidation()`, `setConditions()` |
| `Mautic\PointBundle\Entity\Point` | `setProperties()` |
| `Mautic\PointBundle\Entity\PointInsight` | `setPointGroups()` |
| `Mautic\ReportBundle\Entity\Report` | `setColumns()`, `setFilters()` |
| `Mautic\PageBundle\Entity\Page` | `setContent()` |
| `Mautic\PageBundle\Entity\Hit`, `Mautic\PageBundle\Entity\VideoHit` | `setBrowserLanguages()`, `setQuery()` |
| `Mautic\ChannelBundle\Entity\MessageQueue` | `setOptions()` |
| `Mautic\DynamicContentBundle\Entity\Stat` | `setSentDetails()`, `setTokens()` |

#### Native types in Core, Config, Install and Api bundles

The following members now declare native types. Passed values must satisfy them, and overrides or implementations must declare compatible signatures.

| Class, interface or trait | Member | New type |
| --- | --- | --- |
| `Mautic\ApiBundle\Entity\oAuth2\Client` | `isChanged()` `$val` | `mixed` |
| `Mautic\ConfigBundle\Event\ConfigBuilderEvent` | `addFileFields()` `$fields` | `array\|string` |
| `Mautic\ConfigBundle\Event\ConfigEvent` | `encodeFileContents()` `$content` | `string` |
| `Mautic\ConfigBundle\Mapper\Helper\RestrictionHelper` | `applyRestrictions()` `$restrictedParentKey` | `int\|string\|null` |
| `Mautic\ConfigBundle\Model\SysinfoModel` | `tail()` `$filename` | `string` |
| `Mautic\CoreBundle\Doctrine\Helper\ColumnSchemaHelper` | `dropColumn()` `$columnName` | `string` |
| `Mautic\CoreBundle\Doctrine\Helper\ColumnSchemaHelper` | `checkTableExists()` `$table` | `string` |
| `Mautic\CoreBundle\Doctrine\Helper\IndexSchemaHelper` | `setName()` `$name` | `string` |
| `Mautic\CoreBundle\Doctrine\Helper\IndexSchemaHelper` | `allowColumn()` `$name` | `string` |
| `Mautic\CoreBundle\Doctrine\Helper\TableSchemaHelper` | `deleteTable()` `$table` | `string` |
| `Mautic\CoreBundle\Entity\CommonEntity` | `addChange()` `$key` | `string` |
| `Mautic\CoreBundle\Entity\CommonRepository` | `buildDbalJoinsFromAssociations()` `$associations`, `$alias` | `array`, `string` |
| `Mautic\CoreBundle\Entity\CommonRepository` | `findOneBySlugs()` `$alias`, `$catAlias`, `$lang` | `string`, `?string`, `?string` |
| `Mautic\CoreBundle\Event\AbstractCustomRequestEvent` | `checkRouteContext()` `$route` | `array\|string\|null` |
| `Mautic\CoreBundle\Event\MaintenanceEvent` | `setStat()` `$sql` | `?string` |
| `Mautic\CoreBundle\Factory\IpLookupFactory` | `getService()` `$service`, `$auth` | `?string`, `?string` |
| `Mautic\CoreBundle\Helper\BundleHelper` | `getBundleConfig()` `$bundleName` | `string` |
| `Mautic\CoreBundle\Helper\DateTimeHelper` | `add()`, `sub()` `$intervalString` | `string` |
| `Mautic\CoreBundle\Helper\IpLookupHelper` | `ipIsValid()` `$ip` | `string` |
| `Mautic\CoreBundle\Helper\LanguageHelper` | `extractLanguagePackage()` `$languageCode` | `?string` |
| `Mautic\CoreBundle\Helper\SearchStringHelper` | `parseString()` `$input` | `string` |
| `Mautic\CoreBundle\Helper\UrlHelper` | `rel2abs()` `$rel`, return | `string`, `string` |
| `Mautic\CoreBundle\IpLookup\AbstractLocalDataLookup` | `sizeInByte()` `$size`, return | `string`, `?int` |
| `Mautic\CoreBundle\IpLookup\AbstractLookup` | `lookup()` return | `void` |
| `Mautic\CoreBundle\IpLookup\AbstractLookup` | `setIpAddress()` `$ip` | `string` |
| `Mautic\CoreBundle\IpLookup\AbstractRemoteDataLookup`, `Mautic\CoreBundle\IpLookup\AbstractMaxmindLookup` | `parseResponse()` `$response` | `mixed` |
| `Mautic\CoreBundle\IpLookup\IpLookupFormInterface` | `getConfigFormService()` return | `string` |
| `Mautic\CoreBundle\Menu\MenuHelper` | `sortByPriority()` `$menuItems` | `array` |
| `Mautic\CoreBundle\Model\AbstractCommonModel` | `decodeArrayFromUrl()` `$string` | `string` |
| `Mautic\CoreBundle\Model\NotificationModel` | `getNotificationContent()` `$afterId` | `int\|string\|null` |
| `Mautic\CoreBundle\Security\Permissions\AbstractPermissions`, `Mautic\LeadBundle\Security\Permissions\LeadPermissions` | `analyzePermissions()` `$allPermissions` | `array` |
| `Mautic\CoreBundle\Twig\Extension\ButtonExtension` | `reset()` `$item` | `mixed` |
| `Mautic\CoreBundle\Twig\Helper\ButtonHelper` | `reset()` `$item` | `mixed` |
| `Mautic\InstallBundle\Install\InstallService` | `saveConfiguration()` `$params` | `array` |

For example, a third-party IP lookup service extending `AbstractLookup` must declare `protected function lookup(): void`.

#### Controllers, events, helpers and models

These parameters now have the native `array` type.

| Class and method | Parameters |
| --- | --- |
| `Mautic\CoreBundle\Event\BuilderEvent::filterTokens()` | `$tokens` |
| `Mautic\CoreBundle\Helper\AbstractFormFieldHelper::getChoiceList()` | `$customFields` |
| `Mautic\CoreBundle\Controller\CommonController::delegateView()` | `$args` |
| `Mautic\CoreBundle\Controller\AbstractFormController::isLocked()` | `$postActionVars` |
| `Mautic\CoreBundle\Doctrine\Helper\IndexSchemaHelper::addIndex()`, `dropIndex()` | `$options` (and `$columns` now accepts `string\|array`) |
| `Mautic\CoreBundle\Helper\InputHelper::url()` | `$removeQuery` (distinct from nullable `$allowedProtocols`, documented above) |
| `Mautic\CoreBundle\Twig\Helper\MenuHelper::parseAttributes()` | `$attributes`, `$overrides` |
| `Mautic\CoreBundle\Twig\Helper\AssetsHelper::makeLinks()` | `$protocols`, `$attributes` |
| `Mautic\CoreBundle\Model\AbstractCommonModel::buildUrl()`, `Mautic\EmailBundle\Model\EmailModel::buildUrl()` | `$routeParams`, `$clickthrough` |
| `Mautic\EmailBundle\Model\EmailModel::sendSampleEmailToUser()` | `$assetAttachments` |
| `Mautic\LeadBundle\Model\FieldModel::getGroupFields()` | `$filters` |
| `Mautic\LeadBundle\Model\ListModel::getSegmentContactsLineChartData()` | `$filter` |
| `Mautic\LeadBundle\Model\CompanyModel::getFieldData()` | `$fields`, `$data` |
| `Mautic\LeadBundle\Model\ChannelTimelineInterface::getChannelTimelineTemplate()`, `getChannelTimelineLabel()`, `getChannelTimelineIcon()` | `$details` |
| `Mautic\EmailBundle\Helper\MailHelper::flushQueue()` | `$resetEmailTypes` |
| `Mautic\EmailBundle\Helper\MailHelper::searchReplaceTokens()` | `$search`, `$replace` |
| `Mautic\EmailBundle\Helper\MailHelper::setSource()` | `$source` |
| `Mautic\EmailBundle\Helper\MailHelper::setEmail()` | `$assetAttachments` |
| `Mautic\ReportBundle\Event\ReportBuilderEvent::addGraph()` | `$options` |
| `Mautic\CampaignBundle\Entity\EventRepository::nullEventRelationships()` | `$events` |
| `Mautic\FormBundle\Model\FormModel::deleteActions()` | `$actions` |
| `Mautic\EmailBundle\Entity\EmailReplyRepository::getByLeadIdForTimeline()` and `Mautic\EmailBundle\Entity\EmailReplyRepositoryInterface::getByLeadIdForTimeline()` | `$options` |
| `Mautic\EmailBundle\Entity\EmailRepository::getDoNotEmailList()` | `$leadIds` |
| `Mautic\LeadBundle\Model\LeadModel::getAnonymousVsIdentifiedPieChartData()`, `getLeadMapData()`, `getLeadList()` | `$filters` |

- `Mautic\ApiBundle\Controller\FetchCommonApiController::prepareEntitiesForView()` and `prepareEntityResultsToArray()` now take `iterable $results` and return `array`.
- These `Mautic\LeadBundle\Entity` traits now declare native parameter types. Classes using them that override these methods must keep compatible signatures:
    - `Mautic\LeadBundle\Entity\CustomFieldEntityTrait::__get()` takes `string $name`, `__set()` takes `string $name, mixed $value`, `getEventData()` takes `string $key` and `setEventData()` takes `string $key, mixed $value`.
    - `Mautic\LeadBundle\Entity\CustomFieldRepositoryTrait::getEntitiesWithCustomFields()` takes `?callable $resultsCallback`, `getFieldValues()` takes `int|string|array $id` and `getValueList()` takes `string $field`.
    - `Mautic\LeadBundle\Entity\ExpressionHelperTrait::generateFilterExpression()` takes `string $column`, `string $operator` and `string|array $parameter`.
- These `Mautic\LeadBundle\Entity` repositories now declare native parameter types. Pass values of these types, e.g. check for a missing email before calling `getContactsByEmail()`:
    - `Mautic\LeadBundle\Entity\CompanyRepository::getCompaniesByLeadId()` takes `int|string $leadId, int|string|null $companyId`, `getLeadCount()` takes `int|array $companyIds`, `identifyCompany()` takes `mixed $companyName, ?string $city, ?string $country, ?string $state` and `getAjaxSimpleList()` takes `?string $labelColumn`.
    - `Mautic\LeadBundle\Entity\LeadListRepository::checkLeadSegmentsByIds()` takes `?array $ids`, `arrangeFilters()` takes `array $filters` (pass `[]` instead of `null`) and the protected `createFilterExpressionSubQuery()` takes `string $table`, `?string $column`, `mixed $value` and `int|string|null $leadId`.
    - `Mautic\LeadBundle\Entity\LeadRepository::getContactsByEmail()` takes `string $email`, `getLeadsByIp()` takes `int|string|null $ip`, `getLead()` takes `int|string $id`, `getEntityContacts()` takes `?string $contactColumnName`, `getNextIdentifiedContact()` takes `int $lastId` and the protected `updateContactPoints()` takes `int|string $id`.
- `Mautic\CoreBundle\Controller\CommonController::exportResultsAs()` now takes `array|\Iterator $toExport`. An `\IteratorAggregate` is not an `\Iterator`; pass an array or an iterator instead. `Mautic\CoreBundle\Helper\ExportHelper::exportDataAs()` has the same restriction on `$data`.
- `Mautic\CoreBundle\Entity\CommonRepository::deleteEntities()` now takes `array $entities`, while `saveEntities()` takes `iterable $entities`. The latter also applies to `Mautic\LeadBundle\Entity\CustomFieldRepositoryTrait::saveEntities()` and `Mautic\LeadBundle\Entity\CompanyLeadRepository::saveEntities()`.
- `Mautic\CampaignBundle\Entity\LeadRepository` now declares native parameter types: `getLeadDetails(int $campaignId, ?array $leads = null)`, `getLeads(int $campaignId, ?int $eventId = null)`, `updateLead(int|string $fromLeadId, int|string $toLeadId)`, `getInactiveContactCount(int $campaignId, ...)` and `getContactRotations(array $contactIds, int $campaignId)`.
- `Mautic\CampaignBundle\Model\CampaignModel` now declares native parameter types: `setEvents()` takes `array $sessionEvents`, `setCanvasSettings()` takes `Doctrine\Common\Collections\Collection|array|null $events`, `setLeadSources()` takes `array $addedSources`, `getLeadDetails()` takes `Mautic\CampaignBundle\Entity\Campaign|int $campaign` and `Doctrine\ORM\PersistentCollection|array|null $leads`, and `getCampaignListIds()` takes `int|string $id`. Pass `[]` instead of `null` to `setEvents()` and `setLeadSources()`. `setCanvasSettings()` still accepts `null` to use the events of the campaign.
- `Mautic\CoreBundle\Model\FormModel::saveEntities()` now takes `iterable $entities`, as do its overrides in `Mautic\EmailBundle\Model\EmailModel`, `Mautic\LeadBundle\Model\CompanyModel`, `Mautic\LeadBundle\Model\FieldModel`, `Mautic\NotificationBundle\Model\NotificationModel` and `Mautic\SmsBundle\Model\SmsModel`. Plugin overrides that declare `array $entities` must widen it to `iterable` (or leave it untyped).
- `Mautic\PageBundle\Entity\TrackableRepository` now declares native parameter types: `findByChannel(string $channel, int $channelId)`, `findByUrl(string $url, string $channel, int $channelId)`, `findByUrls(array $urls, string $channel, int $channelId)`, `upHitCount()` takes `int $redirectId, string $channel, int $channelId` and `getCount()` takes `int|array|null $channelIds` and `bool|int|array|null $listId`.
- `Mautic\PageBundle\Model\TrackableModel` now declares native parameter types: `getTrackableByUrl()` takes `string $url` and `int $channelId`, `getTrackablesByUrls()` takes `array $urls, string $channel, int $channelId` and `getTrackableList()` takes `int $channelId`.
- `Mautic\LeadBundle\Model\LeadModel` now declares native parameter types: `addToCompany()` takes `Mautic\LeadBundle\Entity\Company|int|string $company`, `setPrimaryCompany()` takes `int|string $companyId, int|string $leadId`, `scoreContactsCompany()` takes `int $score` and `updateLeadOwner()` takes `int|string $ownerId`.
- `Mautic\LeadBundle\Model\ListModel` now declares native parameter types: `getLifeCycleSegmentChartData()` takes `?string $unit`, `?string $dateFormat` and `string $listName`, `getStagesBarChartData()` and `getDeviceGranularityData()` take `?string $unit` and `?string $dateFormat`, and `getSegmentsWithDependenciesOnSegment()` takes `int $segmentId`.
- `Mautic\ApiBundle\Controller\CommonApiController::processBatchForm()` now types `$method` as `string`; pass the HTTP method as a string. As with the other form hooks documented above, an untyped override remains compatible.
- `Mautic\FormBundle\Entity\SubmissionRepository` now declares native parameter types: `getSubmissionCountsByPage()` takes `int|array $pageId`, `getSubmissionCountsByEmail()` takes `int|array $emailId`, `updateLead()` takes `int|string $fromLeadId, int|string $toLeadId` and `validateSubmissions()` takes `array $ids, int $formId`.
- These methods now declare a native return type. If a plugin class overrides one of them or implements the interface, add the same return type to the override, otherwise PHP fails with an incompatible-declaration error: `Mautic\CoreBundle\Entity\CommonRepository::buildIndexByClause()`, `buildSelectClause()`, `buildWhereClause()`, `buildWhereClauseFromArray()` and `parseSearchFilters()` (`void`); `Mautic\CoreBundle\Entity\CommonEntity::__call()` (`mixed`) and `addChange()` (`void`); `Mautic\LeadBundle\Entity\CustomFieldEntityTrait::__call()` (`mixed`); `Mautic\ApiBundle\Controller\CommonApiController::processBatchForm()` and `setCategory()` (`void`); `Mautic\CoreBundle\Controller\CommonController::setListFilters()`, `Mautic\CoreBundle\Controller\AbstractStandardFormController::setListFilters()` and `Mautic\CoreBundle\Controller\AbstractFormController::copyErrorsRecursively()` (`void`); `Mautic\EmailBundle\Stats\Helper\StatHelperInterface::fetchStats()` (`array`) and `generateStats()` (`void`).
- `Mautic\EmailBundle\Model\EmailModel` now declares native parameter types: `getEmailStati(int $emailId, int $leadId)`, `getEmailListStats()` and `getEmailGeneralStats()` take `Mautic\EmailBundle\Entity\Email|int $email` (the latter also `?string $unit`), `getEmailClickStats()` takes `int $emailId`, `setEmailDoNotContact()` takes `string $email` and `int|array|null $leadId`, `getMonitoredMailbox(string $bundleKey, string $folderKey)`, and `sendSampleEmailToUser()` takes `array|int $users`.

#### Native types in Campaign, Channel, DynamicContent and Email bundles

The following members now declare native types. Passed values must satisfy them, and overrides or implementations must declare compatible signatures.

| Class, interface or trait | Member | New type |
| --- | --- | --- |
| `Mautic\CampaignBundle\Entity\Campaign` | `addEvent()` `$key` | `int\|string` |
| `Mautic\CampaignBundle\Entity\ChannelInterface` | `setChannelId()` `$id` | `int\|string\|null` |
| `Mautic\CampaignBundle\Entity\Event`, `Mautic\CampaignBundle\Entity\LeadEventLog` | `setChannelId()` `$channelId` | `int\|string\|null` |
| `Mautic\CampaignBundle\Entity\EventRepository` | `getLeadTriggeredEvents()` `$leadId` | `int` |
| `Mautic\CampaignBundle\Event\ContextTrait` | `checkContext()` `$eventType` | `string` |
| `Mautic\CampaignBundle\Event\ScheduledEvent` | `checkContext()` `$eventType` | `string` |
| `Mautic\CampaignBundle\Executioner\ContactFinder\Limiter\ContactLimiter` | `reduceCampaignLimitRemaining()` `$reduction` | `int` |
| `Mautic\CampaignBundle\Executioner\EventExecutioner` | `recordLogsAsFailedForEvent()` `$reason` | `?string` |
| `Mautic\CampaignBundle\Executioner\Helper\InactiveHelper` | `getCollectionByDecisionId()` `$decisionId` | `int\|string\|null` |
| `Mautic\CampaignBundle\Helper\RemovedContactTracker` | `clearRemovedContact()`, `wasContactRemoved()` `$contactId` | `int\|string` |
| `Mautic\CampaignBundle\Membership\Action\Adder` | `createNewMembership()` `$isManualAction` | `bool` |
| `Mautic\CampaignBundle\Membership\Exception\RunLimitReachedException` | `__construct()` `$contactsProcessed` | `int` |
| `Mautic\ChannelBundle\Entity\MessageQueue` | `getChannelId()` return | `?int` |
| `Mautic\ChannelBundle\Entity\MessageRepository` | `getMessageChannels()` `$messageId` | `int` |
| `Mautic\ChannelBundle\Entity\MessageRepository` | `getChannelMessageByChannelId()` `$channelId` | `int` |
| `Mautic\ChannelBundle\Event\MessageQueueBatchProcessEvent` | `__construct()` `$channel`, `$channelId` | `int\|string`, `int` |
| `Mautic\ChannelBundle\Event\MessageQueueBatchProcessEvent` | `getChannel()` return, `getChannelId()` return | `int\|string`, `int` |
| `Mautic\ChannelBundle\Event\MessageQueueProcessEvent` | `checkContext()` `$channel` | `string` |
| `Mautic\ChannelBundle\Helper\ChannelListHelper` | `getFeatureChannels()` `$features` | `array\|string` |
| `Mautic\ChannelBundle\Helper\ChannelListHelper` | `getChannelLabel()` `$channel` | `string` |
| `Mautic\DynamicContentBundle\Entity\DynamicContent` | `setSentCount()` `$sentCount` | `int` |
| `Mautic\DynamicContentBundle\Entity\DynamicContentRepository` | `upSentCount()` `$id` | `int\|string` |
| `Mautic\DynamicContentBundle\Entity\DynamicContentRepository` | `getDynamicContentForSlotFromCampaign()` `$slot` | `string` |
| `Mautic\DynamicContentBundle\Entity\Stat` | `addSentDetails()` `$details` | `mixed` |
| `Mautic\DynamicContentBundle\Model\DynamicContentModel` | `setSlotContentForLead()` `$slot` | `string` |
| `Mautic\EmailBundle\Entity\Copy` | `setId()` `$id` | `string` |
| `Mautic\EmailBundle\Entity\CopyRepository` | `findByHash()` `$subject` | `?string` |
| `Mautic\EmailBundle\Entity\StatDeviceRepository` | `getDeviceStats()` `$emailIds` | `array\|int\|string\|null` |
| `Mautic\EmailBundle\Event\MonitoredEmailEvent` | `getData()` `$bundleKey`, `$folderKey` | `string`, `string` |
| `Mautic\EmailBundle\Helper\StatsCollectionHelper` | `fetchSentStats()`, `fetchOpenedStats()`, `fetchFailedStats()`, `fetchClickedStats()`, `fetchBouncedStats()`, `fetchUnsubscribedStats()` return | `array` |
| `Mautic\EmailBundle\Model\TransportCallback` | `addFailureByContactId()` `$id` | `int` |
| `Mautic\EmailBundle\MonitoredEmail\Attachment` | `$id`, `$name`, `$filePath` | `?string` |
| `Mautic\EmailBundle\MonitoredEmail\Message` | `replaceInternalLinks()` `$baseUri` | `string` |
| `Mautic\EmailBundle\MonitoredEmail\Processor\Bounce\BodyParser` | `getBounce()` `$contactEmail` | `?string` |
| `Mautic\EmailBundle\MonitoredEmail\Processor\Bounce\BodyParser` | `parse()` `$body`, `$knownEmail` | `string`, `?string` |
| `Mautic\EmailBundle\MonitoredEmail\Processor\Bounce\BouncedEmail` | `getBounceAddress()` return, `setBounceAddress()` `$bounceAddress` | `?string`, `?string` |
| `Mautic\EmailBundle\MonitoredEmail\Search\ContactFinder` | `find()` `$contactEmail`, `findByAddress()` `$address` | `?string`, `?string` |

#### Integration data and additional array parameters

- `Mautic\PluginBundle\Entity\IntegrationEntity::getInternal()` now returns `?array`, and `setInternal()` accepts `?array $internal`: `null` remains valid. `Mautic\PluginBundle\Entity\Integration::getApiKeys()` returns `array`, and `setApiKeys()` requires `array $apiKeys`; pass `[]` rather than `null` for empty keys. Overrides of these getters must declare compatible return types.
- `Mautic\PluginBundle\Integration\AbstractIntegration::populateMauticLeadData()` and its override in `MauticPlugin\MauticCrmBundle\Integration\ZohoIntegration` now take `?array $config = []`. Both arrays and `null` are accepted; an override restricted to `array $config` is incompatible with the nullable parent parameter.

The following parameters require arrays, including when explicitly passing an empty value.

| Class and method | Parameters |
| --- | --- |
| `Mautic\ConfigBundle\Event\ConfigEvent::setNormData()` | `$normData` |
| `Mautic\IntegrationsBundle\Entity\ObjectMapping::setInternalStorage()` | `$internalStorage` |
| `Mautic\SmsBundle\Entity\Stat::setDetails()` | `$details` |
| `Mautic\StageBundle\Model\StageModel::getStageLineChartData()` | `$filter` |
| `MauticPlugin\MauticFocusBundle\Entity\Focus::setProperties()` | `$properties` |
| `MauticPlugin\MauticFocusBundle\Entity\Focus::setUtmTags()` | `$utmTags` |
| `Mautic\PluginBundle\Integration\AbstractIntegration::getRequestToken()` | `$settings` |
| `Mautic\PluginBundle\Integration\AbstractIntegration::populateLeadData()` | `$config` |
| `Mautic\PluginBundle\Integration\AbstractIntegration::appendToForm()` | `$data` |
| `Mautic\PluginBundle\Integration\AbstractIntegration::modifyForm()` | `$options` |
| `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration::pushLead()` | `$config` |
| `Mautic\CoreBundle\Helper\Chart\ChartQuery::applyFilters()`, `prepareTimeDataQuery()`, `getCountQuery()`, `count()` | `$filters` |
| `Mautic\CoreBundle\Helper\Chart\ChartQuery::count()` | `$options` |
| `Mautic\LeadBundle\Model\LeadModel::getTopOwners()`, `getTopCreators()` | `$filters` |
| `Mautic\AssetBundle\Model\AssetModel::getDownloadsLineChartData()` | `$filter` |
| `Mautic\AssetBundle\Model\AssetModel::getAssetList()` | `$filters` |
| `Mautic\DashboardBundle\Model\DashboardModel::populateWidgetsContent()`, `populateWidgetContent()` | `$filter` |
| `Mautic\WebhookBundle\Model\WebhookModel::serializeData()` | `$groups` |
| `Mautic\PluginBundle\Helper\IntegrationHelper::getUserProfiles()` | `$fields` |

`AssetModel`, `DashboardModel`, `WebhookModel` and `IntegrationHelper` are final; their entries affect callers, not subclass overrides. In addition, `DashboardModel::populateWidgetsContent()` requires `array|Doctrine\ORM\Tools\Pagination\Paginator &$widgets`. Pass a variable containing an array or that paginator, preserving the by-reference argument.

#### Native types in CRM integrations

The following members now declare native types. Passed values must satisfy them, and overrides or implementations must declare compatible signatures.

| Class, interface or trait | Member | New type |
| --- | --- | --- |
| `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration` | `$helper` property | `?MauticPlugin\MauticCrmBundle\Api\CrmApi` |
| `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration` | `getFetchQuery()` return | `?array` |
| `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration` | `getBlankFieldsToUpdate()` return | `array` |
| `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration` | `getBlankFieldsToUpdateInMautic()` `$objectFields` | `array` |
| `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration` | `getMauticCompany()` `$data`, `$object` | `mixed`, `?string` |
| `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration` | `getFormFieldsByObject()` `$object` | `string` |
| `MauticPlugin\MauticCrmBundle\Integration\DynamicsIntegration` | `populateLeadData()` `$object` | `string` |
| `MauticPlugin\MauticCrmBundle\Integration\HubspotIntegration` | `formatLeadDataForCreateOrUpdate()` `$lead` | `Mautic\LeadBundle\Entity\Lead` |
| `MauticPlugin\MauticCrmBundle\Integration\HubspotIntegration` | `getCompanies()` `$executed` | `?int` |
| `MauticPlugin\MauticCrmBundle\Integration\HubspotIntegration` | `getCompanies()` return | `Mautic\LeadBundle\Entity\Company\|int\|null` |

A plugin integration that extends `CrmAbstractIntegration` and overrides `getFetchQuery()` or `getBlankFieldsToUpdate()` must add a compatible return type, and one that redeclares `$helper` must use the same property type.

These `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration` methods now declare native parameter types. Overrides may keep these parameters untyped, but a narrower native type is incompatible. Callers passing other values now hit a `TypeError`.

| Method | Parameter types |
| --- | --- |
| `amendLeadDataBeforeMauticPopulate()` | `mixed $data`, `?string $object` |
| `amendLeadDataBeforePush()` | `array &$mappedData` |
| `getBlankFieldsToUpdate()` | `?array $sfRecord` |
| `getLeads()` | `array\|string\|null $query`, `array\|int\|null &$executed` |
| `getPriorityFieldsForIntegration()`, `getPriorityFieldsForMautic()` | `?string $entityObject` |
| `prepareFieldsForPush()` | `array $fields` |

`MauticPlugin\MauticCrmBundle\Integration\ZohoIntegration::getCompanies()` now takes `array|string|null $query` and `?int &$executed`.

The unused `MauticPlugin\MauticCrmBundle\Integration\CrmAbstractIntegration::$auth` property was removed. Declare it in your own integration if you rely on it.

#### Native types in Lead, Form, Notification, Sms and Webhook bundles

The following members now declare native types. Passed values must satisfy them, and overrides or implementations must declare compatible signatures.

Use the declaration from the "New type" column instead of the untyped one. For example, call `Mautic\FormBundle\Helper\TokenHelper::findFormTokens(string $content)` with a string; `null` now throws a `TypeError`.

| Class, interface or trait | Member | New type |
| --- | --- | --- |
| `Mautic\FormBundle\Entity\Field` | `setContainerAttributes()` | `?string` |
| `Mautic\FormBundle\Entity\Submission` | `setTrackingId()` | `?string` |
| `Mautic\FormBundle\Form\Type\FormFieldTrait` | `getFormFields()` `$formId` | `int\|string` |
| `Mautic\FormBundle\Form\Type\SortableListTrait` | `addSortableList()` `$listName`, `$listData`, `$formName` | `string`, `?array`, `string` |
| `Mautic\FormBundle\Helper\TokenHelper` | `findFormTokens()` `$content` | `string` |
| `Mautic\LeadBundle\Controller\FrequencyRuleTrait` | `$dncChannels` | `?array` |
| `Mautic\LeadBundle\Deduplicate\Helper\MergeValueHelper` | `isNotEmpty()` `$value` | `mixed` |
| `Mautic\LeadBundle\Entity\CustomFieldEntityTrait` (`Lead`, `Company`) | `__get()` `$name`, `__set()` `$name`, `$value` | `string`, `string`, `mixed` |
| `Mautic\LeadBundle\Entity\CustomFieldEntityTrait` (`Lead`, `Company`) | `getEventData()` `$key`, return; `setEventData()` `$key`, `$value` | `string`, `mixed`; `string`, `mixed` |
| `Mautic\LeadBundle\Entity\CustomFieldRepositoryInterface`, `Mautic\LeadBundle\Entity\LeadRepository`, `Mautic\LeadBundle\Entity\CompanyRepository` | `getEntitiesOrmQueryBuilder()` `$order` | `string` |
| `Mautic\LeadBundle\Entity\DoNotContact` | `getChannelId()` return | `?int` |
| `Mautic\LeadBundle\Entity\DoNotContactRepository` | `getTimelineStats()` `$leadId` | `?int` |
| `Mautic\LeadBundle\Entity\FrequencyRuleRepository` | `getFrequencyRules()` `$channel`, `$leadIds` | `?string`, `array\|int\|null` |
| `Mautic\LeadBundle\Entity\Import` | `setLastLineImported()` `$line` | `int` |
| `Mautic\LeadBundle\Entity\Lead` | `addCompanyChangeLogEntry()` `$action`, `$company` | `string`, `int\|string\|null` |
| `Mautic\LeadBundle\Entity\Lead` | `setActualPoints()` `$points` | `int` |
| `Mautic\LeadBundle\Entity\Lead` | `setInternal()` `$internal` | `array` |
| `Mautic\LeadBundle\Entity\Lead` | `stageChangeLogEntry()` `$action` | `string` |
| `Mautic\LeadBundle\Entity\LeadEventLogRepository` | `getFailedRows()` `$importId` | `int` |
| `Mautic\LeadBundle\Entity\LeadEventLogRepository` | `getSpecificRows()` `$objectId` | `int` |
| `Mautic\LeadBundle\Entity\MergeRecordRepository` | `findMergedContact()` `$id` | `mixed` |
| `Mautic\LeadBundle\Entity\TagRepository` | `checkLeadByTags()` `$tags` | `?array` |
| `Mautic\LeadBundle\Entity\UtmTag` | `setUrl()` `$url`, `getUrl()` return | `?string` |
| `Mautic\LeadBundle\Event\LeadChangeEvent` | `__construct()` `$newTrackingId`, `getNewTrackingId()` return | `?string`, `?string` |
| `Mautic\LeadBundle\Event\LeadTimelineEvent` | `getCountGroupingUnit()` return, `setCountOnly()` `$groupUnit` | `?string`, `?string` |
| `Mautic\LeadBundle\Event\LeadTimelineEvent` | `addSerializerGroup()` `$group` | `array\|string` |
| `Mautic\LeadBundle\Helper\FormFieldHelper` | `validateProperties()` `$type` | `?string` |
| `Mautic\LeadBundle\Helper\PrimaryCompanyHelper` | `mergePrimaryCompanyWithProfileFields()` `$contactId` | `int\|string\|null` |
| `Mautic\LeadBundle\Helper\Progress` | `setDone()` `$done` | `int` |
| `Mautic\LeadBundle\Segment\ContactSegmentFilter` | `getParameterHolder()` `$argument` | `array\|string` |
| `Mautic\LeadBundle\Segment\Query\QueryBuilder` | `addJoinCondition()` `$expr` | `Doctrine\DBAL\Query\Expression\CompositeExpression\|string` |
| `Mautic\LeadBundle\Segment\Stat\SegmentDependencies` | `getChannelsIds()` `$segmentId` | `int` |
| `Mautic\LeadBundle\Segment\TableSchemaColumnsCache` | `getColumns()` `$tableName` | `string` |
| `Mautic\LeadBundle\Tracker\DeviceTracker` | `createDeviceFromUserAgent()` `$userAgent` | `?string` |
| `Mautic\NotificationBundle\Api\AbstractNotificationApi` | `sendNotification()` `$id` | `array\|string` |
| `Mautic\NotificationBundle\Api\OneSignalApi` | `sendNotification()` `$playerId` | `array\|string` |
| `Mautic\NotificationBundle\Entity\NotificationRepository` | `upCount()` `$id` | `int\|string` |
| `Mautic\NotificationBundle\Entity\Stat` | `addClickDetails()` `$details` | `mixed` |
| `Mautic\NotificationBundle\Model\NotificationModel` | `getNotificationStatByLeadId()` `$notificationId`, `$leadId` | `int\|string`, `int\|string` |
| `Mautic\SmsBundle\Callback\HandlerContainer` | `getHandler()` `$transportName` | `string` |
| `Mautic\SmsBundle\Entity\SmsRepository` | `upCount()` `$id` | `int\|string` |
| `Mautic\SmsBundle\Helper\SmsHelper` | `unsubscribe()` `$number` | `string` |
| `Mautic\WebhookBundle\Entity\EventRepository` | `getEntitiesByEventType()` `$type` | `string` |
| `Mautic\WebhookBundle\Entity\Webhook` | `setPayload()` `$payload` | `?array` |
| `Mautic\WebhookBundle\Http\Client` | `post()` `$url` | `string` |

#### Native types in Core, Dashboard, Lead and Plugin bundles

The following members now declare native types. Passed values must satisfy them, and overrides or implementations must declare compatible signatures.

| Class, interface or trait | Member | New type |
| --- | --- | --- |
| `Mautic\CoreBundle\Doctrine\AbstractMauticMigration` | `findPropertyName()` `$table`, `$type`, `$suffix` | `string` |
| `Mautic\CoreBundle\Doctrine\AbstractMauticMigration` | `generatePropertyName()`, `generateKeys()` `$table` | `string` |
| `Mautic\CoreBundle\Event\BuilderEvent` | `addToken()` `$key`, `$value` | `string` |
| `Mautic\CoreBundle\EventListener\ChannelTrait` | `getChannelEntity()`, `getChannelEntityName()` `$channelId` | `int\|string\|null` |
| `Mautic\CoreBundle\Helper\AbstractFormFieldHelper` | `formatList()` `$choices` | `array` |
| `Mautic\CoreBundle\Helper\Chart\ChartQuery` | `prepareTable()` `$table` and return | `string` |
| `Mautic\DashboardBundle\Event\WidgetFormEvent` | `setType()` `$type`, `getType()` return | `?string` |
| `Mautic\DashboardBundle\Event\WidgetFormEvent` | `setForm()` `$form` | `array` |
| `Mautic\LeadBundle\Form\Type\FilterTrait` | `buildFiltersForm()` `$currentListId` | `int\|string\|null` |
| `Mautic\LeadBundle\Model\FieldModel` | `getGroupFields()` `$group` | `string` |
| `Mautic\PluginBundle\Helper\Cleaner` | `clean()` `$value` | `string\|int\|float\|bool\|null` |
| `Mautic\PluginBundle\Helper\oAuthHelper` | `encode()` `$string` | `string\|int\|float\|bool\|null` |

#### Object parameters and widened date types

- `Mautic\CoreBundle\Security\Permissions\AbstractPermissions::addStandardFormFields()` and `addManageFormFields()`, and `Mautic\PluginBundle\Integration\AbstractIntegration::modifyForm()`, require `Symfony\Component\Form\FormBuilderInterface $builder`.
- The following setters require `Doctrine\Common\Collections\Collection`, not a plain array. Pass a collection such as `new ArrayCollection($items)` (with the expected entity objects): `Mautic\PageBundle\Entity\Redirect::setTrackables()`, `Mautic\WebhookBundle\Entity\Event::setQueues()`, `Mautic\ChannelBundle\Entity\Message::setChannels()`, `Mautic\LeadBundle\Entity\Lead::setGroupScores()`, and `Mautic\WebhookBundle\Entity\Webhook::setEvents()` / `addLogs()`.
- These association setters require non-null entity objects rather than IDs or `null`. Use the entity or an entity-manager reference:

    | Method | Parameter type |
    | --- | --- |
    | `Mautic\LeadBundle\Entity\CompanyLead::setCompany()` | `Mautic\LeadBundle\Entity\Company` |
    | `Mautic\LeadBundle\Entity\FrequencyRule::setLead()` | `Mautic\LeadBundle\Entity\Lead` |
    | `Mautic\LeadBundle\Entity\LeadCategory::setCategory()` | `Mautic\CategoryBundle\Entity\Category` |
    | `Mautic\LeadBundle\Entity\ListLead::setList()` | `Mautic\LeadBundle\Entity\LeadList` |
    | `Mautic\DynamicContentBundle\Entity\DynamicContentLeadData::setLead()` | `Mautic\LeadBundle\Entity\Lead` |
    | `Mautic\UserBundle\Entity\UserToken::setUser()` | `Mautic\UserBundle\Entity\User` |

- `Mautic\CoreBundle\Helper\Chart\ChartQuery::loadAndBuildTimeData()` / `fetchCountDateDiff()` and `Mautic\AssetBundle\Entity\DownloadRepository::getHttpStatuses()` require `Doctrine\DBAL\Query\QueryBuilder $query`; an ORM query builder is not compatible.
- `Mautic\CampaignBundle\Entity\LeadRepository::checkLeadInCampaigns()` and `Mautic\LeadBundle\Entity\LeadDeviceRepository::getDevice()` require `Mautic\LeadBundle\Entity\Lead $lead`. Pass a contact entity rather than its ID. `LeadDeviceRepository` is final, so its change affects callers only.
- `Mautic\AssetBundle\Entity\DownloadRepository::getDownloadCountsByPage()` and `getDownloadCountsByEmail()` widen `$fromDate` from `?\DateTime` to `?\DateTimeInterface`. Plugin overrides must accept `?\DateTimeInterface` (or a wider type); keeping `?\DateTime` rejects immutable dates accepted by the parent and causes an incompatible-signature error. The email method's `$toDate` remains `?\DateTime`.

#### Native types in Page, Plugin, Point, Report, Stats, User and Integrations bundles

The following members now declare native types. Passed values must satisfy them, and overrides or implementations must declare compatible signatures.

Use the declaration from the "New type" column instead of the untyped one. For example, call `Mautic\PageBundle\Helper\TokenHelper::findPageTokens(string $content)` with a string and the `updateLead()` methods with integer contact IDs; `null` now throws a `TypeError`.

| Class, interface or trait | Member | New type |
| --- | --- | --- |
| `Mautic\IntegrationsBundle\Auth\Support\Oauth2\Token\IntegrationToken` | `__construct()` `$expiresAt` | `int\|string\|null` |
| `Mautic\IntegrationsBundle\Entity\ObjectMapping` | `appendToInternalStorage()` `$key`, `$value` | `int\|string`, `mixed` |
| `Mautic\IntegrationsBundle\Event\MappedIntegrationObjectTokenEvent` | `addToken()` `$objectName`, `$objectLink` | `string`, `string` |
| `Mautic\IntegrationsBundle\Facade\EncryptionService` | `decrypt()` `$keys` | `array\|string` |
| `Mautic\IntegrationsBundle\Sync\DAO\Sync\Report\ReportDAO` | `getInformationChangeRequest()` `$objectName`, `$objectId` | `string`, `int\|string\|null` |
| `Mautic\IntegrationsBundle\Sync\ValueNormalizer\ValueNormalizerInterface` | `normalizeForMautic()` `$type` | `mixed` |
| `Mautic\PageBundle\Entity\Page` | `setSessionId()` `$id`, `getSessionId()` return | `?string` |
| `Mautic\PageBundle\Entity\PageRepository` | `upHitCount()` `$id` | `?int` |
| `Mautic\PageBundle\Entity\RedirectRepository` | `upHitCount()` `$id` | `int` |
| `Mautic\PageBundle\Entity\VideoHit` | `setReferer()`, `setUrl()` parameters, `getReferer()`, `getUrl()` returns | `?string` |
| `Mautic\PageBundle\Entity\VideoHit` | `setTimeWatched()` `$timeWatched` | `int\|string\|null` |
| `Mautic\PageBundle\Entity\VideoHitRepository` | `updateLead()` `$fromLeadId`, `$toLeadId` | `int`, `int` |
| `Mautic\PageBundle\Event\PageHitEvent` | `__construct()` `$code`, `getCode()` return | `int` |
| `Mautic\PageBundle\Event\UntrackableUrlsEvent` | `addNonTrackable()` `$url` | `string` |
| `Mautic\PageBundle\Event\VideoHitEvent` | `__construct()` `$code`, `getCode()` return | `string` |
| `Mautic\PageBundle\Helper\TokenHelper` | `findPageTokens()` `$content` | `string` |
| `Mautic\PageBundle\Tests\PageTestAbstract` | static `$mockId`, static `$mockName` | `int`, `string` |
| `Mautic\PluginBundle\EventListener\PushToIntegrationTrait` | `pushIt()` `$lead`, `$errors` | `?Mautic\LeadBundle\Entity\Lead`, `array` |
| `Mautic\PluginBundle\Form\Type\FieldsTypeTrait` | `buildFormFields()` `$limit`, `$start` | `int\|string`, `int` |
| `Mautic\PluginBundle\Form\Type\FieldsTypeTrait` | `configureFieldOptions()` `$object` | `string` |
| `Mautic\PointBundle\Entity\LeadPointLogRepository` | `updateLead()` `$fromLeadId`, `$toLeadId` | `int`, `int` |
| `Mautic\PointBundle\Entity\LeadTriggerLogRepository` | `updateLead()` `$fromLeadId`, `$toLeadId` | `int`, `int` |
| `Mautic\PointBundle\Entity\Trigger` | `addTriggerEvent()` `$key` | `int\|string\|null` |
| `Mautic\ReportBundle\Entity\ReportRepository` | `findReportsWithGraphs()` `$ownedBy` | `?int` |
| `Mautic\ReportBundle\Event\AbstractReportEvent` | `checkContext()` `$context` | `array\|string` |
| `Mautic\ReportBundle\Event\ReportDataEvent` | `__construct()` `$totalResults` | `int\|string` |
| `Mautic\ReportBundle\Event\ReportGraphEvent` | `getOptions()` `$graph` | `string` |
| `Mautic\ReportBundle\Event\ReportQueryEvent` | `__construct()` `$totalResults` | `int\|string` |
| `Mautic\ReportBundle\Helper\ReportHelper` | `getReportBuilderFieldType()` `$type`, return | `string` |
| `Mautic\ReportBundle\Model\ExportHandler` | `getPath()` `$fileName` | `string` |
| `Mautic\ReportBundle\Scheduler\BuilderInterface` | `build()` return | `Recurr\Rule` |
| `Mautic\StatsBundle\Aggregate\Collection\DAO\StatDAO` | `addStat()` `$key`, `getStat()` `$key` | `int\|string` |
| `Mautic\StatsBundle\Aggregate\Collection\StatCollection` | `addStatByDateTimeStringInUTC()` `$count` | `int\|string` |
| `Mautic\StatsBundle\Event\AggregateStatRequestEvent` | `__construct()` `$fromDateTime`, `$toDateTime`; `getFromDateTime()`, `getToDateTime()` return | `DateTime` |
| `Mautic\StatsBundle\Event\Options\FetchOptions` | `getOption()` `$default` | `mixed` |
| `Mautic\UserBundle\Entity\RoleRepository` | `getUserCount()` `$roleIds` | `array\|int` |
| `Mautic\UserBundle\Entity\UserRepository` | `setLastLogin()` `$user`, `setLastActive()` `$user` | `Mautic\UserBundle\Entity\User` |
| `Mautic\UserBundle\Event\AuthenticationContentEvent` | `addContent()` `$content` | `string` |
| `Mautic\UserBundle\Event\AuthenticationEvent` | `setFailedAuthenticationMessage()` `$message`, `getIntegration()` `$integrationName` | `string` |
| `Mautic\UserBundle\Event\LogoutEvent` | `setPostSessionItem()` `$key`, `$value` | `string`, `mixed` |
| `Mautic\UserBundle\Security\SAML\User\UserCreator` | `__construct()` `$defaultRole` | `int\|string\|null` |

`Mautic\ReportBundle\Event\AbstractReportEvent::checkContext()` also compares a string `$context` strictly. Numeric strings no longer match by loose equality: for the stored context `'10'`, `checkContext('1e1')` now returns `false`. Pass the exact context or its prefix.

#### Plugin integration events and report system flag

- The `Mautic\PluginBundle\Event` classes `PluginIntegrationAuthCallbackUrlEvent`, `PluginIntegrationAuthRedirectEvent`, `PluginIntegrationEvent`, `PluginIntegrationFormBuildEvent`, `PluginIntegrationFormDisplayEvent`, `PluginIntegrationKeyEvent` and `PluginIntegrationRequestEvent` now require `Mautic\PluginBundle\Integration\AbstractIntegration $integration` in the constructor instead of `UnifiedIntegrationInterface`. `getIntegration()` already required that type.
- `Mautic\PluginBundle\Event\AbstractPluginIntegrationEvent::$integration` now has the native `AbstractIntegration` type. A subclass that redeclares it must use the same type.
- `Mautic\ReportBundle\Entity\Report::setSystem()` takes `?bool $system`; `null` is stored as `false`.

#### Nullable booleans and caller-only type changes

These setters now take `?bool`: `Mautic\CampaignBundle\Entity\LeadEventLog::setNonActionPathTaken()`, `Mautic\EmailBundle\Entity\Email::setUseOwnerAsMailer()` / `setPublicPreview()`, `Mautic\FormBundle\Entity\Field::setShowLabel()` / `setShowWhenValueExists()` / `setAlwaysDisplay()`, and `Mautic\LeadBundle\Entity\CompanyLead::setPrimary()`. Pass `true`, `false` or `null`. Non-boolean scalars can be coerced by callers without strict types, but are rejected by callers using `declare(strict_types=1)`.

The following classes are final; update callers rather than overrides:

- `Mautic\UserBundle\Model\RoleModel::setRolePermissions()` requires `?array $rawPermissions`. Arrays and `null` remain valid; other values are rejected.
- `Mautic\CampaignBundle\Entity\CampaignRepository::getContactSingleSegmentByCampaign()` requires `int|string|null $contactId`. Pass the contact ID or `null`, not a contact object.
- `Mautic\CoreBundle\Helper\PRedisConnectionHelper::getRedisEndpoints()` requires `iterable|string $configuredUrls`. Pass a URL string or an iterable of URLs; `null` is not accepted.
- `Mautic\CoreBundle\ErrorHandler\ErrorHandler::handleError()` requires `int $level` and `string $message`, `handleException()` requires `\Throwable $exception`, and `prepareExceptionForOutput()` requires `\Throwable|Symfony\Component\ErrorHandler\Exception\FlattenException $exception`. `setDebugLogger()` takes `?Psr\Log\LoggerInterface $logger`, and `getDebugLogger()` now returns `?Psr\Log\LoggerInterface`.
- `Mautic\CoreBundle\Event\CustomAssetsEvent` methods used by plugin listeners now have native parameter types: `addCustomDeclaration(string $declaration)`, `addScript(string|array $script, ..., ?string $name = null)`, `addScriptDeclaration(string $script)`, `addStylesheet(string|array $stylesheet)` and `addStyleDeclaration(string $styles)`. Callers with `declare(strict_types=1)` must pass these types.

#### Message queues, notifications and statistics

Update plugin calls to match the parameter types below. Incompatible arguments can raise a `TypeError`. Pass a `\DateTimeInterface` instance for the queue start time and convert numeric notification user IDs and limits to integers. The global `prof_flag()` function now requires a string label (`string $str`).

| Class | Method | Newly typed parameters |
| --- | --- | --- |
| `Mautic\ChannelBundle\Entity\MessageQueueRepository` | `findMessage()` | `string $channel`, `int\|string $channelId`, `int\|string $leadId` |
| `MessageQueueRepository` | `getQueuedMessages()` | `int $limit`, `\DateTimeInterface $processStarted`, `?string $channel`, `int\|string\|null $channelId` |
| `MessageQueueRepository` | `getQueuedChannelCount()` | `string $channel` |
| `Mautic\ChannelBundle\Model\MessageQueueModel` | `processFrequencyRules()` | `int\|string\|null $campaignEventId` |
| `MessageQueueModel` | `sendMessages()` | `?string $channel`, `int\|string\|null $channelId` |
| `MessageQueueModel` | `reschedule()` | `int\|string\|null $leadId`, `?string $channel`, `int\|string\|null $channelId` |
| `Mautic\CoreBundle\Entity\NotificationRepository` | `markAllReadForUser()` | `?int $userId` |
| `NotificationRepository` | `clearNotificationsForUser()` | `?int $userId`, `?int $id`, `?int $limit` |
| `NotificationRepository` | `getNotifications()` | `?int $userId`, `int\|string\|null $afterId`, `?string $type`, `?int $limit` |

For `Mautic\StatsBundle\Aggregate\Helper\CalculatorHelper`, pass a year as an integer or string. Format other periods as strings before calling these methods. Each label method also requires a `string $labelFormat`.

| Methods | Period parameter | Example |
| --- | --- | --- |
| `getYearLabel()`, `getYearDateString()` | `int\|string $year` | `2026` |
| `getMonthLabel()`, `getMonthDateString()` | `string $month` | `'2026-03'` |
| `getDayLabel()`, `getDayDateString()` | `string $day` | `'2026-03-16'` |
| `getWeekDateString()` | `string $date` | `'2026-12'` (week 12) |
| `getHourLabel()`, `getHourDateString()` | `string $hour` | `'2026-03-16 09'` |

#### Legacy integration parameters

`Mautic\PluginBundle\Integration\AbstractIntegration` methods now declare native parameter types (#18632). Overrides may keep these parameters untyped, but a narrower native type is incompatible. Callers passing other values now hit a `TypeError`.

| Method | Parameter types |
| --- | --- |
| `buildIntegrationEntities()` | `string $integrationEntity`, `string $internalEntity` |
| `cleanPushData()` | `string\|int\|float\|bool\|null $value` |
| `cleanupFromSync()` | `array &$leadsToSync` |
| `convertLeadFieldKey()` | `array $field` |
| `createIntegrationEntity()` | `int\|string\|null $integrationEntityId`, `?string $internalEntity`, `int\|string\|null $internalEntityId` |
| `extractAuthKeys()` | `mixed $data`, `?string $tokenOverride` |
| `getContactTimelineLink()` | `int\|string $contactId` |
| `getErrorsFromResponse()` | `mixed $response` |
| `getLeadDoNotContact()` | `int\|string $leadId` |
| `getLeadDoNotContactByDate()` | `array $records`, `?string $object`, `Mautic\LeadBundle\Entity\Lead $lead`, `array $integrationData` |
| `getPublicActivity()`, `getUserData()` | `array $identifier`, `array &$socialCache` |
| `mergeApiKeys()` | `?array $withKeys` |
| `populateMauticLeadData()` | `array $data` |
| `prepareFieldsForSync()` | `array $fields`, `array $keys` |
| `prepareRequest()` | `?string $authType` |
| `prepareResponseForExtraction()` | `mixed $data` |

`getLeadDoNotContactByDate()` now also declares an `array` return type, so overrides must add `: array`.

#### Integration repository parameters

When calling `Mautic\PluginBundle\Entity\IntegrationEntityRepository`, pass entity names as strings and IDs as integers or strings. For a single ID, call `getIntegrationEntity()` or wrap the ID in an array for `getIntegrationEntities()`. Pass date strings or `null` for the date range. Incompatible values can raise a `TypeError`.

| Method | Newly typed parameters |
| --- | --- |
| `getIntegrationEntity()` | `string $integration`, `string $integrationEntity`, `string $internalEntity`, `int\|string $internalEntityId`, `?string $leadFields` |
| `getIntegrationEntities()` | `string $integration`, `string $integrationEntity`, `string $internalEntity`, `array $internalEntityIds` |
| `findLeadsToUpdate()` | `?string $fromDate`, `?string $toDate` |
| `findLeadsToCreate()` | `string $integration`, `string $leadFields`, `?string $fromDate`, `?string $toDate` |
| `getIntegrationEntityCount()` | `int\|string $leadId`, `?string $integration`, `?string $integrationEntity`, `?string $internalEntity` |
| `getIntegrationEntityByLead()` | `int\|string $leadId`, `?string $integrationEntity`, `?string $internalEntity` |
| `findLeadsToDelete()`, `updateErrorLeads()` | `int\|string $leadId` |

#### Native array and iterable property types

Properties previously documented only with `@var array` or `@var iterable` now declare native types (#18087). A subclass redeclaring an inherited non-private property must retain its type; removing the type or changing `iterable` to `array` is incompatible. Assignments must also satisfy the declared type. Classes using these traits and redeclaring their properties must keep compatible types, visibility, staticness and defaults.

All listed properties are `array` except `LeadModel::$leadFields`, which is `iterable`.

| Class or trait | Properties |
| --- | --- |
| `Mautic\ApiBundle\Controller\CommonApiController` | `$dataInputMasks`, `$routeParams`, `$entityRequestParameters` |
| `Mautic\CoreBundle\Security\Permissions\AbstractPermissions` | `$permissions` |
| `Mautic\CoreBundle\Entity\CommonRepository` | `$advancedFilterCommands` |
| `Mautic\CoreBundle\Helper\Chart\AbstractChart` | `$datasets`, `$labels`, `$colors` |
| `Mautic\CoreBundle\Helper\Chart\ChartQuery` | `$sqlFormats`, `$mysqlTimeUnits` |
| `Mautic\CoreBundle\EventListener\CommonStatsSubscriber` | `$repositories`, `$permissions` |
| `Mautic\CampaignBundle\EventCollector\Accessor\Event\AbstractEventAccessor` | `$systemProperties` |
| `Mautic\CampaignBundle\Event\CampaignExecutionEvent` | `$eventArray` |
| `Mautic\LeadBundle\Model\LeadModel` | `$leadFields` (`iterable`), `$availableLeadFields` |
| `Mautic\EmailBundle\Model\EmailModel` | `$emailSettings` |
| `Mautic\EmailBundle\Mailer\Message\MauticMessage` | `$metadata` |
| `Mautic\DashboardBundle\EventListener\DashboardSubscriber` | `$types`, `$permissions` |
| `Mautic\CoreBundle\Entity\DynamicContentEntityTrait` | static `$defaultDynamicContent` |
| `Mautic\LeadBundle\Entity\CustomFieldRepositoryTrait` | `$customFieldList` |
| `Mautic\LeadBundle\Entity\OperatorListTrait` | `$typeOperators` |

For example, a plugin redeclaring `CommonApiController::$routeParams` must use `protected array $routeParams = [];`, and a `LeadModel` subclass redeclaring `$leadFields` must use `protected iterable $leadFields = [];`.

#### Native types in MauticCrmBundle API clients and transport

The following members now declare native types. Passed values must satisfy them, and overrides or implementations must declare compatible signatures.

| Class, interface or trait | Member | New type |
| --- | --- | --- |
| `MauticPlugin\MauticCrmBundle\Services\TransportInterface` | `post()`, `put()`, `get()`, `delete()` `$uri` | `string\|Psr\Http\Message\UriInterface` |
| `MauticPlugin\MauticCrmBundle\Services\TransportInterface` | `post()`, `put()`, `get()`, `delete()` return | `Psr\Http\Message\ResponseInterface` |
| `MauticPlugin\MauticCrmBundle\Api\ConnectwiseApi` | `updateContact()` `$id`, `getCampaignMembers()` `$campaignId` | `int\|string` |
| `MauticPlugin\MauticCrmBundle\Api\HubspotApi` | `createLead()` `$lead` | `Mautic\LeadBundle\Entity\Lead` |
| `MauticPlugin\MauticCrmBundle\Api\HubspotApi` | `getCompanies()` `$id` | `int\|string\|false` |
| `MauticPlugin\MauticCrmBundle\Api\HubspotApi` | `createProperty()` `$propertyName` | `string` |
| `MauticPlugin\MauticCrmBundle\Api\SugarcrmApi` | `createLead()` `$lead` | `Mautic\LeadBundle\Entity\Lead` |
| `MauticPlugin\MauticCrmBundle\Api\SugarcrmApi` | `getLeadFields()` `$object` | `?string` |
| `MauticPlugin\MauticCrmBundle\Api\SugarcrmApi` | `createLeadActivity()` `$object` | `string` |
| `MauticPlugin\MauticCrmBundle\Api\SugarcrmApi` | `getEmailBySugarUserId()`, `getIdBySugarEmail()` `$query` | `?array` |
| `MauticPlugin\MauticCrmBundle\Api\VtigerApi` | `getLeadFields()` `$object` | `string` |
| `MauticPlugin\MauticCrmBundle\Api\ZohoApi` | `getLeads()` `$id` | `array\|int\|string\|null` |
| `MauticPlugin\MauticCrmBundle\Api\ZohoApi` | `getCompanies()` `$id` | `int\|string\|null` |

#### Native property, parameter and return types on installer steps, events and entities

The following non-private properties now declare native types. Assignments must satisfy the declared type, and a subclass redeclaring an inherited property must keep a compatible type.

| Class | Property | Type |
| --- | --- | --- |
| `Mautic\InstallBundle\Configurator\Step\DoctrineStep` | `$driver`, `$host`, `$name`, `$user` | `?string` |
| `Mautic\InstallBundle\Configurator\Step\DoctrineStep` | `$port` | `int\|string\|null` |
| `Mautic\InstallBundle\Configurator\Step\UserStep` | `$firstname`, `$lastname`, `$email`, `$username`, `$password` | `?string` |
| `Mautic\CoreBundle\Event\BuilderEvent` | `$tokens`, `$abTestWinnerCriteria` | `array` |
| `Mautic\LeadBundle\Model\FieldModel` | static `$coreFields`, static `$coreCompanyFields` | `array` |
| `Mautic\LeadBundle\Tests\StandardImportTestHelper` | `$eventEntities` | `array` |
| `Mautic\LeadBundle\Tests\StandardImportTestHelper` | static `$csvPath`, static `$largeCsvPath` | `string` |
| `Mautic\LeadBundle\Tests\StandardImportTestHelper` | static `$initialList` | `array` |

For example, a test class extending `StandardImportTestHelper` and redeclaring these properties must use `protected array $eventEntities = [];`, `protected static string $csvPath;`, `protected static string $largeCsvPath;` and `protected static array $initialList = [];`.

The following methods now declare native types. Overrides must declare compatible signatures:

- `Mautic\DashboardBundle\Event\WidgetDetailEvent::setType()` now types its parameter as `?string` and `setErrorMessage()` as `string` (previously untyped).
- `Mautic\PageBundle\Entity\Hit::getReferer()` and `getUrl()` now declare a `?string` return type.

#### Remaining native types in Core, Lead, Plugin, Stats, User and CRM bundles

These methods now declare native parameter types. Pass a value of the listed type:

- `Mautic\CoreBundle\Helper\FileHelper::convertBytesToMegabytes(int|float $b)` and `convertMegabytesToBytes(int|float|string $mb)`. Passing `null` now throws a `TypeError`.
- `Mautic\LeadBundle\Entity\Lead::addPushIDEntry()` takes `string $identifier`, and `setTags()` takes `Doctrine\Common\Collections\Collection $tags`. Wrap an array of tags in an `ArrayCollection`.
- `Mautic\StatsBundle\Aggregate\Collection\StatCollection::addStatByDateTimeStringInUTC()` takes `string $dateTimeInUTC`.

These methods now declare a native return type. A subclass that overrides one of them must declare a compatible return type:

- `Mautic\LeadBundle\Entity\CustomFieldRepositoryTrait::getEntitiesWithCustomFields()`: `array`
- `Mautic\PluginBundle\Helper\IntegrationHelper::getShareButtons()`: `array`
- `Mautic\PluginBundle\Integration\AbstractIntegration::buildIntegrationEntities()`: `void`
- `Mautic\UserBundle\Model\UserModel::getPreference()`: `mixed`
- `MauticPlugin\MauticCrmBundle\Integration\SalesforceIntegration::getCompanyName()`: `?string`

These properties now declare a native type. A subclass that redeclares one of them must use the same type:

- `Mautic\LeadBundle\Entity\CustomFieldRepositoryTrait::$useDistinctCount`: `bool`
- `Mautic\LeadBundle\Model\LeadModel::$leadTrackingId`: `?string`

#### Native types in MauticFullContactBundle

The following classes are final; update callers rather than overrides. These parameters now have the native `string` type:

- `MauticPlugin\MauticFullContactBundle\Helper\LookupHelper::validateRequest()` `$oid`
- `MauticPlugin\MauticFullContactBundle\Services\FullContact_Company::lookupByDomain()` `$search`
- `MauticPlugin\MauticFullContactBundle\Services\FullContact_Location::normalizer()` and `enrichment()` `$place`
- `MauticPlugin\MauticFullContactBundle\Services\FullContact_Name::deducer()` and `stats()` `$value`, `parser()` `$name`
- `MauticPlugin\MauticFullContactBundle\Services\FullContact_Person::lookupByEmail()`, `lookupByEmailMD5()`, `lookupByPhone()` and `lookupByTwitter()` `$search`
