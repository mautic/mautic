<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Executioner\Logger;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Entity\LeadEventLogRepository;
use Mautic\CampaignBundle\Entity\LeadRepository;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\ActionAccessor;
use Mautic\CampaignBundle\Executioner\Logger\EventLogger;
use Mautic\CampaignBundle\Model\SummaryModel;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository as ContactRepository;
use Mautic\LeadBundle\Tracker\ContactTracker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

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

    private MockObject&LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->ipLookupHelper         = $this->createMock(IpLookupHelper::class);
        $this->leadEventLogRepository = $this->createMock(LeadEventLogRepository::class);
        $this->leadRepository         = $this->createMock(LeadRepository::class);
        $this->logger                 = $this->createMock(LoggerInterface::class);
    }

    public function testAllLogsAreReturnedWithFinalPersist(): void
    {
        $logCollection = new ArrayCollection();
        while ($logCollection->count() < 60) {
            $log = $this->createMock(LeadEventLog::class);
            $log->method('getId')
                ->willReturn($logCollection->count() + 1);
            $log->method('getLead')
                ->willReturn(new Lead());
            $log->method('getEvent')
                ->willReturn(new Event());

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

    public function testLockedLogIsSavedAfterTheOthers(): void
    {
        $savedContactIds = [];
        $isLocked        = true;
        $this->leadEventLogRepository->method('upsert')->willReturnCallback(function (LeadEventLog $log) use (&$savedContactIds, &$isLocked): void {
            if (2 === $log->getLead()->getId() && $isLocked) {
                $isLocked = false;

                throw $this->createStub(DeadlockException::class);
            }
            $savedContactIds[] = $log->getLead()->getId();
        });
        $this->logger->expects($this->never())->method('error');

        $this->assertSame([1, 3, 2], $this->getContactIdsOfPersistedLogs([1, 2, 3]));
        $this->assertSame([1, 3, 2], $savedContactIds);
    }

    public function testLogThatStaysLockedIsLeftOut(): void
    {
        $this->leadEventLogRepository->expects($this->exactly(4))->method('upsert')->willReturnCallback(function (LeadEventLog $log): void {
            if (2 === $log->getLead()->getId()) {
                throw $this->createStub(LockWaitTimeoutException::class);
            }
        });
        $this->logger->expects($this->once())
            ->method('error')
            ->with('CAMPAIGN: The log of contact ID# 2 for event ID# 7 is not saved, because another process keeps the row of the contact locked');

        $this->assertSame([1, 3], $this->getContactIdsOfPersistedLogs([1, 2, 3]));
    }

    public function testLogOfAContactDeletedDuringTheLockIsLeftOut(): void
    {
        $isLocked = true;
        $this->leadEventLogRepository->expects($this->exactly(4))->method('upsert')->willReturnCallback(function (LeadEventLog $log) use (&$isLocked): void {
            if (2 !== $log->getLead()->getId()) {
                return;
            }
            if ($isLocked) {
                $isLocked = false;

                throw $this->createStub(LockWaitTimeoutException::class);
            }

            throw $this->createStub(ForeignKeyConstraintViolationException::class);
        });
        $this->logger->expects($this->never())->method('error');
        $this->logger->expects($this->once())
            ->method('notice')
            ->with('CAMPAIGN: Contact ID# 2 was deleted, so its log for event ID# 7 is not saved');

        $this->assertSame([1, 3], $this->getContactIdsOfPersistedLogs([1, 2, 3]));
    }

    /**
     * @return iterable<string, array{class-string<\Throwable>, int}>
     */
    public static function provideErrorsOfAContact(): iterable
    {
        yield 'locked contact' => [LockWaitTimeoutException::class, 1];
        yield 'deleted contact' => [ForeignKeyConstraintViolationException::class, 0];
    }

    /**
     * @param class-string<\Throwable> $errorClass
     */
    #[DataProvider('provideErrorsOfAContact')]
    public function testContactWithoutLogIsTakenOutOfTheGroupOnce(string $errorClass, int $expectedLockedContactCount): void
    {
        $contacts        = $this->createContacts(3);
        $failingContacts = new ArrayCollection([$contacts[1]]);
        $this->leadEventLogRepository->method('upsert')->willReturnCallback(function (LeadEventLog $log) use ($failingContacts, $errorClass): void {
            if ($failingContacts->contains($log->getLead())) {
                throw $this->createStub($errorClass);
            }
        });
        $event       = $this->createActionEvent();
        $eventLogger = $this->getLogger();

        $firstGroup = new ArrayCollection($contacts);
        $eventLogger->generateLogsFromContacts($event, new ActionAccessor([]), $firstGroup, false);
        $this->assertSame([$contacts[0], $contacts[2]], $firstGroup->getValues());
        $this->assertSame($expectedLockedContactCount, $eventLogger->getLockedContactCount());

        $failingContacts->clear();
        $secondGroup = new ArrayCollection($contacts);
        $eventLogger->generateLogsFromContacts($event, new ActionAccessor([]), $secondGroup, false);
        $this->assertSame($contacts, $secondGroup->getValues());
        $this->assertSame(0, $eventLogger->getLockedContactCount());
    }

    /**
     * The logs are saved in groups of 20, so the locked contact is already left out when the log of the last contact fails.
     */
    public function testContactLeftOutBeforeAnErrorStaysInTheNextGroup(): void
    {
        $contacts      = $this->createContacts(21);
        $lockedContact = $contacts[0];
        $errors        = new \SplObjectStorage();
        $errors->attach($lockedContact, $this->createStub(LockWaitTimeoutException::class));
        $errors->attach($contacts[20], new \RuntimeException('The database is gone.'));
        $this->leadEventLogRepository->method('upsert')->willReturnCallback(static function (LeadEventLog $log) use ($errors): void {
            if ($errors->contains($log->getLead())) {
                throw $errors[$log->getLead()];
            }
        });
        $event       = $this->createActionEvent();
        $eventLogger = $this->getLogger();

        try {
            $eventLogger->generateLogsFromContacts($event, new ActionAccessor([]), new ArrayCollection($contacts), false);
            $this->fail('The error of the last contact must be thrown.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The database is gone.', $error->getMessage());
        }

        $errors->detach($lockedContact);
        $nextGroup = new ArrayCollection([$lockedContact]);
        $eventLogger->generateLogsFromContacts($event, new ActionAccessor([]), $nextGroup, false);
        $this->assertSame([$lockedContact], $nextGroup->getValues());
    }

    public function testContactIsLockedUntilAllItsLogsAreSaved(): void
    {
        $lockedRotations = new ArrayCollection([1, 2]);
        $this->leadEventLogRepository->method('upsert')->willReturnCallback(function (LeadEventLog $log) use ($lockedRotations): void {
            if ($lockedRotations->contains($log->getRotation())) {
                throw $this->createStub(LockWaitTimeoutException::class);
            }
        });
        $eventLogger = $this->getLogger();
        $firstLog    = $this->createLog(2, 1);
        $secondLog   = $this->createLog(2, 2);

        $eventLogger->queueToPersist($firstLog);
        $eventLogger->queueToPersist($secondLog);
        $eventLogger->persistQueuedLogs();
        $this->assertSame(1, $eventLogger->getLockedContactCount());

        $lockedRotations->removeElement(2);
        $eventLogger->queueToPersist($secondLog);
        $eventLogger->persistQueuedLogs();
        $this->assertSame(1, $eventLogger->getLockedContactCount());
        $this->assertTrue($eventLogger->hasUnsavedLog(2));

        $lockedRotations->clear();
        $eventLogger->queueToPersist($firstLog);
        $eventLogger->persistQueuedLogs();
        $this->assertSame(0, $eventLogger->getLockedContactCount());
        $this->assertFalse($eventLogger->hasUnsavedLog(2));
    }

    public function testLockedContactsAreForgottenAfterAReset(): void
    {
        $this->leadEventLogRepository->method('upsert')->willThrowException($this->createStub(LockWaitTimeoutException::class));
        $eventLogger = $this->getLogger();
        $eventLogger->queueToPersist($this->createLog(2, 1));
        $eventLogger->queueToPersist($this->createLog(3, 1));
        $eventLogger->persistQueuedLogs();
        $this->assertSame(2, $eventLogger->getLockedContactCount());

        $eventLogger->resetUnsavedLogs();
        $this->assertSame(0, $eventLogger->getLockedContactCount());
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

    /**
     * @param int[] $contactIds
     *
     * @return int[]
     */
    private function getContactIdsOfPersistedLogs(array $contactIds): array
    {
        $eventLogger = $this->getLogger();
        foreach ($contactIds as $contactId) {
            $eventLogger->queueToPersist($this->createLog($contactId, 1));
        }

        return array_values($eventLogger->persistQueuedLogs()->map(fn (LeadEventLog $log): int => $log->getLead()->getId())->toArray());
    }

    /**
     * @return Lead[]
     */
    private function createContacts(int $contactCount): array
    {
        return array_map(static function (int $contactId): Lead {
            $contact = new Lead();
            $contact->setId($contactId);

            return $contact;
        }, range(1, $contactCount));
    }

    private function createActionEvent(): Event
    {
        $this->ipLookupHelper->method('getIpAddress')->willReturn(new IpAddress());
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getId')->willReturn(1);
        $event = new Event();
        $event->setCampaign($campaign);
        $event->setEventType(Event::TYPE_ACTION);

        return $event;
    }

    /**
     * Creates the log of a contact for event 7.
     */
    private function createLog(int $contactId, int $rotation): LeadEventLog
    {
        $event = $this->createStub(Event::class);
        $event->method('getId')->willReturn(7);
        $contact = new Lead();
        $contact->setId($contactId);

        $log = $this->createStub(LeadEventLog::class);
        $log->method('getId')->willReturn($contactId);
        $log->method('getLead')->willReturn($contact);
        $log->method('getEvent')->willReturn($event);
        $log->method('getRotation')->willReturn($rotation);

        return $log;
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
            $this->logger,
        );
    }
}
