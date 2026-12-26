<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Executioner;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\CampaignExecutionEvent;
use Mautic\CampaignBundle\Event\ScheduledBatchEvent;
use Mautic\CampaignBundle\Executioner\EventExecutioner;
use Mautic\CoreBundle\Entity\OptimisticLockInterface;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Traits\LoggerTrait;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\LeadEvents;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $campaign  = $this->createCampaign();
        $condition = $this->createConditionEvent($campaign);
        $action    = $this->createEvent($campaign);
        $action->setParent($condition);
        $action->setDecisionPath('yes');
        $action->setTriggerMode(Event::TRIGGER_MODE_IMMEDIATE);
        $condition->addChild($action);
        $firstContact   = $this->createContact(5);
        $failingContact = $this->createContact(5);
        $lastContact    = $this->createContact(5);
        $this->em->flush();

        $listener = static function (CampaignExecutionEvent $event) use ($failingContact, $error): void { // @phpstan-ignore parameter.deprecatedClass
            if ($event->getLead() === $failingContact) {
                throw $error;
            }
        };
        $this->eventDispatcher->addListener(LeadEvents::ON_CAMPAIGN_TRIGGER_CONDITION, $listener, 9999);

        $scheduledLogIds = [];
        $this->eventDispatcher->addListener(CampaignEvents::ON_EVENT_SCHEDULED_BATCH, static function (ScheduledBatchEvent $event) use ($failingContact, &$scheduledLogIds): void {
            $scheduledLogIds[] = $event->findLogByContactId($failingContact->getId())->getId();
        });

        $contacts = new ArrayCollection();
        $logs     = new ArrayCollection();
        foreach ([$firstContact, $failingContact, $lastContact] as $contact) {
            $contacts->set($contact->getId(), $contact);
            if ($isScheduled) {
                $logs->add($this->createScheduledLog($condition, $contact));
            }
        }

        $earliestRetry = new \DateTime('@'.strtotime('+1 hour'));
        if ($isScheduled) {
            $this->em->flush();
            $this->eventExecutioner->executeLogs($condition, $logs);
        } else {
            $this->eventExecutioner->executeForContacts($condition, $contacts);
        }
        $latestRetry = new \DateTime('+1 hour');

        $this->assertSame(5 + self::ADD_POINTS, $firstContact->getPoints(), 'The contact before the failing one should go on.');
        $this->assertSame(5, $failingContact->getPoints(), 'The failing contact should wait.');
        $this->assertSame(5 + self::ADD_POINTS, $lastContact->getPoints(), 'The contact after the failing one should go on.');
        $this->assertTrue($this->testHandler->hasErrorThatContains($error->getMessage()));

        $failedLog = $this->em->getRepository(LeadEventLog::class)->findOneBy(['event' => $condition->getId(), 'lead' => $failingContact->getId()]);
        $this->assertInstanceOf(LeadEventLog::class, $failedLog);
        $this->em->refresh($failedLog);
        $this->assertTrue($failedLog->getIsScheduled());
        $this->assertGreaterThanOrEqual($earliestRetry, $failedLog->getTriggerDate());
        $this->assertLessThanOrEqual($latestRetry, $failedLog->getTriggerDate());
        $this->assertSame(OptimisticLockInterface::INITIAL_VERSION, $failedLog->getVersion());
        $this->assertSame([$failedLog->getId()], array_unique($scheduledLogIds), 'Listeners should find the failed log by its contact.');

        $this->eventDispatcher->removeListener(LeadEvents::ON_CAMPAIGN_TRIGGER_CONDITION, $listener);
        $this->eventExecutioner->executeLogs($condition, new ArrayCollection([$failedLog]));
        $this->assertSame(5 + self::ADD_POINTS, $failingContact->getPoints(), 'The failing contact should go on once the error is gone.');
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
