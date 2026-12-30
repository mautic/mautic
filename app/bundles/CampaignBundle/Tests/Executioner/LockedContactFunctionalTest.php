<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Executioner;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Command\ResumeStuckCampaignCommand;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\ScheduledEvent;
use Mautic\CampaignBundle\Executioner\Scheduler\EventScheduler;
use Mautic\CoreBundle\Event\JobExtendTimeEvent;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class LockedContactFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    protected $useCleanupRollback = false;

    private const ONE_CONTACT_LOCKED_MESSAGE = '1 contact has events that did not run, because another process keeps the contact locked.';

    private Connection $otherConnection;

    private Campaign $campaign;

    /**
     * @var Lead[]
     */
    private array $contacts;

    protected function setUp(): void
    {
        parent::setUp();

        defined('MAUTIC_CAMPAIGN_SYSTEM_TRIGGERED') || define('MAUTIC_CAMPAIGN_SYSTEM_TRIGGERED', 1);

        $this->otherConnection = DriverManager::getConnection($this->connection->getParams());
        $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        $this->contacts = [$this->createLead('Anna'), $this->createLead('Bea'), $this->createLead('Carl')];
        $this->campaign = $this->createCampaign('Points');
        $this->em->flush();
        foreach ($this->contacts as $contact) {
            $this->addContactToCampaign($contact, $this->campaign);
        }
    }

    protected function beforeTearDown(): void
    {
        $this->otherConnection->close();
    }

    public function testOnlyTheLockedContactWaitsForTheNextRun(): void
    {
        $this->createPointsEvent(1, 'immediate');

        $this->lockContact($this->contacts[1]);
        $this->triggerCampaign();
        $this->assertSame([], $this->getContactIdsInMemory());
        $this->assertSame([10, 0, 10], $this->getPoints());

        $this->otherConnection->rollBack();
        $this->triggerCampaign();
        $this->assertSame([10, 10, 10], $this->getPoints());
    }

    #[DataProvider('provideTriggerModes')]
    public function testLockedContactWaitsWithAllStartingEvents(string $triggerMode, string $releasingEventName): void
    {
        $this->createPointsEvent(1, $triggerMode);
        $this->createPointsEvent(2, 'immediate');
        self::getContainer()->get(EventDispatcherInterface::class)->addListener($releasingEventName, function (): void {
            if ($this->otherConnection->isTransactionActive()) {
                $this->otherConnection->rollBack();
            }
        });

        $this->lockContact($this->contacts[1]);
        $this->triggerCampaign();
        $this->assertSame([2, 0, 2], $this->countLogs());

        $this->triggerCampaign();
        $this->assertSame([2, 2, 2], $this->countLogs());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideTriggerModes(): iterable
    {
        yield 'the first event runs at once' => ['immediate', CampaignEvents::ON_EVENT_EXECUTED_BATCH];
        yield 'the first event has a delay' => ['interval', CampaignEvents::ON_EVENT_SCHEDULED_BATCH];
    }

    /**
     * The listener schedules another event, as a plugin can do. The locked contact stays out all the same.
     */
    #[DataProvider('provideTriggerHours')]
    public function testOnlySavedSchedulesAreAnnouncedAndCounted(?string $triggerHour): void
    {
        $firstEvent = $this->createPointsEvent(1, 'interval');
        $firstEvent->setTriggerHour($triggerHour);
        $nextEvent = $this->createPointsEvent(2, 'interval');
        $nextEvent->setParent($firstEvent);
        $this->saveEvents($firstEvent, $nextEvent);
        $announcedNames = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(CampaignEvents::ON_EVENT_SCHEDULED, function (ScheduledEvent $event) use ($firstEvent, $nextEvent, &$announcedNames): void {
            if ($event->getLog()->getEvent()->getId() === $firstEvent->getId()) {
                $announcedNames[] = $event->getLog()->getLead()->getFirstname();
                self::getContainer()->get(EventScheduler::class)->scheduleForContact($this->em->find(Event::class, $nextEvent->getId()), new \DateTime('+2 days'), $event->getLog()->getLead());
            }
        });

        $this->lockContact($this->contacts[1]);
        $output = $this->triggerCampaign();

        $this->assertSame([2, 0, 2], $this->countLogs());
        $this->assertSame(['Anna', 'Carl'], $announcedNames);
        $this->assertStringContainsString('2 total events were scheduled', $output);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function provideTriggerHours(): iterable
    {
        yield 'one date for all contacts' => [null];
        yield 'a date for each contact' => ['12:00'];
    }

    public function testLockedContactOnInactivePathWaitsForTheNextRun(): void
    {
        $decision = $this->createEvent('Visits a page', $this->campaign, 'page.pagehit', 'decision');
        $action   = $this->createPointsEvent(2, 'immediate');
        $action->setParent($decision);
        $action->setDecisionPath(Event::PATH_INACTION);
        $this->saveEvents($decision, $action);

        $this->lockContact($this->contacts[1]);
        $this->triggerCampaign();
        $this->assertSame([], $this->getContactIdsInMemory());
        $this->assertSame([10, 0, 10], $this->getPoints());

        $this->otherConnection->rollBack();
        $this->triggerCampaign();
        $this->assertSame([10, 10, 10], $this->getPoints());
    }

    public function testResumeCommandReportsTheLockedContact(): void
    {
        $this->createStuckEvents();

        $this->lockContact($this->contacts[1]);
        $commandTester = $this->resumeCampaign();
        $this->assertSame([10, 0, 10], $this->getPoints());
        $this->assertStringContainsString(self::ONE_CONTACT_LOCKED_MESSAGE, $commandTester->getDisplay());
        $this->assertStringNotContainsString('All next events processed.', $commandTester->getDisplay());
        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());

        $this->otherConnection->rollBack();
        $commandTester = $this->resumeCampaign();
        $this->assertSame([10, 10, 10], $this->getPoints());
        $this->assertStringContainsString('All next events processed.', $commandTester->getDisplay());
        $commandTester->assertCommandIsSuccessful();
    }

    public function testResumeCommandReportsTheLockedContactInEachRunOfAProcess(): void
    {
        $this->createStuckEvents();

        $this->lockContact($this->contacts[1]);
        $this->resumeCampaign();
        $commandTester = $this->resumeCampaign();

        $this->assertSame([10, 0, 10], $this->getPoints());
        $this->assertStringContainsString(self::ONE_CONTACT_LOCKED_MESSAGE, $commandTester->getDisplay());
        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
    }

    /**
     * The last contact gets another try in the same run, although no batch is left after its own.
     */
    public function testResumeCommandTriesTheLastContactOfTheLastBatchAgain(): void
    {
        $this->createStuckEvents();
        $this->releaseContactAfterTheFirstBatch();

        $this->lockContact($this->contacts[2]);
        $commandTester = $this->resumeCampaign();

        $this->assertSame([10, 10, 10], $this->getPoints());
        $this->assertStringContainsString('All next events processed.', $commandTester->getDisplay());
        $commandTester->assertCommandIsSuccessful();
    }

    public function testResumeCommandEndsWhenTheLastContactStaysLocked(): void
    {
        $this->createStuckEvents();

        $this->lockContact($this->contacts[2]);
        $commandTester = $this->resumeCampaign();

        $this->assertSame([10, 10, 0], $this->getPoints());
        $this->assertStringContainsString(self::ONE_CONTACT_LOCKED_MESSAGE, $commandTester->getDisplay());
        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
    }

    /**
     * The last contact of a batch is also the first one of the next batch, so its event gets another try in the same run.
     */
    public function testResumeCommandReportsNoEventThatRanInTheNextBatch(): void
    {
        $this->createStuckEvents();
        $this->releaseContactAfterTheFirstBatch();

        $this->lockContact($this->contacts[1]);
        $commandTester = $this->resumeCampaign(['--batch-limit' => 2]);

        $this->assertSame([10, 10, 10], $this->getPoints());
        $this->assertStringNotContainsString('did not run', $commandTester->getDisplay());
        $commandTester->assertCommandIsSuccessful();
    }

    /**
     * The first event of the contact runs at its second try, so the second event has to run too.
     */
    public function testResumeCommandWithOneEventPerBatchRunsAllEventsOfAReleasedContact(): void
    {
        $this->createStuckEvents(2);
        $this->releaseContactAfterTheFirstBatch();

        $this->lockContact($this->contacts[0]);
        $commandTester = $this->resumeCampaign(['--batch-limit' => 1]);

        $this->assertSame([20, 20, 20], $this->getPoints());
        $commandTester->assertCommandIsSuccessful();
    }

    /**
     * Only the first of the two events of the locked contact is tried, so the contacts are counted and not the events.
     */
    public function testResumeCommandWithOneEventPerBatchGoesOnAfterTheLockedContact(): void
    {
        $this->createStuckEvents(2);

        $this->lockContact($this->contacts[1]);
        $commandTester = $this->resumeCampaign(['--batch-limit' => 1]);

        $this->assertSame([20, 0, 20], $this->getPoints());
        $this->assertStringContainsString(self::ONE_CONTACT_LOCKED_MESSAGE, $commandTester->getDisplay());
        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
    }

    private function releaseContactAfterTheFirstBatch(): void
    {
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(JobExtendTimeEvent::class, function (): void {
            if ($this->otherConnection->isTransactionActive()) {
                $this->otherConnection->rollBack();
            }
        });
    }

    /**
     * Creates an event that all contacts did, and events after it that no contact did.
     */
    private function createStuckEvents(int $numberOfNextEvents = 1): void
    {
        $firstEvent = $this->createPointsEvent(1, 'immediate');
        $nextEvents = [];
        for ($i = 0; $i < $numberOfNextEvents; ++$i) {
            $nextEvent = $this->createPointsEvent(2 + $i, 'immediate');
            $nextEvent->setParent($firstEvent);
            $nextEvent->setDateLinked(new \DateTime('-1 day'));
            $nextEvents[] = $nextEvent;
        }
        foreach ($this->contacts as $contact) {
            $this->createCampaignLeadEventLog($contact, $firstEvent, $this->campaign)->setDateTriggered(new \DateTime());
        }
        $this->saveEvents($firstEvent, ...$nextEvents);
    }

    private function saveEvents(Event ...$events): void
    {
        foreach ($events as $event) {
            $this->em->persist($event);
        }
        $this->em->flush();
    }

    /**
     * @return int[]
     */
    private function getContactIdsInMemory(): array
    {
        return array_map(intval(...), array_keys($this->em->getUnitOfWork()->getIdentityMap()[Lead::class] ?? []));
    }

    private function createPointsEvent(int $order, string $triggerMode): Event
    {
        $event = $this->createEvent("Points {$order}", $this->campaign, 'lead.changepoints', 'action', ['points' => 10]);
        $event->setOrder($order);
        $event->setTriggerMode($triggerMode);
        $event->setTriggerIntervalUnit('d');
        $this->em->flush();

        return $event;
    }

    /**
     * Keeps the row of a contact locked, as another process does while it saves the contact.
     */
    private function lockContact(Lead $contact): void
    {
        $this->otherConnection->beginTransaction();
        $this->otherConnection->executeQuery(
            sprintf('SELECT id FROM %s WHERE id = ? FOR UPDATE', $this->em->getClassMetadata(Lead::class)->getTableName()),
            [$contact->getId()]
        );
    }

    private function triggerCampaign(): string
    {
        $this->em->clear();

        return $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $this->campaign->getId()])->getDisplay();
    }

    /**
     * @param array<string, int> $options
     */
    private function resumeCampaign(array $options = []): CommandTester
    {
        $this->em->clear();

        return $this->testSymfonyCommand(ResumeStuckCampaignCommand::COMMAND_NAME, ['campaign-id' => $this->campaign->getId(), ...$options]);
    }

    /**
     * @return int[]
     */
    private function getPoints(): array
    {
        $this->em->clear();

        return array_map(fn (Lead $contact): int => $this->em->find(Lead::class, $contact->getId())->getPoints(), $this->contacts);
    }

    /**
     * @return int[]
     */
    private function countLogs(): array
    {
        return array_map(fn (Lead $contact): int => $this->em->getRepository(LeadEventLog::class)->count(['lead' => $contact->getId()]), $this->contacts);
    }
}
