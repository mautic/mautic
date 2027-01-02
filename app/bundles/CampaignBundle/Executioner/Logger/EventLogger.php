<?php

namespace Mautic\CampaignBundle\Executioner\Logger;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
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
        $this->updateSummary([$log]);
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

        $this->updateSummary($collection->getValues());

        return $this;
    }

    /**
     * @param LeadEventLog[] $logs
     */
    public function updateSummary(array $logs): void
    {
        if ($this->coreParametersHelper->get('campaign_use_summary')) {
            $this->summaryModel->updateSummary($logs);
        }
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

        return $this->persistQueuedLogs();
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

    private function persistPendingAndInsertIntoLogStack(): void
    {
        if (!$this->persistQueue->count()) {
            return;
        }

        $queuedLogs = clone $this->persistQueue;
        $this->persistQueue->clear();

        try {
            foreach ($queuedLogs as $log) {
                if ($this->saveLogIfContactExists($log)) {
                    // Push it into the logs ArrayCollection to be used later.
                    $this->logs->set($log->getId(), $log);
                }
            }
        } catch (\Throwable $error) {
            $this->logs->clear();

            throw $error;
        }
    }

    public function getSummaryModel(): SummaryModel
    {
        return $this->summaryModel;
    }
}
