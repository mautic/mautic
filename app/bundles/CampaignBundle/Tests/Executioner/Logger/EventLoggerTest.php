<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Executioner\Logger;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Entity\LeadEventLogRepository;
use Mautic\CampaignBundle\Entity\LeadRepository;
use Mautic\CampaignBundle\Executioner\Logger\EventLogger;
use Mautic\CampaignBundle\Model\SummaryModel;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository as ContactRepository;
use Mautic\LeadBundle\Tracker\ContactTracker;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class EventLoggerTest extends TestCase
{
    /**
     * @var MockObject&IpLookupHelper
     */
    private MockObject $ipLookupHelper;

    /**
     * @var MockObject&LeadEventLogRepository
     */
    private MockObject $leadEventLogRepository;

    /**
     * @var MockObject&LeadRepository
     */
    private MockObject $leadRepository;

    protected function setUp(): void
    {
        $this->ipLookupHelper         = $this->createMock(IpLookupHelper::class);
        $this->leadEventLogRepository = $this->createMock(LeadEventLogRepository::class);
        $this->leadRepository         = $this->createMock(LeadRepository::class);
    }

    public function testAllLogsAreReturnedWithFinalPersist(): void
    {
        $logCollection = new ArrayCollection();
        while ($logCollection->count() < 60) {
            $log = $this->createMock(LeadEventLog::class);
            $log->method('getId')
                ->willReturn($logCollection->count() + 1);

            $logCollection->add($log);
        }

        // upsert is called once per log (60 times total)
        $this->leadEventLogRepository->expects($this->exactly(60))
            ->method('upsert');

        $logger = $this->getLogger();
        foreach ($logCollection as $log) {
            $logger->queueToPersist($log);
        }

        $persistedLogs = $logger->persistQueuedLogs();

        $this->assertCount($persistedLogs->count(), $logCollection);
        $this->assertEquals($logCollection->getValues(), $persistedLogs->getValues());
    }

    public function testBuildLogEntry(): void
    {
        $this->ipLookupHelper->method('getIpAddress')->willReturn(new IpAddress());

        $this->leadRepository->expects($this->exactly(3))
            ->method('getContactRotations')
            ->willReturnOnConsecutiveCalls(
                [1 => ['rotation' => 1, 'manually_removed' => 0]],
                [1 => ['rotation' => 2, 'manually_removed' => 0]],
                [1 => ['rotation' => 1, 'manually_removed' => 0]],
            );

        /** @var MockObject&Campaign $campaign */
        $campaign = $this->createMock(Campaign::class);
        $campaign->method('getId')->willReturnOnConsecutiveCalls(1, 1, 1, 1, 2, 2);

        $event = new Event();
        $event->setCampaign($campaign);

        /** @var MockObject&Lead $contact */
        $contact = $this->createMock(Lead::class);
        $contact->method('getId')->willReturn(1);

        // rotation for campaign 1 and contact 1
        $log = $this->getLogger()->buildLogEntry($event, $contact, false);
        $this->assertEquals(1, $log->getRotation());

        // rotation for campaign 1 and contact 1
        $log = $this->getLogger()->buildLogEntry($event, $contact, false);
        $this->assertEquals(2, $log->getRotation());

        // rotation for campaign 2 and contact 1
        $log = $this->getLogger()->buildLogEntry($event, $contact, false);
        $this->assertEquals(1, $log->getRotation());
    }

    public function testBuildLogEntryLeavesInactiveConditionPathUnset(): void
    {
        $this->ipLookupHelper->method('getIpAddress')->willReturn(new IpAddress());
        $this->leadRepository->method('getContactRotations')->willReturn([]);

        /** @var MockObject&Campaign $campaign */
        $campaign = $this->createMock(Campaign::class);
        $campaign->method('getId')->willReturn(1);

        $condition = new Event();
        $condition->setCampaign($campaign);
        $condition->setEventType(Event::TYPE_CONDITION);

        $action = new Event();
        $action->setCampaign($campaign);
        $action->setEventType(Event::TYPE_ACTION);

        /** @var MockObject&Lead $contact */
        $contact = $this->createMock(Lead::class);
        $contact->method('getId')->willReturn(1);

        $this->assertNull($this->getLogger()->buildLogEntry($condition, $contact, true)->getNonActionPathTaken());
        $this->assertTrue($this->getLogger()->buildLogEntry($action, $contact, true)->getNonActionPathTaken());
    }

    public function testBuildLogEntryHasNoIpAddressForAnUntrackedVisitor(): void
    {
        $this->ipLookupHelper->method('isVisitorUntracked')->willReturn(true);
        $this->ipLookupHelper->expects($this->never())->method('getIpAddress');
        $this->leadRepository->method('getContactRotations')->willReturn([1 => ['rotation' => 1, 'manually_removed' => 0]]);

        /** @var MockObject&Campaign $campaign */
        $campaign = $this->createMock(Campaign::class);
        $campaign->method('getId')->willReturn(1);

        $event = new Event();
        $event->setCampaign($campaign);

        /** @var MockObject&Lead $contact */
        $contact = $this->createMock(Lead::class);
        $contact->method('getId')->willReturn(1);

        $log = $this->getLogger()->buildLogEntry($event, $contact, false);

        $this->assertNotInstanceOf(IpAddress::class, $log->getIpAddress());
    }

    private function getLogger(): EventLogger
    {
        return new EventLogger(
            $this->ipLookupHelper,
            $this->createStub(ContactTracker::class),
            $this->leadEventLogRepository,
            $this->leadRepository,
            $this->createStub(SummaryModel::class),
            $this->createStub(CoreParametersHelper::class),
            $this->createStub(ContactRepository::class),
            new NullLogger(),
        );
    }
}
