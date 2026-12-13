<?php

declare(strict_types=1);

namespace Mautic\SmsBundle\Tests\EventListener;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\ActionAccessor;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\SmsBundle\Entity\Sms;
use Mautic\SmsBundle\EventListener\CampaignSendSubscriber;
use Mautic\SmsBundle\Model\SmsModel;
use Mautic\SmsBundle\Sms\TransportChain;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AllowMockObjectsWithoutExpectations]
final class CampaignSendSubscriberTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\SmsBundle\Model\SmsModel
     */
    private MockObject $smsModel;

    private Stub&TransportChain $transportChain;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Symfony\Contracts\Translation\TranslatorInterface
     */
    private MockObject $translator;

    private CampaignSendSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->smsModel       = $this->createMock(SmsModel::class);
        $this->transportChain = $this->createStub(TransportChain::class);
        $this->translator     = $this->createMock(TranslatorInterface::class);
        $this->subscriber     = new CampaignSendSubscriber($this->smsModel, $this->transportChain, $this->translator);
    }

    public function testSendDeletedSms(): void
    {
        $this->smsModel->expects($this->once())->method('getEntity')->willReturn(null);
        $this->translator->method('trans')->willReturn('mautic.sms.campaign.failed.missing_entity');

        $event    = new Event();
        $campaign = new class() extends Campaign {
            public function getId(): int
            {
                return 111;
            }
        };
        $contact = new Lead();
        $leadLog = new class() extends LeadEventLog {
            public function getId(): int
            {
                return 456;
            }
        };

        $contact->setId(1);
        $leadLog->setLead($contact);
        $event->setProperties(['sms' => 1]);
        $event->setCampaign($campaign);
        $event->setType('sms.send_text_sms');

        /** @var ArrayCollection<int, LeadEventLog> $logs */
        $logs = new ArrayCollection([$leadLog->getId() => $leadLog]);

        $pendingEvent = new PendingEvent(new ActionAccessor([]), $event, $logs);

        $this->subscriber->onCampaignTriggerBatchAction($pendingEvent);
        $this->assertCount(0, $pendingEvent->getFailures());
        $this->assertCount(1, $pendingEvent->getSuccessful());
        $this->assertSame(1, $leadLog->getMetadata()['failed']);
        $this->assertSame('mautic.sms.campaign.failed.missing_entity', $leadLog->getMetadata()['reason']);
    }

    public function testSendUnpublishedSms(): void
    {
        $sms      = new Sms();
        $event    = new Event();
        $contact  = new Lead();
        $leadLog  = new class() extends LeadEventLog {
            public function getId(): int
            {
                return 456;
            }
        };

        $campaign  = new class() extends Campaign {
            public function getId(): int
            {
                return 111;
            }
        };
        $contact->setId(1);
        $leadLog->setLead($contact);
        $sms->setIsPublished(false);
        $event->setProperties(['sms' => 1]);
        $event->setCampaign($campaign);
        $event->setType('sms.send_text_sms');

        $this->smsModel->expects($this->once())->method('getEntity')->willReturn($sms);
        $this->translator->method('trans')->willReturn('mautic.sms.campaign.failed.unpublished');

        /** @var ArrayCollection<int, LeadEventLog> $logs */
        $logs = new ArrayCollection([$leadLog->getId() => $leadLog]);

        $pendingEvent = new PendingEvent(new ActionAccessor([]), $event, $logs);

        $this->subscriber->onCampaignTriggerBatchAction($pendingEvent);

        $this->assertCount(0, $pendingEvent->getFailures());
        $this->assertCount(1, $pendingEvent->getSuccessful());
        $this->assertSame(1, $leadLog->getMetadata()['failed']);
        $this->assertSame('mautic.sms.campaign.failed.unpublished', $leadLog->getMetadata()['reason']);
    }

    public function testOnCampaignTriggerBatchAction(): void
    {
        $sms = new Sms();
        ReflectionHelper::setEntityId($sms, 1);
        $sms->setIsPublished(true);

        // Partial mock, mocks just getRepository
        $smsModel = $this->getMockBuilder(SmsModel::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['sendSms', 'getEntity'])
            ->getMock();

        $smsModel->method('sendSms')->willReturn([456 => ['status' => true]]);
        $smsModel->method('getEntity')->willReturn($sms);

        $event     = new Event();
        $campaign  = new class() extends Campaign {
            public function getId(): int
            {
                return 111;
            }
        };
        $contact  = new Lead();
        $leadLog  = new class() extends LeadEventLog {
            public function getId(): int
            {
                return 456;
            }
        };

        $leadLog->setLead($contact);
        $contact->setId(789);

        $this->translator->method('trans')
            ->willReturn('random string');

        $subscriber = new CampaignSendSubscriber(
            $smsModel,
            $this->transportChain,
            $this->translator
        );

        $event->setProperties(['sms' => 1]);
        $event->setCampaign($campaign);

        /** @var ArrayCollection<int, LeadEventLog> $logs */
        $logs = new ArrayCollection([$leadLog->getId() => $leadLog]);

        $pendingEvent = new PendingEvent(new ActionAccessor([]), $event, $logs);

        $this->assertCount(1, $pendingEvent->getContacts());
        $subscriber->onCampaignTriggerBatchAction($pendingEvent);
    }
}
