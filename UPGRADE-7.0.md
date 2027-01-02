# Backwards compatibility breaking changes

## Platform requirements
- The minimum required PHP version has been increased from **8.1** to **8.2**.
- The minimum required MySQL version has been increased from **5.7.14** to **8.4.0**.
- The minimum required MariaDB version has been increased from **10.2.7** to **10.11.0**.

## Removed features
- The ability to update Mautic in the browser (via user interface) has been removed. To update Mautic, use the **command line** instead.
- The API Limiter was removed temporarily. Shoud be added back before the M7-stable is released. https://github.com/mautic/mautic/pull/14876
- The `track_by_tracking_url` configuration setting has been removed. Identification of contacts via the `ct` parameter in tracking URLs was already the default behavior.

## Removed code

- Deprecated class `Mautic\MessengerBundle\MessageHandler\TestHandler` removed with no replacement.
- Deprecated class `Mautic\CoreBundle\Factory\MauticFactory` removed. Use dependency injection instead.
- Deprecated class `Mautic\CampaignBundle\Service\Campaign` removed with no replacement.
- Deprecated class `Mautic\CampaignBundle\Form\Type\CampaignEventLeadChangeType` removed with no replacement.
- Deprecated class `Mautic\CoreBundle\Event\CustomFormEvent` removed with no replacement.
- Deprecated class `Mautic\CoreBundle\Helper\UTF8Helper` removed with no replacement.
- Deprecated class `Mautic\CoreBundle\Test\MauticSqliteTestCase` removed with no replacement.
- Deprecated class `Mautic\CoreBundle\Twig\Extension\EmojiExtension` removed with no replacement.
- Deprecated class `Mautic\EmailBundle\Form\Type\AbTestPropertiesType` removed with no replacement.
- Deprecated class `Mautic\EmailBundle\Helper\RequestStorageHelper` removed with no replacement.
- Deprecated class `Mautic\FormBundle\Tests\FormTestAbstract` removed with no replacement.
- Deprecated class `Mautic\LeadBundle\Helper\PointEventHelper` removed with no replacement.
- Deprecated class `Mautic\MarketplaceBundle\Exception\InstallException` removed with no replacement.
- Deprecated class `Mautic\NotificationBundle\Event\NotificationClickEvent` removed with no replacement.
- Deprecated class `Mautic\NotificationBundle\Event\SendingNotificationEvent` removed with no replacement.
- Deprecated class `Mautic\NotificationBundle\Form\Type\ConfigType` removed with no replacement.
- Deprecated class `Mautic\SmsBundle\Api\AbstractSmsApi` removed with no replacement.
- Deprecated class `Mautic\SmsBundle\Api\TwilioApi` removed with no replacement.
- Deprecated interface `Mautic\IntegrationsBundle\Auth\Provider\Oauth2ThreeLegged\AuthorizatorInterface` removed. Use `Mautic\IntegrationsBundle\Integration\Interfaces\AuthenticationInterface` instead.
- Deprecated interface `Mautic\IntegrationsBundle\Auth\Provider\Oauth2ThreeLegged\CredentialsInterface` removed. Use `Mautic\IntegrationsBundle\Auth\Provider\AuthCredentialsInterface` instead.
- Deprecated class `Mautic\IntegrationsBundle\Auth\Provider\Oauth2ThreeLegged\AbstractClientFactory` removed with no replacement.
- Deprecated trait `Mautic\IntegrationsBundle\Integration\BC\BcIntegrationSettingsTrait` removed with no replacement.
- Deprecated exception classes `Mautic\CampaignBundle\Executioner\Scheduler\Exception\ExecutionProhibitedException` and `NotTimeYetException` removed with no replacement.
- Deprecated form data transformers removed:
  - `Mautic\CoreBundle\Form\DataTransformer\DatetimeToStringTransformer`
  - `Mautic\CoreBundle\Form\DataTransformer\EmojiToHtmlTransformer`  
  - `Mautic\CoreBundle\Form\DataTransformer\NullToEmptyTransformer`
- Deprecated plugin classes removed:
  - `MauticFullContactBundle\Services\FullContact_API`
  - `MauticSocialBundle\Form\Type\TwitterCustomType`
- File `app/AppCache.php` removed as it was no longer used.

## Removed Composer dependencies
- `symfony/yaml` see https://github.com/mautic/mautic/pull/14850
- `symfony/security-acl` see https://github.com/mautic/mautic/pull/14850
- `symfony/css-selector` see https://github.com/mautic/mautic/pull/14850
- `symfony/templating` see https://github.com/mautic/mautic/pull/14850
- `noxlogic/ratelimit-bundle` see https://github.com/mautic/mautic/pull/14876
- `symfony/amqp-messenger` see https://github.com/mautic/mautic/pull/14883
- `php-amqplib/rabbitmq-bundle` see https://github.com/mautic/mautic/pull/14883
- `bandwidth-throttle/token-bucket` see https://github.com/mautic/mautic/pull/15271

## BC breaks in the code

### PHP
- Removed `Mautic\DashboardBundle\Dashboard\Widget::FORMAT_MYSQL` constant. Use `DateTimeHelper::FORMAT_DB_DATE_ONLY` instead.
- Removed `Mautic\ApiBundle\Security\OAuth2\Firewall::OAuthListener` class as it was empty. Use `FOS\OAuthServerBundle\Security\Firewall\OAuthListener` instead.
- Removed `Mautic\LeadBundle\Segment\Query\Filter\SegmentReferenceFilterQueryBuilder` as unused.

### Translations
- Translation key `mautic.campaign.error.export.file_not_found` in the `flashes` domain is deprecated and will be removed in Mautic 8.0. Use `mautic.campaign.error.export.file_not_created` instead. The new message has no `%path%` placeholder, because the details are only logged.

### Javascript
- Removed `Mautic.insertTextInEditor` function. Use `Mautic.insertHtmlInEditor` instead.
- `Mautic.updateLiveSearchButton()` is deprecated and will be removed in Mautic 8.0. It is a no-op because the search field's clear button now updates itself. Remove calls to it from custom JavaScript.
- `#btn-filter` is deprecated and will be removed in Mautic 8.0. The button is hidden in list search toolbars, but clicking it still runs the search. Search by typing in the search field instead.

## Deprecated search help event

- `Mautic\CoreBundle\Event\SearchHelpEvent` is deprecated and will be removed in Mautic 8.0. List toolbars no longer display search help or dispatch this event, so plugin listeners are no longer called. Plugins can supply legacy quick-filter arrays or grouped filters through the `quickFilters` toolbar option instead.

# Notes

- Mautic 7.3.1 updates Predis from 3.6.0 to 3.9.0. Predis now decodes the user name and the password in a `redis://` or `rediss://` address, for example in the `dsn` of `cache_adapter_redis`. If one of them holds a `%` followed by two hex digits, Redis rejects the login of the cache after the update. When you update, percent-encode it in the address. For example, change `redis://:a%2Fb@localhost` to `redis://:a%252Fb@localhost`. Commands with `--lock_mode=redis` already needed this form.
- Since Mautic 7.3.1, the Redis cache reads `cache_adapter_redis` and `cache_prefix` like every other setting again. In `config/local.php`, `%%` stands for one `%`. Write every `%` of a Redis address twice if it has more than one. For example, the address for the password `a/b/c` is `redis://:a%%2Fb%%2Fc@localhost`.
- Migration file `app/migrations/Version20230522141144.php` has been removed. If you do not use the Mautic Citrix plugin or a fork of it, you can manually drop the `plugin_citrix_events` table from the database, as it is no longer used.