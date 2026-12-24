<?php

declare(strict_types=1);

namespace Mautic\PointBundle\Tests\Unit\Model;

use Doctrine\ORM\EntityManager;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Form\Type\EmailToUserType;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\PointBundle\Entity\TriggerEvent;
use Mautic\PointBundle\Entity\TriggerEventRepository;
use Mautic\PointBundle\Entity\TriggerRepository;
use Mautic\PointBundle\Event\TriggerBuilderEvent;
use Mautic\PointBundle\Model\TriggerEventModel;
use Mautic\PointBundle\Model\TriggerModel;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class TriggerModelTest extends TestCase
{
    /**
     * @var MockObject&EventDispatcherInterface
     */
    private MockObject $dispatcher;

    /**
     * @var MockObject&TriggerEventRepository
     */
    private MockObject $triggerEventRepository;

    private TriggerModel $triggerModel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dispatcher             = $this->createMock(EventDispatcherInterface::class);
        $this->triggerEventRepository = $this->createMock(TriggerEventRepository::class);
        $this->triggerModel           = new TriggerModel(
            $this->createStub(IpLookupHelper::class),
            $this->createStub(LeadModel::class),
            $this->createStub(TriggerEventModel::class),
            $this->createStub(ContactTracker::class),
            $this->createStub(EntityManager::class),
            $this->createStub(CorePermissions::class),
            $this->dispatcher,
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(Translator::class),
            $this->createStub(UserHelper::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(CoreParametersHelper::class),
            $this->createStub(TriggerRepository::class), // $triggerRepository
            $this->triggerEventRepository,
            $this->createStub(LeadRepository::class), // $leadRepository
        );

        // reset private property cachedEvents in TriggerModel instance
        $reflectionClass = new \ReflectionClass(TriggerModel::class);
        $property        = $reflectionClass->getProperty('cachedEvents');
        $property->setValue($this->triggerModel, []);
    }

    public function testTriggerEvent(): void
    {
        $triggerEvent  = new TriggerEvent();
        $contact       = new Lead();
        $dispatchCalls = new \ArrayObject();

        $triggerEvent->setType('email.send_to_user');

        $this->triggerEventRepository->expects($this->once())
            ->method('find')
            ->willReturn($triggerEvent);

        $this->dispatcher->expects($this->exactly(2))
            ->method('dispatch')
            ->willReturnCallback(function (object $event, ?string $eventName = null) use ($dispatchCalls, $contact, $triggerEvent): object {
                $dispatchCalls->append($eventName ?? $event::class);

                if ($event instanceof TriggerBuilderEvent) {
                    // Emulate a subscriber:
                    $event->addEvent(
                        'email.send_to_user',
                        [
                            'group'           => 'mautic.email.point.trigger',
                            'label'           => 'mautic.email.point.trigger.send_email_to_user',
                            'formType'        => EmailToUserType::class,
                            'formTypeOptions' => ['update_select' => 'pointtriggerevent_properties_useremail_email'],
                            'formTheme'       => 'MauticEmailBundle:FormTheme\EmailSendList',
                            'eventName'       => EmailEvents::ON_SENT_EMAIL_TO_USER,
                        ]
                    );

                    return $event;
                }
                if (EmailEvents::ON_SENT_EMAIL_TO_USER === $eventName) {
                    $this->assertSame($contact, $event->getLead());
                    $this->assertSame($triggerEvent, $event->getTriggerEvent());

                    return $event;
                }
                $this->fail("Unexpected event name: {$eventName}");
            });

        $this->triggerModel->triggerEvent($triggerEvent->convertToArray(), $contact, true);

        // Assert both expected events were dispatched
        $this->assertContains(TriggerBuilderEvent::class, $dispatchCalls);
        $this->assertContains(EmailEvents::ON_SENT_EMAIL_TO_USER, $dispatchCalls);
        $this->assertCount(2, $dispatchCalls);
    }

    public function testTriggerEventWithCallbackClosure(): void
    {
        $triggerEvent = new TriggerEvent();
        $triggerEvent->setType('custom.closure');
        $contact = new Lead();

        $callbackCalls = new \ArrayObject();
        $callback      = function (array $event, Lead $lead) use ($callbackCalls, $contact): bool {
            $this->assertSame('custom.closure', $event['type']);
            $this->assertSame($contact, $lead);
            $callbackCalls->append(true);

            return true;
        };

        $this->triggerEventRepository->expects($this->never())->method('find');

        $this->dispatcher->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(function (object $event) use ($callback): object {
                $this->assertInstanceOf(TriggerBuilderEvent::class, $event);
                $event->addEvent('custom.closure', ['callback' => $callback, 'group' => 'group', 'label' => 'label']);

                return $event;
            });

        $this->assertTrue($this->triggerModel->triggerEvent($triggerEvent->convertToArray(), $contact, true));
        $this->assertCount(1, $callbackCalls);
    }
}
