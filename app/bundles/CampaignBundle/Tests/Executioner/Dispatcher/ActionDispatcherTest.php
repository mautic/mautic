<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Executioner\Dispatcher;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\ExecutedBatchEvent;
use Mautic\CampaignBundle\Event\ExecutedEvent;
use Mautic\CampaignBundle\Event\FailedEvent;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\ActionAccessor;
use Mautic\CampaignBundle\Executioner\Dispatcher\ActionDispatcher;
use Mautic\CampaignBundle\Executioner\Dispatcher\Exception\LogNotProcessedException;
use Mautic\CampaignBundle\Executioner\Scheduler\EventScheduler;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[AllowMockObjectsWithoutExpectations]
final class ActionDispatcherTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Symfony\Component\EventDispatcher\EventDispatcherInterface
     */
    private MockObject $dispatcher;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CampaignBundle\Executioner\Scheduler\EventScheduler
     */
    private MockObject $scheduler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->scheduler  = $this->createMock(EventScheduler::class);
    }

    public function testActionBatchEventIsDispatchedWithSuccessAndFailedLogs(): void
    {
        $event = new Event();
        $event->setCampaign(new Campaign());

        $lead1 = new Lead();
        $lead1->setId(1);

        $lead2 = new Lead();
        $lead2->setId(2);

        $log1 = new LeadEventLog();
        $log1->setLead($lead1);
        $log1->setEvent($event);

        $log2 = new LeadEventLog();
        $log2->setLead($lead2);
        $log2->setEvent($event);

        /** @var ArrayCollection<int, LeadEventLog> $logs */
        $logs = new ArrayCollection(
            [
                1 => $log1,
                2 => $log2,
            ]
        );

        $config = $this->createMock(ActionAccessor::class);
        $config->expects($this->once())
            ->method('getBatchEventName')
            ->willReturn('something');

        $dispatcCounter = 0;
        $matcher        = $this->exactly(4);
        $this->dispatcher->expects($matcher)
            ->method('dispatch')
            ->willReturnCallback(
                function (\Symfony\Contracts\EventDispatcher\Event $event) use ($logs, &$dispatcCounter, $matcher): \Symfony\Contracts\EventDispatcher\Event {
                    if (1 === $matcher->numberOfInvocations()) {
                    }
                    if (2 === $matcher->numberOfInvocations()) {
                        $this->assertInstanceOf(ExecutedEvent::class, $event);
                    }
                    if (3 === $matcher->numberOfInvocations()) {
                        $this->assertInstanceOf(ExecutedBatchEvent::class, $event);
                    }
                    if (4 === $matcher->numberOfInvocations()) {
                        $this->assertInstanceOf(FailedEvent::class, $event);
                    }
                    ++$dispatcCounter;
                    if (1 === $dispatcCounter) {
                        $this->assertInstanceOf(PendingEvent::class, $event);
                        $event->pass($logs->get(1));
                        $event->fail($logs->get(2), 'just because');
                    } elseif (2 === $dispatcCounter) {
                        $this->assertInstanceOf(ExecutedEvent::class, $event);
                    } elseif (3 === $dispatcCounter) {
                        $this->assertInstanceOf(ExecutedBatchEvent::class, $event);
                    } elseif (4 === $dispatcCounter) {
                        $this->assertInstanceOf(FailedEvent::class, $event);
                    } else {
                        self::fail('Unknown event called.');
                    }

                    return $event;
                }
            );

        $this->scheduler->expects($this->once())
            ->method('rescheduleFailures')
            ->willReturnCallback(
                function (ArrayCollection $logs) use ($log2): void {
                    if ($logs->count() > 1) {
                        $this->fail('Only one log was supposed to fail');
                    }

                    $this->assertEquals($log2, $logs->first());
                }
            );

        $this->getEventDispatcher()->dispatchEvent($config, $event, $logs);
    }

    public function testActionLogNotProcessedExceptionIsThrownIfLogNotProcessedWithSuccess(): void
    {
        $this->expectException(LogNotProcessedException::class);

        $event = new Event();
        $event->setCampaign(new Campaign());

        $lead1 = new Lead();
        $lead1->setId(1);

        $lead2 = new Lead();
        $lead2->setId(2);

        $log1 = new LeadEventLog();
        $log1->setLead($lead1);
        $log1->setEvent($event);

        $log2 = new LeadEventLog();
        $log2->setLead($lead2);
        $log2->setEvent($event);

        /** @var ArrayCollection<int, LeadEventLog> $logs */
        $logs = new ArrayCollection(
            [
                1 => $log1,
                2 => $log2,
            ]
        );

        $config = $this->createMock(ActionAccessor::class);

        $config->expects($this->once())
            ->method('getBatchEventName')
            ->willReturn('something');

        $this->dispatcher->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(
                function (PendingEvent $pendingEvent, string $eventName) use ($logs): PendingEvent {
                    $pendingEvent->pass($logs->get(1));

                    return $pendingEvent;
                    // One log is not processed so the exception should be thrown
                }
            );

        $this->getEventDispatcher()->dispatchEvent($config, $event, $logs);
    }

    public function testActionLogNotProcessedExceptionIsThrownIfLogNotProcessedWithFailed(): void
    {
        $this->expectException(LogNotProcessedException::class);

        $event = new Event();
        $event->setCampaign(new Campaign());

        $lead1 = new Lead();
        $lead1->setId(1);

        $lead2 = new Lead();
        $lead2->setId(2);

        $log1 = new LeadEventLog();
        $log1->setLead($lead1);
        $log1->setEvent($event);

        $log2 = new LeadEventLog();
        $log2->setLead($lead2);
        $log2->setEvent($event);

        /** @var ArrayCollection<int, LeadEventLog> $logs */
        $logs = new ArrayCollection(
            [
                1 => $log1,
                2 => $log2,
            ]
        );

        $config = $this->createMock(ActionAccessor::class);

        $config->expects($this->once())
            ->method('getBatchEventName')
            ->willReturn('something');

        $this->dispatcher->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(
                function (PendingEvent $pendingEvent, string $eventName) use ($logs): PendingEvent {
                    $pendingEvent->fail($logs->get(2), 'something');

                    return $pendingEvent;
                    // One log is not processed so the exception should be thrown
                }
            );

        $this->getEventDispatcher()->dispatchEvent($config, $event, $logs);
    }

    public function testActionWithoutBatchEventNameDispatchesNothing(): void
    {
        $event  = new Event();
        $config = $this->createMock(ActionAccessor::class);

        $config->expects($this->once())
            ->method('getBatchEventName')
            ->willReturn(null);

        $this->dispatcher->expects($this->never())
            ->method('dispatch');

        $this->getEventDispatcher()->dispatchEvent($config, $event, new ArrayCollection());
    }

    private function getEventDispatcher(): ActionDispatcher
    {
        return new ActionDispatcher(
            $this->dispatcher,
            new NullLogger(),
            $this->scheduler
        );
    }
}
