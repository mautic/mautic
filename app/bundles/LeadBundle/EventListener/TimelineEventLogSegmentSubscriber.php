<?php

namespace Mautic\LeadBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\LeadEventLogRepository;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Event\LeadTimelineEvent;
use Mautic\LeadBundle\Event\ListChangeEvent;
use Mautic\LeadBundle\LeadEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class TimelineEventLogSegmentSubscriber implements EventSubscriberInterface
{
    use TimelineEventLogTrait;

    public function __construct(
        LeadEventLogRepository $eventLogRepository,
        private UserHelper $userHelper,
        Translator $translator,
        private EntityManagerInterface $em,
    ) {
        $this->eventLogRepository = $eventLogRepository;
        $this->translator         = $translator;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LeadEvents::LEAD_LIST_CHANGE       => 'onChange',
            LeadEvents::LEAD_LIST_BATCH_CHANGE => 'onBatchChange',
            LeadEvents::TIMELINE_ON_GENERATE   => 'onTimelineGenerate',
        ];
    }

    public function onChange(ListChangeEvent $event): void
    {
        if (!$contact = $event->getLead()) {
            return;
        }

        $this->writeEntries(
            [$contact],
            $event->getList(),
            $event->wasAdded() ? 'added' : 'removed',
            $event->getDate()
        );
    }

    public function onTimelineGenerate(LeadTimelineEvent $event): void
    {
        $this->addEvents(
            $event,
            'segment_membership',
            'mautic.lead.timeline.segment_membership',
            'ri-pie-chart-line',
            'lead',
            'segment'
        );
    }

    public function onBatchChange(ListChangeEvent $event): void
    {
        if (!$contacts = $event->getLeads()) {
            return;
        }

        $action          = $event->wasAdded() ? 'added' : 'removed';
        $contactIds      = [];
        $unsavedContacts = [];

        foreach ($contacts as $contact) {
            $contactId = $this->getContactId($contact);

            if ($contactId > 0) {
                $contactIds[] = $contactId;
            } elseif ($contact instanceof Lead) {
                $unsavedContacts[] = $contact;
            }
        }

        if ([] !== $contactIds) {
            $this->eventLogRepository->insertForContacts($this->createSegmentLogEntry($event->getList(), $action, $event->getDate()), $contactIds);
        }

        if ([] !== $unsavedContacts) {
            $this->writeEntries($unsavedContacts, $event->getList(), $action, $event->getDate());
        }
    }

    /**
     * Returns the ID of a contact given as an entity, a row with an "id" key, or the ID itself.
     */
    private function getContactId(mixed $contact): int
    {
        if ($contact instanceof Lead) {
            return $contact->getId();
        }

        return (int) (is_array($contact) ? $contact['id'] : $contact);
    }

    private function writeEntries(array $contacts, LeadList $segment, string $action, ?\DateTime $date = null): void
    {
        $logs                    = [];
        $detachContactReferences = false;

        foreach ($contacts as $key => $contact) {
            if (!$contact instanceof Lead) {
                $id                      = is_array($contact) ? $contact['id'] : $contact;
                $contact                 = $this->em->getReference(Lead::class, $id);
                $contacts[$key]          = $contact;
                $detachContactReferences = true;
            }

            $logs[] = $this->createSegmentLogEntry($segment, $action, $date)->setLead($contact);
        }

        $this->eventLogRepository->saveEntities($logs);
        $this->eventLogRepository->detachEntities($logs);

        if ($detachContactReferences) {
            foreach ($contacts as $contact) {
                $this->em->detach($contact);
            }
        }
    }

    /**
     * Returns a timeline entry for a segment change by the current user, without a contact.
     */
    private function createSegmentLogEntry(LeadList $segment, string $action, ?\DateTime $date): LeadEventLog
    {
        $user = $this->userHelper->getUser();
        $log  = new LeadEventLog();
        $log->setUserId($user->getId())
            ->setUserName($user->getUserIdentifier() ?: $this->translator->trans('mautic.core.system'))
            ->setBundle('lead')
            ->setAction($action)
            ->setObject('segment')
            ->setObjectId($segment->getId())
            ->setProperties(
                [
                    'object_description' => $segment->getName(),
                ]
            );

        if ($date) {
            $log->setDateAdded($date);
        }

        return $log;
    }
}
