<?php

namespace Mautic\CampaignBundle\Executioner\Event;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\AbstractEventAccessor;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\ConditionAccessor;
use Mautic\CampaignBundle\Executioner\Dispatcher\ConditionDispatcher;
use Mautic\CampaignBundle\Executioner\Exception\CannotProcessEventException;
use Mautic\CampaignBundle\Executioner\Exception\ConditionFailedException;
use Mautic\CampaignBundle\Executioner\Logger\EventLogger;
use Mautic\CampaignBundle\Executioner\Result\EvaluatedContacts;
use Mautic\CampaignBundle\Executioner\Scheduler\EventScheduler;
use Mautic\CoreBundle\Service\OptimisticLockServiceInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class ConditionExecutioner implements EventInterface
{
    public const TYPE = 'condition';

    public function __construct(
        private readonly ConditionDispatcher $dispatcher,
        private readonly OptimisticLockServiceInterface $optimisticLockService,
        #[Autowire(service: 'monolog.logger.mautic')]
        private readonly LoggerInterface $logger,
        private readonly EventScheduler $scheduler,
        private readonly EventLogger $eventLogger,
    ) {
    }

    /**
     * An error for one contact does not stop the others. That contact takes no path, and its condition is evaluated again later, like a failed action.
     *
     * @throws CannotProcessEventException
     */
    public function execute(AbstractEventAccessor $config, ArrayCollection $logs): EvaluatedContacts
    {
        \assert($config instanceof ConditionAccessor);
        $evaluatedContacts = new EvaluatedContacts();
        $failedLogs        = new ArrayCollection();

        /** @var LeadEventLog $log */
        foreach ($logs as $log) {
            if (Event::TYPE_CONDITION !== $log->getEvent()->getEventType()) {
                throw new CannotProcessEventException('Cannot process event ID '.$log->getEvent()->getId().' as a condition.');
            }

            // Acquire optimistic lock only on pre-existing logs (those that already have an ID).
            // A log with version=1 and an ID was inserted during a previous execution that was
            // killed mid-flight — acquiring the lock (version → 2) prevents the stuck-jobs command
            // from treating it as completed.
            // Newly generated logs (no ID yet) are fresh executions and do not need locking.
            if (!$this->optimisticLockService->acquireLock($log)) {
                $this->logger->error(sprintf(
                    'Campaign condition event log ID "%s" was skipped as it had been executed already.',
                    $log->getId(),
                ));
                continue;
            }

            try {
                /** @var ConditionAccessor $config */
                $this->dispatchEvent($config, $log);
                $log->setNonActionPathTaken(false);
                $evaluatedContacts->pass($log->getLead());
            } catch (ConditionFailedException) {
                $evaluatedContacts->fail($log->getLead());
                $log->setNonActionPathTaken(true);
            } catch (\Throwable $error) {
                $this->logger->error(sprintf(
                    'CAMPAIGN: Error evaluating condition ID %s for contact ID %s - %s',
                    $log->getEvent()->getId(),
                    $log->getLead()->getId(),
                    $error->getMessage(),
                ));
                $failedLogs->set($log->getId(), $log);
                continue;
            }

            // Unschedule the condition and update date triggered timestamp
            $log->setDateTriggered(new \DateTime());
        }

        $this->scheduleRetries($logs, $failedLogs);

        return $evaluatedContacts;
    }

    /**
     * Another worker can finish a retry as soon as its log is unlocked, and nothing may save the old log after that. So the failed logs leave the batch, and the entity manager no longer knows them.
     */
    private function scheduleRetries(ArrayCollection $logs, ArrayCollection $failedLogs): void
    {
        foreach ($failedLogs as $failedLog) {
            $logs->removeElement($failedLog);
        }

        $this->eventLogger->clearCollection($failedLogs);
        $this->scheduler->rescheduleFailures($failedLogs);
    }

    /**
     * @throws ConditionFailedException
     */
    private function dispatchEvent(ConditionAccessor $config, LeadEventLog $log): void
    {
        $conditionEvent = $this->dispatcher->dispatchEvent($config, $log);

        if (!$conditionEvent->wasConditionSatisfied()) {
            throw new ConditionFailedException('evaluation failed');
        }
    }
}
