<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\EventListener;

use Mautic\LeadBundle\Entity\TrackingPreference;
use Mautic\LeadBundle\Event\LeadMergeEvent;
use Mautic\LeadBundle\Event\LeadPostMergeEvent;
use Mautic\LeadBundle\Event\TrackingPreferenceChangeEvent;
use Mautic\LeadBundle\Helper\ContactTrackingPreferenceHelper;
use Mautic\LeadBundle\Tracker\TrackingIdentifierRevoker;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class TrackingPreferenceSubscriber
{
    public function __construct(
        private ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper,
        private TrackingIdentifierRevoker $trackingIdentifierRevoker,
    ) {
    }

    /**
     * The merged contact keeps a choice to turn tracking off from either contact, before the other one is deleted
     * along with its choices. The devices it took over are no longer recognised either.
     */
    #[AsEventListener(
        event: LeadPostMergeEvent::class,
        priority: -10
    )]
    public function onLeadPostMerge(LeadMergeEvent $event): void
    {
        $winner = $event->getVictor();
        $loser  = $event->getLoser();

        if (!$this->contactTrackingPreferenceHelper->allowsActivityTracking($loser)
            && $this->contactTrackingPreferenceHelper->allowsActivityTracking($winner)) {
            $this->contactTrackingPreferenceHelper->setActivityTracking($winner, false, TrackingPreference::SOURCE_CONTACT_MERGE);

            return;
        }

        if (!$this->contactTrackingPreferenceHelper->allowsActivityTracking($winner)) {
            $this->trackingIdentifierRevoker->revokeContact($winner);
        }
    }

    /**
     * A contact who turns tracking off isn't recognised again through the cookies or devices tracked until now.
     */
    #[AsEventListener(event: TrackingPreferenceChangeEvent::class)]
    public function onTrackingPreferenceChange(TrackingPreferenceChangeEvent $event): void
    {
        if (TrackingPreference::PURPOSE_ACTIVITY !== $event->getPurpose() || $event->isAllowed()) {
            return;
        }

        $this->trackingIdentifierRevoker->revokeContact($event->getContact());
    }
}
