<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Executioner;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Exception\NotNullConstraintViolationException;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\Lead as CampaignMember;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CampaignBundle\EventCollector\EventCollector;
use Mautic\CampaignBundle\Executioner\EventExecutioner;
use Mautic\CampaignBundle\Executioner\ScheduledExecutioner;
use Mautic\CoreBundle\Helper\Serializer;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\LeadEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class FailingActionFunctionalTest extends MauticMysqlTestCase
{
    private const ONE_BY_ONE = ['lead.changepoints', LeadEvents::ON_CAMPAIGN_TRIGGER_ACTION];

    private const IN_A_GROUP = ['lead.updatelead', LeadEvents::ON_CAMPAIGN_BATCH_ACTION];

    private const STEP_OF_FAILING_CONTACT = 'retried later: An unexpected error occurred. The details are in the server log.';

    /**
     * @var array<string, int>
     */
    private array $contactIds = [];

    /**
     * @var array<string, int>
     */
    private array $numberOfCalls = ['before' => 0, 'failing' => 0, 'after' => 0];

    private Campaign $campaign;

    private Event $action;

    private Event $nextAction;

    protected function setUp(): void
    {
        $this->useCleanupRollback = !str_contains((string) $this->dataName(), 'failed query');
        if ('testLastContactIsExecutedInALaterRunWithoutRetries' === $this->name()) {
            $this->configParams['campaign_time_wait_on_event_false'] = 'null';
        }

        parent::setUp();
    }

    /**
     * @return iterable<string, array{\Throwable, bool}>
     */
    public static function provideErrors(): iterable
    {
        yield 'exception' => [new \RuntimeException('Made up'), true];
        yield 'PHP error, without delay' => [new \TypeError('Made up'), false];
    }

    #[DataProvider('provideErrors')]
    public function testErrorFailsOnlyItsContact(\Throwable $error, bool $isScheduled): void
    {
        [$type, $eventName] = self::ONE_BY_ONE;
        $this->createCampaignWithContacts($type, $isScheduled);
        $this->failForOneContact($eventName, $error, false, false);

        $this->runCampaign();

        $this->assertSame([
            'before'  => 'done, next action done',
            'failing' => self::STEP_OF_FAILING_CONTACT,
            'after'   => 'done, next action done',
        ], $this->getSteps());
        $this->assertSame(['before' => 1, 'failing' => 1, 'after' => 1], $this->numberOfCalls);
    }

    /**
     * @return iterable<string, array{\Throwable, bool, bool}>
     */
    public static function provideErrorsInAGroup(): iterable
    {
        foreach (self::provideErrors() as $variant => [$error, $isScheduled]) {
            yield $variant => [$error, $isScheduled, false];
            yield $variant.', in a group that passes at the end' => [$error, $isScheduled, true];
        }
    }

    /**
     * A part of the action may be done already for the contacts without a result, so the run that found the error does not repeat it, and neither does the next one.
     */
    #[DataProvider('provideErrorsInAGroup')]
    public function testErrorInAGroupFailsOnlyItsContactInALaterRun(\Throwable $error, bool $isScheduled, bool $isPassedAtTheEnd): void
    {
        [$type, $eventName] = self::IN_A_GROUP;
        $this->createCampaignWithContacts($type, $isScheduled);
        $this->failForOneContact($eventName, $error, false, $isPassedAtTheEnd);

        for ($runNumber = 1; $runNumber <= 2; ++$runNumber) {
            $this->runCampaign();

            $this->assertSame([
                'before'  => $isPassedAtTheEnd ? 'waits' : 'done, next action done',
                'failing' => 'waits',
                'after'   => 'waits',
            ], $this->getSteps());
            $this->assertSame(['before' => 1, 'failing' => 1, 'after' => 0], $this->numberOfCalls);
        }

        $this->endWaitTime();
        $this->runCampaign();

        $this->assertSame([
            'before'  => 'done, next action done',
            'failing' => self::STEP_OF_FAILING_CONTACT,
            'after'   => 'done, next action done',
        ], $this->getSteps());
        $this->assertSame(['before' => $isPassedAtTheEnd ? 2 : 1, 'failing' => 2, 'after' => 1], $this->numberOfCalls);
    }

    /**
     * The action did not run for the last contact, because the error came after the results of the others. A later run executes it, also when failed actions are not tried again.
     */
    public function testLastContactIsExecutedInALaterRunWithoutRetries(): void
    {
        [$type, $eventName] = self::IN_A_GROUP;
        $this->createCampaignWithContacts($type, false);
        self::getContainer()->get(EventDispatcherInterface::class)->addListener($eventName, function (PendingEvent $event): void {
            if ($event->getEvent()->getId() !== $this->action->getId()) {
                return;
            }

            foreach ($event->getPending() as $log) {
                $name = $log->getLead()->getFirstname();
                if ('after' === $name && 1 < $event->getPending()->count()) {
                    throw new \RuntimeException('Made up');
                }

                ++$this->numberOfCalls[$name];
                $event->pass($log);
            }

            $event->stopPropagation();
        }, 9999);

        $this->runCampaign();

        $this->assertSame([
            'before'  => 'done, next action done',
            'failing' => 'done, next action done',
            'after'   => 'waits',
        ], $this->getSteps());

        $this->endWaitTime();
        $this->runCampaign();

        $this->assertSame(array_fill_keys(['before', 'failing', 'after'], 'done, next action done'), $this->getSteps());
        $this->assertSame(['before' => 1, 'failing' => 1, 'after' => 1], $this->numberOfCalls);
    }

    /**
     * @return iterable<string, array{array{string, string}, bool, bool, array<int, array<string, string>>, array<string, int>}>
     */
    public static function provideActionTypes(): iterable
    {
        $failingIsFound = ['before' => 'done, next action due', 'failing' => self::STEP_OF_FAILING_CONTACT, 'after' => 'due'];
        $groupIsLeft    = ['before' => 'due', 'failing' => 'due', 'after' => 'due'];
        $restIsLeft     = ['before' => 'done, next action due', 'failing' => 'due', 'after' => 'due'];

        foreach (['' => true, ', without delay' => false, ', failed query' => true] as $variant => $isScheduled) {
            yield 'one by one'.$variant => [self::ONE_BY_ONE, $isScheduled, false, [$failingIsFound], ['before' => 1, 'failing' => 1, 'after' => 1]];
            yield 'in a group'.$variant => [self::IN_A_GROUP, $isScheduled, false, [$restIsLeft, $failingIsFound], ['before' => 1, 'failing' => 2, 'after' => 1]];
            yield 'in a group that passes at the end'.$variant => [self::IN_A_GROUP, $isScheduled, true, [$groupIsLeft, $failingIsFound], ['before' => 2, 'failing' => 2, 'after' => 1]];
        }
    }

    /**
     * @param array{string, string}             $actionType
     * @param array<int, array<string, string>> $stepsAfterStoppedRuns
     * @param array<string, int>                $expectedNumberOfCalls
     */
    #[DataProvider('provideActionTypes')]
    public function testNextRunGoesOnAfterErrorThatClosesEntityManager(array $actionType, bool $isScheduled, bool $isPassedAtTheEnd, array $stepsAfterStoppedRuns, array $expectedNumberOfCalls): void
    {
        [$type, $eventName] = $actionType;
        $this->createCampaignWithContacts($type, $isScheduled);
        $this->failForOneContact($eventName, new \RuntimeException('Made up'), true, $isPassedAtTheEnd);

        foreach ($stepsAfterStoppedRuns as $expectedSteps) {
            try {
                $this->runCampaign();
                $this->fail('The run must stop.');
            } catch (EntityManagerClosed) {
            }

            $this->assertSame($expectedSteps, $this->getSteps());
            self::getContainer()->get(ManagerRegistry::class)->resetManager();
        }

        $this->runCampaign();

        $this->assertSame([
            'before'  => 'done, next action done',
            'failing' => self::STEP_OF_FAILING_CONTACT,
            'after'   => 'done, next action done',
        ], $this->getSteps());
        $this->assertSame($expectedNumberOfCalls, $this->numberOfCalls);
    }

    public function testRunOfOneContactStopsAfterErrorThatClosesEntityManager(): void
    {
        $this->createCampaignWithContacts('lead.changepoints', false);
        $this->failForOneContact(LeadEvents::ON_CAMPAIGN_TRIGGER_ACTION, new \RuntimeException('Made up'), true, false);
        $this->em->clear();

        try {
            $this->testSymfonyCommand('mautic:campaigns:trigger', [
                '--campaign-id' => $this->campaign->getId(),
                '--contact-id'  => $this->contactIds['failing'],
            ]);
            $this->fail('The run must stop.');
        } catch (EntityManagerClosed) {
        }

        $this->assertSame(['before' => 0, 'failing' => 1, 'after' => 0], $this->numberOfCalls);
    }

    public function testRunOfChosenLogsStopsAfterErrorThatClosesEntityManager(): void
    {
        $this->createCampaignWithContacts('lead.changepoints', true);
        $this->failForOneContact(LeadEvents::ON_CAMPAIGN_TRIGGER_ACTION, new \RuntimeException('Made up'), true, false);
        $logs   = $this->em->getRepository(LeadEventLog::class)->findBy(['campaign' => $this->campaign->getId()]);
        $logIds = array_map(static fn (LeadEventLog $log): int => $log->getId(), $logs);

        try {
            $this->testSymfonyCommand('mautic:campaigns:execute', ['--scheduled-log-ids' => implode(',', $logIds)]);
            $this->fail('The run must stop.');
        } catch (EntityManagerClosed) {
        }

        $this->assertSame(['before' => 1, 'failing' => 1, 'after' => 0], $this->numberOfCalls);
    }

    /**
     * A third worker could run the action again if this one unlocked it.
     */
    public function testActionOfAnotherWorkerStaysLockedWhenEntityManagerIsClosed(): void
    {
        $this->createCampaignWithContacts('lead.changepoints', true);
        $this->connection->executeStatement(
            'UPDATE '.$this->em->getClassMetadata(LeadEventLog::class)->getTableName().' SET version = 2 WHERE event_id = ? AND lead_id = ?',
            [$this->action->getId(), $this->contactIds['failing']]
        );

        $this->executeActionWithClosedEntityManager();

        $this->assertSame(['before' => 'due', 'failing' => 'locked', 'after' => 'due'], $this->getSteps());
    }

    /**
     * The next run skips locked actions, so an error of a listener must not keep them locked.
     */
    public function testActionsAreUnlockedBeforeListenersAreNotified(): void
    {
        $this->createCampaignWithContacts('lead.changepoints', true);
        $error = new \RuntimeException('Made up');
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(CampaignEvents::ON_EVENT_SCHEDULED_BATCH, static fn () => throw $error);

        try {
            $this->executeActionWithClosedEntityManager();
            $this->fail('The error of the listener is hidden.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($error, $exception);
        }

        $this->assertSame(['before' => 'due', 'failing' => 'due', 'after' => 'due'], $this->getSteps());
    }

    /**
     * Executes the action for all its contacts, after an earlier error closed the entity manager.
     */
    private function executeActionWithClosedEntityManager(): void
    {
        $logs = $this->em->getRepository(LeadEventLog::class)->findBy(['event' => $this->action->getId()]);
        self::getContainer()->get(EventCollector::class)->getEventConfig($this->action);
        $this->em->close();

        self::getContainer()->get(EventExecutioner::class)->executeLogs($this->action, new ArrayCollection($logs));
    }

    private function createCampaignWithContacts(string $actionType, bool $isScheduled): void
    {
        $this->campaign = new Campaign();
        $this->campaign->setName('Failing action');
        $this->campaign->setIsPublished(true);
        $this->em->persist($this->campaign);

        $this->action     = $this->createAction($actionType, ['points' => 10]);
        $this->nextAction = $this->createAction('lead.changetags', ['add_tags' => ['next'], 'remove_tags' => []]);
        $this->nextAction->setParent($this->action);

        foreach (array_keys($this->numberOfCalls) as $name) {
            $contact = new Lead();
            $contact->setFirstname($name);
            $this->em->persist($contact);

            $member = new CampaignMember();
            $member->setCampaign($this->campaign);
            $member->setLead($contact);
            $member->setDateAdded(new \DateTime('-1 day'));
            $this->em->persist($member);

            if ($isScheduled) {
                $log = new LeadEventLog();
                $log->setCampaign($this->campaign);
                $log->setEvent($this->action);
                $log->setLead($contact);
                $log->setRotation(1);
                $log->setDateTriggered(new \DateTime('-1 day'));
                $log->setTriggerDate(new \DateTime('-1 hour'));
                $this->em->persist($log);
            }

            $this->em->flush();
            $this->contactIds[$name] = $contact->getId();
        }
    }

    /**
     * @param mixed[] $properties
     */
    private function createAction(string $type, array $properties): Event
    {
        $action = new Event();
        $action->setCampaign($this->campaign);
        $action->setName($type);
        $action->setType($type);
        $action->setEventType(Event::TYPE_ACTION);
        $action->setTriggerMode(Event::TRIGGER_MODE_IMMEDIATE);
        $action->setProperties($properties);
        $this->em->persist($action);

        return $action;
    }

    private function failForOneContact(string $eventName, \Throwable $error, bool $closeEntityManager, bool $isPassedAtTheEnd): void
    {
        self::getContainer()->get(EventDispatcherInterface::class)->addListener($eventName, function (object $event) use ($error, $closeEntityManager, $isPassedAtTheEnd): void {
            $logs = $event instanceof PendingEvent ? $event->getPending() : [$event->getLogEntry()];
            foreach ($logs as $log) {
                if ($log->getEvent()->getId() !== $this->action->getId()) {
                    return;
                }

                $name = $log->getLead()->getFirstname();
                ++$this->numberOfCalls[$name];
                if ('failing' === $name) {
                    if ($closeEntityManager) {
                        $this->closeEntityManager();
                    }

                    throw $error;
                }

                if ($event instanceof PendingEvent && !$isPassedAtTheEnd) {
                    $event->pass($log);
                }
            }

            if ($event instanceof PendingEvent) {
                $event->passRemaining();
                $event->stopPropagation();
            }
        }, 9999);
    }

    /**
     * A query can only fail for real without the transaction that the tests use for the cleanup.
     */
    private function closeEntityManager(): void
    {
        if ($this->useCleanupRollback) {
            $this->em->close();

            return;
        }

        try {
            $this->em->persist(new Tag());
            $this->em->flush();
        } catch (NotNullConstraintViolationException) {
        }
    }

    private function runCampaign(): void
    {
        $this->em->clear();
        self::getContainer()->get(ScheduledExecutioner::class)->reset();
        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $this->campaign->getId()]);
    }

    private function endWaitTime(): void
    {
        $this->connection->executeStatement(
            'UPDATE '.$this->em->getClassMetadata(LeadEventLog::class)->getTableName().' SET trigger_date = ? WHERE is_scheduled = 1',
            ['2020-01-01 00:00:00']
        );
    }

    /**
     * @return array<string, string>
     */
    private function getSteps(): array
    {
        return array_map(function (int $contactId): string {
            $step     = $this->getStep($contactId, $this->action->getId());
            $nextStep = $this->getStep($contactId, $this->nextAction->getId());

            return $nextStep ? $step.', next action '.$nextStep : (string) $step;
        }, $this->contactIds);
    }

    private function getStep(int $contactId, int $actionId): ?string
    {
        $row = $this->connection->fetchAssociative(
            'SELECT version, is_scheduled, metadata, trigger_date > UTC_TIMESTAMP() AS is_later FROM '.$this->em->getClassMetadata(LeadEventLog::class)->getTableName().' WHERE event_id = ? AND lead_id = ?',
            [$actionId, $contactId]
        );
        $reason = $row ? Serializer::decode($row['metadata'])['reason'] ?? null : null;

        return match (true) {
            false === $row              => null,
            !$row['is_scheduled']       => 'done',
            1 !== (int) $row['version'] => 'locked',
            !$row['is_later']           => 'due',
            null === $reason            => 'waits',
            default                     => 'retried later: '.$reason,
        };
    }
}
