<?php

namespace Mautic\CampaignBundle\Executioner\Logger;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\RetryableException;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Entity\LeadEventLogRepository;
use Mautic\CampaignBundle\Entity\LeadRepository;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\AbstractEventAccessor;
use Mautic\CampaignBundle\Helper\ChannelExtractor;
use Mautic\CampaignBundle\Model\SummaryModel;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository as ContactRepository;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class EventLogger
{
    /**
     * @var Collection<int, LeadEventLog>
     */
    private readonly Collection $persistQueue;

    /**
     * @var Collection<int, LeadEventLog>
     */
    private readonly Collection $logs;

    /**
     * @var Lead[]
     */
    private array $contactsWithoutLog = [];

    /**
     * @var array<string, int> the contact ID of each log that is not saved because its contact is locked, by the IDs of the contact and the event and the rotation
     */
    private array $contactIdsByUnsavedLog = [];

    private array $contactRotations = [];

    private int $lastUsedCampaignIdToFetchRotation;

    public function __construct(
        private readonly IpLookupHelper $ipLookupHelper,
        private readonly ContactTracker $contactTracker,
        private readonly LeadEventLogRepository $leadEventLogRepository,
        private readonly LeadRepository $leadRepository,
        private readonly SummaryModel $summaryModel,
        private readonly CoreParametersHelper $coreParametersHelper,
        private readonly ContactRepository $contactRepository,
        #[Autowire(service: 'monolog.logger.mautic')]
        private readonly LoggerInterface $logger,
    ) {
        $this->persistQueue = new ArrayCollection();
        $this->logs         = new ArrayCollection();
    }

    public function queueToPersist(LeadEventLog $log): void
    {
        $this->persistQueue->add($log);

        if ($this->persistQueue->count() >= 20) {
            $this->persistPendingAndInsertIntoLogStack();
        }
    }

    public function persistLog(LeadEventLog $log): void
    {
        $this->leadEventLogRepository->upsert($log);
        if ($this->coreParametersHelper->get('campaign_use_summary')) {
            $this->summaryModel->updateSummary([$log]);
        }
    }

    /**
     * @param bool $isInactiveEvent
     */
    public function buildLogEntry(Event $event, ?Lead $contact = null, $isInactiveEvent = false): LeadEventLog
    {
        $log = new LeadEventLog();

        // No IP for a form submitter Mautic doesn't track
        if (!defined('MAUTIC_CAMPAIGN_SYSTEM_TRIGGERED') && !$this->ipLookupHelper->isVisitorUntracked()) {
            $log->setIpAddress($this->ipLookupHelper->getIpAddress());
        }

        $log->setEvent($event);
        $log->setCampaign($campaign = $event->getCampaign());

        if (null === $contact) {
            $contact = $this->contactTracker->getContact();
        }
        $log->setLead($contact);

        if (Event::TYPE_CONDITION === $event->getEventType()) {
            $log->setNonActionPathTaken(null);
        } elseif ($isInactiveEvent) {
            $log->setNonActionPathTaken(true);
        }

        $log->setDateTriggered(new \DateTime());
        $log->setSystemTriggered(defined('MAUTIC_CAMPAIGN_SYSTEM_TRIGGERED'));

        if (isset($this->contactRotations[$campaign->getId()][$contact->getId()]) && ($this->lastUsedCampaignIdToFetchRotation === $event->getCampaign()->getId())) {
            $log->setRotation($this->contactRotations[$campaign->getId()][$contact->getId()]['rotation']);
        } else {
            // Likely a single contact handle such as decision processing
            $rotations   = $this->leadRepository->getContactRotations([$contact->getId()], $event->getCampaign()->getId());
            $rotationVal = isset($rotations[$contact->getId()]) ? $rotations[$contact->getId()]['rotation'] : 1;
            $log->setRotation($rotationVal);
        }

        return $log;
    }

    /**
     * Persist the queue, clear the entities from memory, and reset the queue.
     *
     * @return ArrayCollection
     */
    public function persistQueuedLogs()
    {
        $this->persistPendingAndInsertIntoLogStack();

        $logs = clone $this->logs;
        $this->logs->clear();

        return $logs;
    }

    public function persistCollection(ArrayCollection $collection): self
    {
        if (!$collection->count()) {
            return $this;
        }

        foreach ($collection as $log) {
            $this->saveLogIfContactExists($log);
        }

        if ($this->coreParametersHelper->get('campaign_use_summary')) {
            $this->summaryModel->updateSummary($collection->getValues());
        }

        return $this;
    }

    public function clearCollection(ArrayCollection $collection): self
    {
        $this->leadEventLogRepository->detachEntities($collection->getValues());

        return $this;
    }

    public function extractContactsFromLogs(ArrayCollection $logs): ArrayCollection
    {
        $contacts = new ArrayCollection();

        /** @var LeadEventLog $log */
        foreach ($logs as $log) {
            $contact = $log->getLead();
            $contacts->set($contact->getId(), $contact);
        }

        return $contacts;
    }

    /**
     * @param bool $isInactiveEntry
     *
     * @return ArrayCollection
     */
    public function fetchRotationAndGenerateLogsFromContacts(Event $event, AbstractEventAccessor $config, ArrayCollection $contacts, $isInactiveEntry = false)
    {
        $this->hydrateContactRotationsForNewLogs($contacts->getKeys(), $event->getCampaign()->getId());

        return $this->generateLogsFromContacts($event, $config, $contacts, $isInactiveEntry);
    }

    /**
     * Creates and saves the logs of an event. A contact whose log cannot be saved is taken out of the given contacts.
     *
     * @param bool $isInactiveEntry
     *
     * @return ArrayCollection
     */
    public function generateLogsFromContacts(Event $event, AbstractEventAccessor $config, ArrayCollection $contacts, $isInactiveEntry)
    {
        $isDecision = Event::TYPE_DECISION === $event->getEventType();
        $campaign   = $event->getCampaign();

        // Ensure each contact has a log entry to prevent them from being picked up again prematurely
        foreach ($contacts as $contact) {
            if (isset($this->contactRotations[$campaign->getId()][$contact->getId()]) && $this->contactRotations[$campaign->getId()][$contact->getId()]['manually_removed']) {
                continue;
            }
            $log = $this->buildLogEntry($event, $contact, $isInactiveEntry);
            $log->setIsScheduled(false);
            $log->setDateTriggered(new \DateTime());
            ChannelExtractor::setChannel($log, $event, $config);

            if (!$isInactiveEntry) {
                if (Event::TYPE_CONDITION === $event->getEventType()) {
                    $log->setNonActionPathTaken(null);
                } else {
                    $log->setNonActionPathTaken(false);
                }
            }

            if ($isDecision) {
                // Do not pre-persist decision logs as they must be evaluated first
                $this->logs->add($log);
            } else {
                $this->queueToPersist($log);
            }
        }

        $logs = $this->persistQueuedLogs();
        $this->removeContactsWithoutLog($contacts);

        return $logs;
    }

    /**
     * Saves the logs of a decision, which have no row yet, and returns the saved ones. A contact whose log cannot be saved is taken out of the given contacts.
     *
     * @param ArrayCollection<int, LeadEventLog> $logs
     * @param ArrayCollection<int, Lead>         $contacts
     *
     * @return ArrayCollection<int, LeadEventLog>
     */
    public function persistDecisionLogs(ArrayCollection $logs, ArrayCollection $contacts): ArrayCollection
    {
        foreach ($logs as $log) {
            $this->queueToPersist($log);
        }

        $savedLogs = $this->persistQueuedLogs();
        $this->removeContactsWithoutLog($contacts);

        if (!$savedLogs->isEmpty() && $this->coreParametersHelper->get('campaign_use_summary')) {
            $this->summaryModel->updateSummary($savedLogs->getValues());
        }

        return $savedLogs;
    }

    /**
     * Takes the contacts whose last log could not be saved out of the given contacts, so the other events of the group do not run for them in this run. With a log of another event they would no longer be found for the event they miss.
     *
     * @param ArrayCollection<int, Lead> $contacts
     */
    public function removeContactsWithoutLog(ArrayCollection $contacts): void
    {
        foreach ($this->contactsWithoutLog as $contact) {
            $contacts->removeElement($contact);
        }

        $this->contactsWithoutLog = [];
    }

    /**
     * Returns how many contacts have a log that could not be saved since the last reset, because another process kept the row of the contact locked. The events of these logs did not run. A log that a later try saved does not count.
     */
    public function getLockedContactCount(): int
    {
        return count(array_unique($this->contactIdsByUnsavedLog));
    }

    /**
     * Checks whether the contact has a log that could not be saved since the last reset, because another process kept its row locked.
     */
    public function hasUnsavedLog(int $contactId): bool
    {
        return in_array($contactId, $this->contactIdsByUnsavedLog, true);
    }

    /**
     * Forgets the logs that could not be saved.
     */
    public function resetUnsavedLogs(): void
    {
        $this->contactIdsByUnsavedLog = [];
    }

    public function hydrateContactRotationsForNewLogs(array $contactIds, int $campaignId): void
    {
        $this->contactRotations[$campaignId]     = $this->leadRepository->getContactRotations($contactIds, $campaignId);
        $this->lastUsedCampaignIdToFetchRotation = $campaignId;
    }

    /**
     * Saves a log and returns whether it was saved. A log whose contact was deleted in the meantime is left out, any other error is thrown.
     */
    private function saveLogIfContactExists(LeadEventLog $log): bool
    {
        try {
            $this->leadEventLogRepository->upsert($log);

            return true;
        } catch (ForeignKeyConstraintViolationException $missingRowError) {
            $contactId = $log->getLead()->getId();

            if ($this->contactRepository->exists((string) $contactId)) {
                throw $missingRowError;
            }

            $this->logger->notice(sprintf('CAMPAIGN: Contact ID# %d was deleted, so its log for event ID# %d is not saved', $contactId, $log->getEvent()->getId()));

            return false;
        }
    }

    /**
     * Saves logs, adds them to the logs to be used later and returns the ones whose contact is locked by another process. A deleted contact is remembered as one without a log.
     *
     * @param Collection<int, LeadEventLog> $logs
     *
     * @return Collection<int, LeadEventLog>
     */
    private function saveLogsUnlessLocked(Collection $logs): Collection
    {
        $lockedLogs = new ArrayCollection();
        foreach ($logs as $log) {
            try {
                if ($this->saveLogIfContactExists($log)) {
                    $this->logs->set($log->getId(), $log);
                } else {
                    $this->contactsWithoutLog[] = $log->getLead();
                }
                unset($this->contactIdsByUnsavedLog[$this->getLogKey($log)]);
            } catch (RetryableException) {
                $lockedLogs->add($log);
            }
        }

        return $lockedLogs;
    }

    /**
     * Saves the queued logs. A log whose contact is locked is tried once more after the others, and left out when the contact is still locked, so the other contacts of the group get their event.
     */
    private function persistPendingAndInsertIntoLogStack(): void
    {
        if (!$this->persistQueue->count()) {
            return;
        }

        $queuedLogs = clone $this->persistQueue;
        $this->persistQueue->clear();

        try {
            $lockedLogs = $this->saveLogsUnlessLocked($queuedLogs);
            foreach ($this->saveLogsUnlessLocked($lockedLogs) as $log) {
                $contactId                                              = (int) $log->getLead()->getId();
                $this->contactsWithoutLog[]                             = $log->getLead();
                $this->contactIdsByUnsavedLog[$this->getLogKey($log)] = $contactId;
                $this->logger->error(sprintf('CAMPAIGN: The log of contact ID# %d for event ID# %d is not saved, because another process keeps the row of the contact locked', $contactId, $log->getEvent()->getId()));
            }
        } catch (\Throwable $error) {
            $this->logs->clear();
            $this->contactsWithoutLog = [];

            throw $error;
        }
    }

    private function getLogKey(LeadEventLog $log): string
    {
        return $log->getLead()->getId().'-'.$log->getEvent()->getId().'-'.$log->getRotation();
    }

    public function getSummaryModel(): SummaryModel
    {
        return $this->summaryModel;
    }
}
