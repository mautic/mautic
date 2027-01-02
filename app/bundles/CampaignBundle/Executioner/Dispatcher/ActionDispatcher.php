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
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class ActionDispatcher
{
    /**
     * Metadata key of a log that a later run executes without the other contacts, to find the one with the error.
     */
    private const EXECUTE_ALONE = 'executeAlone';

    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
        private EventScheduler $scheduler,
        private LegacyEventDispatcher $legacyDispatcher,
        private EntityManagerInterface $entityManager,
        private TranslatorInterface $translator,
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
            $this->leaveUnprocessedLogsToLaterRun($logs, $pendingEvent);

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
        $this->leaveUnprocessedLogsToLaterRun($logs, $pendingEvent);

        return $pendingEvent;
    }

    /**
     * When a listener throws, a later run executes the contacts without a result one by one, so that only the contact with the error fails. This run does not repeat the action, because a part of it may be done already, for example a sent text message.
     *
     * Only a contact who was executed alone fails at once, because in a group the error can belong to a contact who already has a result. After a database error that closed the entity manager, nothing can be saved, so that contact waits too.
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

            $canFailAtOnce = 1 === $pendingEvent->getPending()->count() && $this->entityManager->isOpen();
            foreach ($this->getUnprocessedLogs($pendingEvent) as $log) {
                if ($canFailAtOnce) {
                    $this->failWithError($pendingEvent, $log, $error);
                } else {
                    $log->appendToMetadata([self::EXECUTE_ALONE => true]);
                }
            }

            return;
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
            fn (int|string $key, LeadEventLog $log): bool => $this->mustBeExecutedAlone($log)
        );
    }

    private function mustBeExecutedAlone(LeadEventLog $log): bool
    {
        return !empty($log->getMetadata()[self::EXECUTE_ALONE]);
    }

    /**
     * The error can contain private details, so its message only goes to the log.
     */
    private function failWithError(PendingEvent $pendingEvent, LeadEventLog $log, \Throwable $error): void
    {
        $this->logger->error(sprintf(
            'CAMPAIGN: Error executing action ID %s for contact ID %s - %s',
            $log->getEvent()->getId(),
            $log->getLead()->getId(),
            $error->getMessage(),
        ));

        $pendingEvent->fail($log, $this->translator->trans('mautic.core.error.unexpected'));
    }

    /**
     * Once the entity manager is closed, nothing more can be executed and all the contacts without a result wait for the next run. Otherwise only those who must be executed alone wait, as long as after a failed action.
     */
    private function leaveUnprocessedLogsToLaterRun(ArrayCollection $logs, PendingEvent $pendingEvent): void
    {
        $unprocessedLogs = $this->getUnprocessedLogs($pendingEvent);

        if ($this->entityManager->isOpen()) {
            $unprocessedLogs = $unprocessedLogs->filter($this->mustBeExecutedAlone(...));
            $this->scheduler->rescheduleAfterWaitTime($unprocessedLogs);
        } else {
            $this->scheduler->rescheduleForNextRun($unprocessedLogs);
        }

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
