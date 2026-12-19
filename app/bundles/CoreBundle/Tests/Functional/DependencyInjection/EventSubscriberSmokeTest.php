<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Functional\DependencyInjection;

use FOS\OAuthServerBundle\Event\OAuthEvent;
use Mautic\ApiBundle\EventListener\ApiSubscriber;
use Mautic\ApiBundle\EventListener\PreAuthorizationEventListener;
use Mautic\AssetBundle\EventListener\BuilderSubscriber;
use Mautic\CampaignBundle\Event\CampaignBuilderEvent;
use Mautic\CampaignBundle\EventListener\CampaignActionChangeMembershipSubscriber;
use Mautic\CampaignBundle\EventListener\CampaignActionJumpToEventSubscriber;
use Mautic\ConfigBundle\Event\ConfigBuilderEvent;
use Mautic\ConfigBundle\Event\ConfigPreSaveEvent;
use Mautic\CoreBundle\Event\EntityPostDelete;
use Mautic\CoreBundle\Event\EntityPostSave;
use Mautic\CoreBundle\Event\EntityPreDelete;
use Mautic\CoreBundle\Event\EntityPreSave;
use Mautic\CoreBundle\EventListener\AssetsSubscriber;
use Mautic\CoreBundle\EventListener\ConfigPrivacySubscriber;
use Mautic\CoreBundle\EventListener\ConfigThemeSubscriber;
use Mautic\CoreBundle\EventListener\CoreSubscriber;
use Mautic\CoreBundle\EventListener\ElFinderSubscriber;
use Mautic\CoreBundle\EventListener\EnvironmentSubscriber;
use Mautic\CoreBundle\EventListener\ErrorHandlingListener;
use Mautic\CoreBundle\EventListener\ExceptionListener;
use Mautic\CoreBundle\EventListener\RequestSubscriber;
use Mautic\CoreBundle\EventListener\RouterSubscriber;
use Mautic\CoreBundle\Helper\CookieHelper;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\EmailBundle\EventListener\CampaignConditionSubscriber;
use Mautic\EmailBundle\EventListener\DateTimeTokenSubscriber;
use Mautic\EmailBundle\EventListener\EmailSubscriber;
use Mautic\EmailBundle\EventListener\PointSubscriber;
use Mautic\EmailBundle\EventListener\ProcessUnsubscribeSubscriber;
use Mautic\EmailBundle\EventListener\TokenSubscriber;
use Mautic\EmailBundle\EventListener\WebhookSubscriber;
use Mautic\FormBundle\Event\FormBuilderEvent;
use Mautic\FormBundle\EventListener\FormValidationSubscriber;
use Mautic\IntegrationsBundle\EventListener\ControllerSubscriber;
use Mautic\LeadBundle\EventListener\CampaignActionDeleteContactSubscriber;
use Mautic\LeadBundle\EventListener\CampaignActionDNCSubscriber;
use Mautic\LeadBundle\EventListener\OwnerSubscriber;
use Mautic\LeadBundle\EventListener\ReportDevicesSubscriber;
use Mautic\LeadBundle\EventListener\ReportDNCSubscriber;
use Mautic\LeadBundle\EventListener\ReportUtmTagSubscriber;
use Mautic\LeadBundle\EventListener\SegmentLogReportSubscriber;
use Mautic\LeadBundle\EventListener\SegmentReportSubscriber;
use Mautic\ReportBundle\Event\ReportBuilderEvent;
use Mautic\SmsBundle\EventListener\CampaignReplySubscriber;
use Mautic\SmsBundle\EventListener\CampaignSendSubscriber;
use Mautic\UserBundle\EventListener\ApiUserSubscriber;
use Mautic\UserBundle\EventListener\LogoutListener;
use Mautic\UserBundle\EventListener\OidcRequestSubscriber;
use Mautic\UserBundle\EventListener\PasswordStrengthSubscriber;
use Mautic\UserBundle\EventListener\PasswordSubscriber;
use Mautic\UserBundle\EventListener\RedirectAuthenticatedUserSubscriber;
use MauticPlugin\MauticFocusBundle\EventListener\CampaignSubscriber;
use MauticPlugin\MauticFocusBundle\EventListener\FocusSubscriber;
use MauticPlugin\MauticFocusBundle\EventListener\ReportSubscriber;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\AuthenticationTokenCreatedEvent;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

final class EventSubscriberSmokeTest extends AbstractContainerSmokeTestCase
{
    /**
     * There are 300 local event subscribers in the container, keep a small reserve for removed ones.
     */
    private const int MINIMAL_EVENT_SUBSCRIBER_COUNT = 297;

    /**
     * Local event subscribers per hand-picked event, to catch a subscriber that silently stops listening.
     *
     * @var array<string, string[]>
     */
    private const array EXPECTED_EVENT_SUBSCRIBER_CLASSES = [
        LogoutEvent::class => [
            LogoutListener::class,
        ],
        CheckPassportEvent::class => [
            ApiUserSubscriber::class,
            PasswordStrengthSubscriber::class,
            PasswordSubscriber::class,
        ],
        AuthenticationTokenCreatedEvent::class => [
            ApiUserSubscriber::class,
        ],
        'kernel.request' => [
            FocusSubscriber::class,
            ApiSubscriber::class,
            AssetsSubscriber::class,
            EnvironmentSubscriber::class,
            ErrorHandlingListener::class,
            RequestSubscriber::class,
            RouterSubscriber::class,
            OidcRequestSubscriber::class,
            RedirectAuthenticatedUserSubscriber::class,
        ],
        'kernel.response' => [
            ApiSubscriber::class,
            ExceptionListener::class,
            CookieHelper::class,
        ],
        'kernel.exception' => [
            ExceptionListener::class,
        ],
        'kernel.controller' => [
            ElFinderSubscriber::class,
            ControllerSubscriber::class,
        ],
        OAuthEvent::PRE_AUTHORIZATION_PROCESS => [
            PreAuthorizationEventListener::class,
        ],
        OAuthEvent::POST_AUTHORIZATION_PROCESS => [
            PreAuthorizationEventListener::class,
        ],
        'security.interactive_login' => [
            CoreSubscriber::class,
        ],
        CampaignBuilderEvent::class => [
            CampaignSubscriber::class,
            \Mautic\AssetBundle\EventListener\CampaignSubscriber::class,
            CampaignActionChangeMembershipSubscriber::class,
            CampaignActionJumpToEventSubscriber::class,
            \Mautic\ChannelBundle\EventListener\CampaignSubscriber::class,
            \Mautic\DynamicContentBundle\EventListener\CampaignSubscriber::class,
            CampaignConditionSubscriber::class,
            \Mautic\EmailBundle\EventListener\CampaignSubscriber::class,
            \Mautic\FormBundle\EventListener\CampaignSubscriber::class,
            CampaignActionDNCSubscriber::class,
            CampaignActionDeleteContactSubscriber::class,
            \Mautic\LeadBundle\EventListener\CampaignSubscriber::class,
            \Mautic\NotificationBundle\EventListener\CampaignConditionSubscriber::class,
            \Mautic\NotificationBundle\EventListener\CampaignSubscriber::class,
            \Mautic\PageBundle\EventListener\CampaignSubscriber::class,
            \Mautic\PluginBundle\EventListener\CampaignSubscriber::class,
            CampaignReplySubscriber::class,
            CampaignSendSubscriber::class,
            \Mautic\StageBundle\EventListener\CampaignSubscriber::class,
            \Mautic\WebhookBundle\EventListener\CampaignSubscriber::class,
        ],
        ReportBuilderEvent::class => [
            FocusSubscriber::class,
            ReportSubscriber::class,
            \Mautic\AssetBundle\EventListener\ReportSubscriber::class,
            \Mautic\CampaignBundle\EventListener\ReportSubscriber::class,
            \Mautic\ChannelBundle\EventListener\ReportSubscriber::class,
            \Mautic\CoreBundle\EventListener\ReportSubscriber::class,
            \Mautic\EmailBundle\EventListener\ReportSubscriber::class,
            \Mautic\FormBundle\EventListener\ReportSubscriber::class,
            ReportDNCSubscriber::class,
            ReportDevicesSubscriber::class,
            \Mautic\LeadBundle\EventListener\ReportSubscriber::class,
            ReportUtmTagSubscriber::class,
            SegmentLogReportSubscriber::class,
            SegmentReportSubscriber::class,
            \Mautic\NotificationBundle\EventListener\ReportSubscriber::class,
            \Mautic\PageBundle\EventListener\ReportSubscriber::class,
            \Mautic\PointBundle\EventListener\ReportSubscriber::class,
        ],
        ConfigBuilderEvent::class => [
            \Mautic\ApiBundle\EventListener\ConfigSubscriber::class,
            \Mautic\AssetBundle\EventListener\ConfigSubscriber::class,
            \Mautic\CampaignBundle\EventListener\ConfigSubscriber::class,
            ConfigPrivacySubscriber::class,
            \Mautic\CoreBundle\EventListener\ConfigSubscriber::class,
            ConfigThemeSubscriber::class,
            \Mautic\EmailBundle\EventListener\ConfigSubscriber::class,
            \Mautic\FormBundle\EventListener\ConfigSubscriber::class,
            \Mautic\LeadBundle\EventListener\ConfigSubscriber::class,
            \Mautic\MessengerBundle\EventListener\ConfigSubscriber::class,
            \Mautic\NotificationBundle\EventListener\ConfigSubscriber::class,
            \Mautic\PageBundle\EventListener\ConfigSubscriber::class,
            \Mautic\ReportBundle\EventListener\ConfigSubscriber::class,
            \Mautic\SmsBundle\EventListener\ConfigSubscriber::class,
            \Mautic\UserBundle\EventListener\ConfigSubscriber::class,
            \Mautic\WebhookBundle\EventListener\ConfigSubscriber::class,
        ],
        ConfigPreSaveEvent::class => [
            \Mautic\ApiBundle\EventListener\ConfigSubscriber::class,
            \Mautic\CampaignBundle\EventListener\ConfigSubscriber::class,
            \Mautic\CoreBundle\EventListener\ConfigSubscriber::class,
            \Mautic\EmailBundle\EventListener\ConfigSubscriber::class,
            \Mautic\PageBundle\EventListener\ConfigSubscriber::class,
            \Mautic\UserBundle\EventListener\ConfigSubscriber::class,
        ],
        EmailSendEvent::class => [
            BuilderSubscriber::class,
            \Mautic\EmailBundle\EventListener\BuilderSubscriber::class,
            DateTimeTokenSubscriber::class,
            EmailSubscriber::class,
            PointSubscriber::class,
            ProcessUnsubscribeSubscriber::class,
            TokenSubscriber::class,
            WebhookSubscriber::class,
            \Mautic\IntegrationsBundle\EventListener\EmailSubscriber::class,
            \Mautic\LeadBundle\EventListener\EmailSubscriber::class,
            OwnerSubscriber::class,
            \Mautic\PageBundle\EventListener\BuilderSubscriber::class,
        ],
        FormBuilderEvent::class => [
            \Mautic\AssetBundle\EventListener\FormSubscriber::class,
            \Mautic\EmailBundle\EventListener\FormSubscriber::class,
            \Mautic\FormBundle\EventListener\FormSubscriber::class,
            FormValidationSubscriber::class,
            \Mautic\LeadBundle\EventListener\FormSubscriber::class,
            \Mautic\PluginBundle\EventListener\FormSubscriber::class,
        ],
        EntityPostSave::class => [
            \MauticPlugin\GrapesJsBuilderBundle\EventSubscriber\EmailSubscriber::class,
            \MauticPlugin\GrapesJsBuilderBundle\EventSubscriber\PageSubscriber::class,
            \MauticPlugin\MauticFocusBundle\EventListener\FocusSubscriber::class,
            \Mautic\ApiBundle\EventListener\ClientSubscriber::class,
            \Mautic\AssetBundle\EventListener\AssetSubscriber::class,
            \Mautic\CampaignBundle\EventListener\CampaignActionJumpToEventSubscriber::class,
            \Mautic\CampaignBundle\EventListener\CampaignSubscriber::class,
            \Mautic\CategoryBundle\EventListener\CategorySubscriber::class,
            \Mautic\ChannelBundle\EventListener\MessageSubscriber::class,
            \Mautic\DynamicContentBundle\EventListener\DynamicContentSubscriber::class,
            \Mautic\EmailBundle\EventListener\EmailSubscriber::class,
            \Mautic\FormBundle\EventListener\CustomFieldSubscriber::class,
            \Mautic\FormBundle\EventListener\FormConditionalSubscriber::class,
            \Mautic\FormBundle\EventListener\FormSubscriber::class,
            \Mautic\IntegrationsBundle\EventListener\LeadSubscriber::class,
            \Mautic\LeadBundle\EventListener\CompanySubscriber::class,
            \Mautic\LeadBundle\EventListener\ImportSubscriber::class,
            \Mautic\LeadBundle\EventListener\LeadSubscriber::class,
            \Mautic\LeadBundle\EventListener\SegmentSubscriber::class,
            \Mautic\LeadBundle\EventListener\WebhookSubscriber::class,
            \Mautic\NotificationBundle\EventListener\NotificationSubscriber::class,
            \Mautic\PageBundle\EventListener\PageSubscriber::class,
            \Mautic\PluginBundle\EventListener\LeadSubscriber::class,
            \Mautic\PointBundle\EventListener\LeadSubscriber::class,
            \Mautic\PointBundle\EventListener\PointSubscriber::class,
            \Mautic\ReportBundle\EventListener\ReportSubscriber::class,
            \Mautic\ReportBundle\Scheduler\EventListener\ReportSchedulerSubscriber::class,
            \Mautic\SmsBundle\EventListener\SmsSubscriber::class,
            \Mautic\StageBundle\EventListener\StageSubscriber::class,
            \Mautic\UserBundle\EventListener\UserSubscriber::class,
            \Mautic\WebhookBundle\EventListener\WebhookSubscriber::class,
        ],
        EntityPreSave::class => [
            \MauticPlugin\GrapesJsBuilderBundle\EventSubscriber\EmailSubscriber::class,
            \Mautic\CampaignBundle\EventListener\CampaignEventSubscriber::class,
            \Mautic\EmailBundle\EventListener\EmailDefaultsSubscriber::class,
            \Mautic\EmailBundle\EventListener\EmailSubscriber::class,
            \Mautic\LeadBundle\EventListener\CompanySubscriber::class,
        ],
        EntityPreDelete::class => [
            \Mautic\CategoryBundle\EventListener\CategorySubscriber::class,
            \Mautic\EmailBundle\EventListener\EmailSubscriber::class,
            \Mautic\FormBundle\EventListener\LeadSubscriber::class,
            \Mautic\LeadBundle\EventListener\LeadSubscriber::class,
            \Mautic\LeadBundle\EventListener\SegmentSubscriber::class,
            \Mautic\LeadBundle\Field\EventListener\LeadFieldSubscriber::class,
            \Mautic\PluginBundle\EventListener\LeadSubscriber::class,
        ],
        EntityPostDelete::class => [
            \MauticPlugin\GrapesJsBuilderBundle\EventSubscriber\EmailSubscriber::class,
            \MauticPlugin\MauticFocusBundle\EventListener\FocusSubscriber::class,
            \MauticPlugin\MauticFocusBundle\EventListener\FormSubscriber::class,
            \Mautic\ApiBundle\EventListener\ClientSubscriber::class,
            \Mautic\AssetBundle\EventListener\AssetSubscriber::class,
            \Mautic\CampaignBundle\EventListener\CampaignSubscriber::class,
            \Mautic\CategoryBundle\EventListener\CategorySubscriber::class,
            \Mautic\ChannelBundle\EventListener\MessageSubscriber::class,
            \Mautic\DynamicContentBundle\EventListener\DynamicContentSubscriber::class,
            \Mautic\EmailBundle\EventListener\EmailSubscriber::class,
            \Mautic\FormBundle\EventListener\FormFieldSubscriber::class,
            \Mautic\FormBundle\EventListener\FormSubscriber::class,
            \Mautic\IntegrationsBundle\EventListener\LeadSubscriber::class,
            \Mautic\LeadBundle\EventListener\CompanySubscriber::class,
            \Mautic\LeadBundle\EventListener\ImportSubscriber::class,
            \Mautic\LeadBundle\EventListener\LeadSubscriber::class,
            \Mautic\LeadBundle\EventListener\SegmentSubscriber::class,
            \Mautic\LeadBundle\EventListener\WebhookSubscriber::class,
            \Mautic\NotificationBundle\EventListener\NotificationSubscriber::class,
            \Mautic\PageBundle\EventListener\PageSubscriber::class,
            \Mautic\PointBundle\EventListener\PointSubscriber::class,
            \Mautic\ReportBundle\EventListener\ReportSubscriber::class,
            \Mautic\SmsBundle\EventListener\SmsSubscriber::class,
            \Mautic\StageBundle\EventListener\StageSubscriber::class,
            \Mautic\UserBundle\EventListener\UserSubscriber::class,
            \Mautic\WebhookBundle\EventListener\WebhookSubscriber::class,
        ],
    ];

    public function testAllEventSubscribersCanBeCreated(): void
    {
        $this->assertGreaterThanOrEqual(self::MINIMAL_EVENT_SUBSCRIBER_COUNT, count($this->resolveEventSubscribers()));
    }

    public function testEventSubscriberClassesPerEvent(): void
    {
        $eventSubscriberClasses = [];

        foreach ($this->resolveEventSubscribers() as $eventSubscriber) {
            foreach ($this->resolveSubscribedEventNames($eventSubscriber) as $eventName) {
                $eventSubscriberClasses[$eventName][] = $eventSubscriber::class;
            }
        }

        foreach (self::EXPECTED_EVENT_SUBSCRIBER_CLASSES as $eventName => $expectedClasses) {
            $currentClasses = $eventSubscriberClasses[$eventName] ?? [];
            sort($currentClasses);

            $this->assertSame(
                $expectedClasses,
                $currentClasses,
                sprintf('Unexpected local event subscribers for the "%s" event', $eventName)
            );
        }
    }

    /**
     * @return array<int, object>
     */
    private function resolveEventSubscribers(): array
    {
        return array_filter(
            $this->createAllServices(),
            fn (object $service): bool => $this->isEventListener($service) && $this->isLocalService($service)
        );
    }

    private function isEventListener(object $service): bool
    {
        if ($service instanceof EventSubscriberInterface) {
            return true;
        }

        return $this->resolveAttributeEventNames($service) !== [];
    }

    /**
     * @return string[]
     */
    private function resolveSubscribedEventNames(object $service): array
    {
        if ($service instanceof EventSubscriberInterface) {
            return array_keys($service::getSubscribedEvents());
        }

        return $this->resolveAttributeEventNames($service);
    }

    /**
     * @return string[]
     */
    private function resolveAttributeEventNames(object $service): array
    {
        $eventNames = [];

        $reflectionClass = new \ReflectionClass($service);
        foreach ($reflectionClass->getMethods() as $reflectionMethod) {
            foreach ($reflectionMethod->getAttributes(AsEventListener::class) as $reflectionAttribute) {
                $eventNames[] = $reflectionAttribute->newInstance()->event ?? $this->resolveFirstParameterTypeName($reflectionMethod);
            }
        }

        return array_unique(array_filter($eventNames));
    }

    /**
     * Symfony resolves the event of a bare #[AsEventListener] from the first parameter type.
     */
    private function resolveFirstParameterTypeName(\ReflectionMethod $reflectionMethod): ?string
    {
        $reflectionType = ($reflectionMethod->getParameters()[0] ?? null)?->getType();

        return $reflectionType instanceof \ReflectionNamedType ? $reflectionType->getName() : null;
    }
}
