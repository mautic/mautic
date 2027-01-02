<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Executioner;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Enum\RepublishBehavior;
use Mautic\CampaignBundle\Event\CampaignExecutionEvent;
use Mautic\CampaignBundle\Event\ScheduledBatchEvent;
use Mautic\CampaignBundle\Executioner\EventExecutioner;
use Mautic\CampaignBundle\Executioner\Scheduler\EventScheduler;
use Mautic\CoreBundle\Entity\AuditLog;
use Mautic\CoreBundle\Entity\OptimisticLockInterface;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Traits\LoggerTrait;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\LeadEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class EventExecutionerLockTest extends MauticMysqlTestCase
{
    use LoggerTrait {
        setUp as loggerTraitSetup;
    }

    private const ADD_POINTS = 10;

    private EventExecutioner $eventExecutioner;

    private EventDispatcherInterface $eventDispatcher;

    protected function setUp(): void // @phpstan-ignore phpunit.callParent
    {
        defined('MAUTIC_CAMPAIGN_SYSTEM_TRIGGERED') || define('MAUTIC_CAMPAIGN_SYSTEM_TRIGGERED', 1);

        $this->loggerTraitSetup();

        $this->eventExecutioner = self::getContainer()->get(EventExecutioner::class);
        $this->eventDispatcher  = self::getContainer()->get(EventDispatcherInterface::class);
    }

    public function testLogsAreSkippedWhenAlreadyExecuted(): void
    {
        $event    = $this->createEvent($this->createCampaign());
        $contact  = $this->createContact();
        $this->em->flush();

        $this->assertSame(0, $contact->getPoints());

        $contacts = new ArrayCollection([$contact->getId() => $contact]);
        $this->eventExecutioner->executeForContacts($event, $contacts);
        $this->assertSame(self::ADD_POINTS, $contact->getPoints(), 'Points should be added.');

        $logs = $this->em->getRepository(LeadEventLog::class)->findAll();
        $this->assertCount(1, $logs);

        $log = reset($logs);
        $this->assertInstanceOf(LeadEventLog::class, $log);
        $this->assertSame(2, $log->getVersion(), 'Version should be incremented.');

        $this->eventExecutioner->executeLogs($event, new ArrayCollection($logs));
        $this->assertSame(self::ADD_POINTS, $contact->getPoints(), 'Points should not be added as the log has been executed already.');
        $this->assertTrue($this->testHandler->hasErrorThatContains(sprintf(
            'Campaign event log ID "%s" was skipped as it had been executed already.',
            $log->getId(),
        )), 'There should be an error log regarding the skipped log.');
    }

    public function testConditionLogsAreSkippedWhenAlreadyExecuted(): void
    {
        $event    = $this->createConditionEvent($this->createCampaign());
        $contact  = $this->createContact();
        $this->em->flush();

        $this->assertSame(0, $contact->getPoints());

        $contacts = new ArrayCollection([$contact->getId() => $contact]);
        $this->eventExecutioner->executeForContacts($event, $contacts);

        $logs = $this->em->getRepository(LeadEventLog::class)->findAll();
        $this->assertCount(1, $logs);

        $log = reset($logs);
        $this->assertInstanceOf(LeadEventLog::class, $log);
        $this->assertSame(2, $log->getVersion(), 'Version should be incremented.');

        $this->eventExecutioner->executeLogs($event, new ArrayCollection($logs));
        $this->assertTrue($this->testHandler->hasErrorThatContains(sprintf(
            'Campaign condition event log ID "%s" was skipped as it had been executed already.',
            $log->getId(),
        )), 'There should be an error log regarding the skipped log.');
    }

    public function testFailedLogsCanBeReExecuted(): void
    {
        $event    = $this->createEvent($this->createCampaign());
        $contact  = $this->createContact();
        $this->em->flush();

        $this->assertSame(0, $contact->getPoints());

        $listener = $this->makeEventExecutionFail();
        $contacts = new ArrayCollection([$contact->getId() => $contact]);
        $this->eventExecutioner->executeForContacts($event, $contacts);
        $this->assertSame(0, $contact->getPoints(), 'Points should not be added as the execution failed.');

        $logs = $this->em->getRepository(LeadEventLog::class)->findAll();
        $this->assertCount(1, $logs);

        $log = reset($logs);
        $this->assertInstanceOf(LeadEventLog::class, $log);
        $this->assertSame(1, $log->getVersion(), 'Version should be reset when execution failed.');

        $this->makeEventExecutionPass($listener);
        $this->eventExecutioner->executeLogs($event, new ArrayCollection($logs));
        $this->assertSame(self::ADD_POINTS, $contact->getPoints(), 'Points should be added as the log\'s version has been reset when execution failed.');
        $this->assertFalse($this->testHandler->hasWarningThatContains(sprintf(
            'Campaign event log ID "%s" was skipped as it had been executed already.',
            $log->getId(),
        )), 'There should not be any warning log regarding skipped logs.');
    }

    /**
     * @return iterable<string, array{\Throwable, bool}> the error, and whether the condition had been scheduled before
     */
    public static function provideConditionErrors(): iterable
    {
        yield 'exception in an immediate condition' => [new \RuntimeException('Made up exception'), false];
        yield 'exception in a scheduled condition'  => [new \RuntimeException('Made up exception'), true];
        yield 'PHP error in an immediate condition' => [new \TypeError('Made up PHP error'), false];
        yield 'PHP error in a scheduled condition'  => [new \TypeError('Made up PHP error'), true];
    }

    #[DataProvider('provideConditionErrors')]
    public function testConditionErrorOfOneContactDoesNotStopTheOthers(\Throwable $error, bool $isScheduled): void
    {
        $condition      = $this->createConditionWithAction();
        $firstContact   = $this->createContact(5);
        $failingContact = $this->createContact(5);
        $lastContact    = $this->createContact(5);
        $this->em->flush();
        $listener = $this->makeConditionThrow($failingContact, $error);

        $scheduledLogIds = [];
        $this->eventDispatcher->addListener(CampaignEvents::ON_EVENT_SCHEDULED_BATCH, static function (ScheduledBatchEvent $event) use ($failingContact, &$scheduledLogIds): void {
            $scheduledLogIds[] = $event->findLogByContactId($failingContact->getId())->getId();
        });

        $earliestRetry = new \DateTime('@'.strtotime('+1 hour'));
        $this->executeCondition($condition, [$firstContact, $failingContact, $lastContact], $isScheduled);
        $latestRetry = new \DateTime('+1 hour');

        $this->assertSame(5 + self::ADD_POINTS, $firstContact->getPoints(), 'The contact before the failing one should go on.');
        $this->assertSame(5, $failingContact->getPoints(), 'The failing contact should wait.');
        $this->assertSame(5 + self::ADD_POINTS, $lastContact->getPoints(), 'The contact after the failing one should go on.');
        $this->assertTrue($this->testHandler->hasErrorThatContains($error->getMessage()));

        $failedLog = $this->findLog($condition, $failingContact);
        $this->assertTrue($failedLog->getIsScheduled());
        $this->assertGreaterThanOrEqual($earliestRetry, $failedLog->getTriggerDate());
        $this->assertLessThanOrEqual($latestRetry, $failedLog->getTriggerDate());
        $this->assertSame(OptimisticLockInterface::INITIAL_VERSION, $failedLog->getVersion());
        $this->assertSame([$failedLog->getId()], array_unique($scheduledLogIds), 'Listeners should find the failed log by its contact.');

        $this->eventDispatcher->removeListener(LeadEvents::ON_CAMPAIGN_TRIGGER_CONDITION, $listener);
        $this->executeLogById($failedLog, '+30 minutes');
        $this->assertSame(5, $this->getStoredPoints($failingContact), 'The failing contact should wait until its retry is due.');
        $this->assertTrue($this->findLog($condition, $failingContact)->getIsScheduled());

        $this->executeLogById($failedLog, '+2 hours');
        $this->assertSame(5 + self::ADD_POINTS, $this->getStoredPoints($failingContact), 'The failing contact should go on once the error is gone.');
        $this->assertFalse($this->findLog($condition, $failingContact)->getIsScheduled());
    }

    #[TestWith([false], 'immediate condition')]
    #[TestWith([true], 'scheduled condition')]
    public function testErrorInAListenerOfTheRetryStopsNobody(bool $isScheduled): void
    {
        $condition      = $this->createConditionWithAction();
        $failingContact = $this->createContact(5);
        $otherContact   = $this->createContact(5);
        $this->em->flush();
        $this->makeConditionThrow($failingContact, new \RuntimeException('Made up exception'));
        $this->eventDispatcher->addListener(CampaignEvents::ON_EVENT_SCHEDULED_BATCH, static function (): never {
            throw new \RuntimeException('Made up exception of a listener');
        });

        $this->executeCondition($condition, [$failingContact, $otherContact], $isScheduled);

        $this->assertSame(5 + self::ADD_POINTS, $otherContact->getPoints(), 'The other contact should go on.');
        $this->assertTrue($this->testHandler->hasErrorThatContains('Made up exception of a listener'));
        $failedLog = $this->findLog($condition, $failingContact);
        $this->assertTrue($failedLog->getIsScheduled());
        $this->assertSame(OptimisticLockInterface::INITIAL_VERSION, $failedLog->getVersion(), 'The retry should not be locked.');
    }

    /**
     * The step is called by its log ID before the date of its retry. It does not run, and nothing is saved or sent to the listeners.
     */
    #[TestWith(['-15 seconds', false], 'in the same minute')]
    #[TestWith(['-30 minutes', false], 'half an hour before')]
    #[TestWith(['-15 seconds', true], 'in the same minute, on the date of the condition')]
    #[TestWith(['-30 minutes', true], 'half an hour before, on the date of the condition')]
    public function testRetryThatIsNotDueIsLeftAsItIs(string $timeBeforeRetry, bool $isOnDateOfCondition): void
    {
        $condition = $this->createConditionWithAction();
        $contact   = $this->createContact(5);
        $log       = $this->createScheduledLog($condition, $contact);
        $this->em->flush();
        $log->setRescheduleInterval((new \DateTime())->diff(new \DateTime('tomorrow 12:00:45')));
        self::getContainer()->get(EventScheduler::class)->rescheduleFailures(new ArrayCollection([$log]));
        $retryDate = $this->findLog($condition, $contact)->getTriggerDate();
        if ($isOnDateOfCondition) {
            $condition->setTriggerMode(Event::TRIGGER_MODE_DATE);
            $condition->setTriggerDate($retryDate);
            $this->em->persist($condition);
            $this->em->flush();
        }
        $this->eventDispatcher->addListener(CampaignEvents::ON_EVENT_SCHEDULED_BATCH, static function (): never {
            throw new \RuntimeException('Made up exception of a listener');
        });

        $this->executeLogById($log, $retryDate->format(\DATE_ATOM).' '.$timeBeforeRetry);
        $this->assertSame(5, $this->getStoredPoints($contact));
        $waitingLog = $this->findLog($condition, $contact);
        $this->assertTrue($waitingLog->getIsScheduled());
        $this->assertEquals($retryDate, $waitingLog->getTriggerDate());

        $this->executeLogById($log, $retryDate->format(\DATE_ATOM));
        $this->assertSame(5 + self::ADD_POINTS, $this->getStoredPoints($contact));
        $this->assertFalse($this->findLog($condition, $contact)->getIsScheduled());
    }

    /**
     * An earlier pause of the campaign gave the event a date that is later than its interval. That is no retry, so the event follows the rules of the campaign again after it is republished.
     */
    public function testEventWithALaterDateThanItsIntervalIsNotTakenForARetry(): void
    {
        $condition = $this->createConditionWithAction();
        $condition->setTriggerMode(Event::TRIGGER_MODE_INTERVAL);
        $condition->setTriggerInterval(1);
        $condition->setTriggerIntervalUnit('d');
        $condition->getCampaign()->setIsPublished(true);
        $condition->getCampaign()->setRepublishBehavior(RepublishBehavior::RESTART_ON_PUBLISH->value);
        $contact = $this->createContact(5);
        $log     = $this->createScheduledLog($condition, $contact);
        $log->setTriggerDate(new \DateTime('+10 days'), 'Campaign republish behavior: restart_on_publish');
        $this->em->flush();
        $republishing = new AuditLog();
        $republishing->setBundle('campaign');
        $republishing->setObject('campaign');
        $republishing->setObjectId($condition->getCampaign()->getId());
        $republishing->setAction('update');
        $republishing->setUserName('admin');
        $republishing->setUserId(1);
        $republishing->setIpAddress('127.0.0.1');
        $republishing->setDateAdded(new \DateTime('-2 days'));
        $republishing->setDetails(['isPublished' => [false, true]]);
        $this->em->persist($republishing);
        $this->em->flush();

        $this->executeLogById($log, 'now');

        $this->assertSame(5 + self::ADD_POINTS, $this->getStoredPoints($contact));
        $this->assertFalse($this->findLog($condition, $contact)->getIsScheduled());
    }

    /**
     * The listener stands for another worker, which finishes the retry before the first one goes on with the other contact.
     */
    #[TestWith([false], 'immediate condition')]
    #[TestWith([true], 'scheduled condition')]
    public function testRetryFinishedByAnotherWorkerIsNotScheduledAgain(bool $isScheduled): void
    {
        $condition      = $this->createConditionWithAction();
        $failingContact = $this->createContact(5);
        $otherContact   = $this->createContact(5);
        $this->em->flush();
        $this->makeConditionThrow($failingContact, new \RuntimeException('Made up exception'));
        $this->eventDispatcher->addListener(CampaignEvents::ON_EVENT_SCHEDULED_BATCH, function (ScheduledBatchEvent $event): void {
            $this->connection->update(
                $this->em->getClassMetadata(LeadEventLog::class)->getTableName(),
                ['is_scheduled' => 0, 'version' => OptimisticLockInterface::INITIAL_VERSION + 1],
                ['id' => $event->getScheduled()->first()->getId()]
            );
        });

        $this->executeCondition($condition, [$failingContact, $otherContact], $isScheduled);

        $this->assertSame(5 + self::ADD_POINTS, $otherContact->getPoints(), 'The other contact should go on.');
        $finishedLog = $this->findLog($condition, $failingContact);
        $this->assertFalse($finishedLog->getIsScheduled());
        $this->assertSame(OptimisticLockInterface::INITIAL_VERSION + 1, $finishedLog->getVersion());
    }

    /**
     * Returns a condition that contacts with 5 points pass, with an action on its "yes" path that adds points.
     */
    private function createConditionWithAction(): Event
    {
        $campaign  = $this->createCampaign();
        $condition = $this->createConditionEvent($campaign);
        $action    = $this->createEvent($campaign);
        $action->setParent($condition);
        $action->setDecisionPath('yes');
        $action->setTriggerMode(Event::TRIGGER_MODE_IMMEDIATE);
        $condition->addChild($action);

        return $condition;
    }

    private function makeConditionThrow(Lead $failingContact, \Throwable $error): callable
    {
        $listener = static function (CampaignExecutionEvent $event) use ($failingContact, $error): void { // @phpstan-ignore parameter.deprecatedClass
            if ($event->getLead() === $failingContact) {
                throw $error;
            }
        };
        $this->eventDispatcher->addListener(LeadEvents::ON_CAMPAIGN_TRIGGER_CONDITION, $listener, 9999);

        return $listener;
    }

    /**
     * @param Lead[] $contacts
     */
    private function executeCondition(Event $condition, array $contacts, bool $isScheduled): void
    {
        if (!$isScheduled) {
            $this->eventExecutioner->executeForContacts($condition, new ArrayCollection(array_combine(array_map(static fn (Lead $contact) => $contact->getId(), $contacts), $contacts)));

            return;
        }

        $logs = new ArrayCollection(array_map(fn (Lead $contact): LeadEventLog => $this->createScheduledLog($condition, $contact), $contacts));
        $this->em->flush();
        $this->eventExecutioner->executeLogs($condition, $logs);
    }

    private function executeLogById(LeadEventLog $log, string $executionTime): void
    {
        $this->testSymfonyCommand('mautic:campaigns:execute', [
            '--scheduled-log-ids' => $log->getId(),
            '--execution-time'    => (new \DateTime($executionTime))->format(\DATE_ATOM),
        ]);
    }

    private function findLog(Event $event, Lead $contact): LeadEventLog
    {
        $log = $this->em->getRepository(LeadEventLog::class)->findOneBy(['event' => $event->getId(), 'lead' => $contact->getId()]);
        $this->assertInstanceOf(LeadEventLog::class, $log);
        $this->em->refresh($log);

        return $log;
    }

    private function getStoredPoints(Lead $contact): int
    {
        return (int) $this->connection->fetchOne('SELECT points FROM '.$this->em->getClassMetadata(Lead::class)->getTableName().' WHERE id = ?', [$contact->getId()]);
    }

    private function createCampaign(): Campaign
    {
        $campaign = new Campaign();
        $campaign->setName('Test Campaign');
        $this->em->persist($campaign);

        return $campaign;
    }

    private function createEvent(Campaign $campaign): Event
    {
        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName('Add points');
        $event->setType('lead.changepoints');
        $event->setEventType('action');
        $event->setProperties(['points' => self::ADD_POINTS]);
        $this->em->persist($event);

        return $event;
    }

    private function createConditionEvent(Campaign $campaign): Event
    {
        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName('Contact Field Condition');
        $event->setType('lead.field_value');
        $event->setEventType('condition');
        $event->setProperties([
            'field'    => 'points',
            'operator' => 'gt',
            'value'    => '4',
        ]);
        $this->em->persist($event);

        return $event;
    }

    private function createContact(int $points = 0): Lead
    {
        $contact = new Lead();
        $contact->setPoints($points);
        $this->em->persist($contact);

        return $contact;
    }

    private function createScheduledLog(Event $event, Lead $contact): LeadEventLog
    {
        $log = new LeadEventLog();
        $log->setEvent($event);
        $log->setCampaign($event->getCampaign());
        $log->setLead($contact);
        $log->setDateTriggered(new \DateTime('-1 day'));
        $log->setTriggerDate(new \DateTime('-1 hour'));
        $this->em->persist($log);

        return $log;
    }

    private function makeEventExecutionFail(): callable
    {
        $listener = function (CampaignExecutionEvent $event): void { // @phpstan-ignore parameter.deprecatedClass
            $event->setResult(false);
            $event->stopPropagation();
        };
        $this->eventDispatcher->addListener(LeadEvents::ON_CAMPAIGN_TRIGGER_ACTION, $listener, 9999); // @phpstan-ignore classConstant.deprecated

        return $listener;
    }

    private function makeEventExecutionPass(callable $listener): void
    {
        $this->eventDispatcher->removeListener(LeadEvents::ON_CAMPAIGN_TRIGGER_ACTION, $listener); // @phpstan-ignore classConstant.deprecated
    }
}
