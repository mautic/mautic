<?php

namespace Mautic\CampaignBundle\Executioner\Dispatcher;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\ExecutedBatchEvent;
use Mautic\CampaignBundle\Event\ExecutedEvent;
use Mautic\CampaignBundle\Event\FailedEvent;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\AbstractEventAccessor;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\ActionAccessor;
use Mautic\CampaignBundle\Executioner\Dispatcher\Exception\LogNotProcessedException;
use Mautic\CampaignBundle\Executioner\Dispatcher\Exception\LogPassedAndFailedException;
use Mautic\CampaignBundle\Executioner\Scheduler\EventScheduler;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class ActionDispatcher
{
    /**
     * Metadata key of a log that the next run executes without the other contacts, to find the one with the error.
     */
    private const EXECUTE_ALONE = 'executeAlone';

    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
        private EventScheduler $scheduler,
        private LegacyEventDispatcher $legacyDispatcher,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws LogNotProcessedException
     * @throws LogPassedAndFailedException
     */
    public function dispatchEvent(ActionAccessor $config, Event $event, ArrayCollection $logs, ?PendingEvent $pendingEvent = null): PendingEvent
    {
        if (!$pendingEvent) {
            $pendingEvent = new PendingEvent($config, $event, $logs);
        }

        // this if statement can be removed when legacy dispatcher is removed
        if ($customEvent = $config->getBatchEventName()) {
            $this->dispatchBatchEvent($config, $pendingEvent, $customEvent);
            $this->leaveUnprocessedLogsToNextRun($logs, $pendingEvent);

            $success = $pendingEvent->getSuccessful();
            $failed  = $pendingEvent->getFailures();

            $this->validateProcessedLogs($logs, $success, $failed);

            if ($success->count()) {
                $this->dispatchExecutedEvent($config, $event, $success);
            }

            if ($failed->count()) {
                $this->dispatchFailedEvent($config, $failed);
            }

            // Dispatch legacy ON_EVENT_EXECUTION event for BC
            $this->legacyDispatcher->dispatchExecutionEvents($config, $success, $failed);
        }

        // Execute BC eventName or callback. Or support case where the listener has been converted to batchEventName but still wants to execute
        // eventName for BC support for plugins that could be listening to it's own custom event.
        $this->legacyDispatcher->dispatchCustomEvent($config, $logs, $customEvent, $pendingEvent);
        $this->leaveUnprocessedLogsToNextRun($logs, $pendingEvent);

        return $pendingEvent;
    }

    /**
     * When a listener throws, the contacts without a result are tried again one by one, so that only the contact with the error fails.
     *
     * A database error closes the entity manager and nobody else can be executed. Then the next run executes them one by one, also when only one contact is left, because the error can belong to a contact who already has a result.
     */
    private function dispatchBatchEvent(ActionAccessor $config, PendingEvent $pendingEvent, string $eventName): void
    {
        if (!$this->hasLogToExecuteAlone($pendingEvent)) {
            try {
                $this->dispatcher->dispatch($pendingEvent, $eventName);

                return;
            } catch (\Throwable $error) {
                $this->logger->warning('CAMPAIGN: Action ID '.$pendingEvent->getEvent()->getId().' stopped before all its contacts had a result - '.$error->getMessage());
            }

            $unprocessedLogs = $this->getUnprocessedLogs($pendingEvent);
            if (1 === $unprocessedLogs->count() && $this->entityManager->isOpen()) {
                $this->failWithError($pendingEvent, $unprocessedLogs->first(), $error);

                return;
            }
        }

        foreach ($this->getUnprocessedLogs($pendingEvent) as $log) {
            if (!$this->entityManager->isOpen()) {
                $log->appendToMetadata([self::EXECUTE_ALONE => true]);

                continue;
            }

            $metadata = $log->getMetadata();
            unset($metadata[self::EXECUTE_ALONE]);
            $log->setMetadata($metadata);
            $contactEvent = new PendingEvent($config, $pendingEvent->getEvent(), new ArrayCollection([$log->getId() => $log]));

            try {
                $this->dispatcher->dispatch($contactEvent, $eventName);
            } catch (\Throwable $error) {
                if ($contactEvent->getSuccessful()->isEmpty()) {
                    $this->failWithError($contactEvent, $log, $error);
                }
            }

            foreach ($contactEvent->getSuccessful() as $logId => $successfulLog) {
                $pendingEvent->getSuccessful()->set($logId, $successfulLog);
            }

            foreach ($contactEvent->getFailures() as $logId => $failedLog) {
                $pendingEvent->getFailures()->set($logId, $failedLog);
            }
        }
    }

    private function hasLogToExecuteAlone(PendingEvent $pendingEvent): bool
    {
        return $pendingEvent->getPending()->exists(
            static fn (int|string $key, LeadEventLog $log): bool => !empty($log->getMetadata()[self::EXECUTE_ALONE])
        );
    }

    private function failWithError(PendingEvent $pendingEvent, LeadEventLog $log, \Throwable $error): void
    {
        $this->logger->error(sprintf(
            'CAMPAIGN: Error executing action ID %s for contact ID %s - %s',
            $log->getEvent()->getId(),
            $log->getLead()->getId(),
            $error->getMessage(),
        ));

        $pendingEvent->fail($log, $error->getMessage());
    }

    /**
     * Nothing more can be executed once the entity manager is closed, so the contacts without a result wait for the next run.
     */
    private function leaveUnprocessedLogsToNextRun(ArrayCollection $logs, PendingEvent $pendingEvent): void
    {
        if ($this->entityManager->isOpen()) {
            return;
        }

        $unprocessedLogs = $this->getUnprocessedLogs($pendingEvent);
        $this->scheduler->rescheduleForNextRun($unprocessedLogs);

        foreach ($unprocessedLogs as $log) {
            $logs->removeElement($log);
        }
    }

    /**
     * @return ArrayCollection<int, LeadEventLog>
     */
    private function getUnprocessedLogs(PendingEvent $pendingEvent): ArrayCollection
    {
        return $pendingEvent->getPending()->filter(
            static fn (LeadEventLog $log): bool => !$pendingEvent->getSuccessful()->contains($log) && !$pendingEvent->getFailures()->contains($log)
        );
    }

    private function dispatchExecutedEvent(AbstractEventAccessor $config, Event $event, ArrayCollection $logs): void
    {
        if (!$logs->count()) {
            return;
        }

        foreach ($logs as $log) {
            $this->dispatcher->dispatch(
                new ExecutedEvent($config, $log),
                CampaignEvents::ON_EVENT_EXECUTED
            );
        }

        $this->dispatcher->dispatch(
            new ExecutedBatchEvent($config, $event, $logs),
            CampaignEvents::ON_EVENT_EXECUTED_BATCH
        );
    }

    private function dispatchFailedEvent(AbstractEventAccessor $config, ArrayCollection $logs): void
    {
        if (!$logs->count()) {
            return;
        }

        /** @var LeadEventLog $log */
        foreach ($logs as $log) {
            $this->logger->debug(
                'CAMPAIGN: '.ucfirst($log->getEvent()->getEventType() ?? 'unknown event').' ID# '.$log->getEvent()->getId().' for contact ID# '.$log->getLead()->getId()
            );

            $this->dispatcher->dispatch(
                new FailedEvent($config, $log),
                CampaignEvents::ON_EVENT_FAILED
            );
        }

        $this->scheduler->rescheduleFailures($logs);
    }

    /**
     * @throws LogNotProcessedException
     * @throws LogPassedAndFailedException
     */
    private function validateProcessedLogs(ArrayCollection $pending, ArrayCollection $success, ArrayCollection $failed): void
    {
        foreach ($pending as $log) {
            if (!$success->contains($log) && !$failed->contains($log)) {
                throw new LogNotProcessedException($log);
            }

            if ($success->contains($log) && $failed->contains($log)) {
                throw new LogPassedAndFailedException($log);
            }
        }
    }
}
