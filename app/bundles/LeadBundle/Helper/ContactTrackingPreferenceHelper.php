<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Helper;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\TrackingPreference;
use Mautic\LeadBundle\Entity\TrackingPreferenceRepository;
use Mautic\LeadBundle\Event\TrackingPreferenceChangeEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Reads and stores whether a contact lets Mautic record their activity on their profile.
 */
final readonly class ContactTrackingPreferenceHelper
{
    public function __construct(
        private TrackingPreferenceRepository $trackingPreferenceRepository,
        private EntityManagerInterface $entityManager,
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Only a contact who turned it off is left out, so a contact who hasn't chosen keeps the current behavior.
     */
    public function allowsActivityTracking(Lead $contact): bool
    {
        // A contact that isn't saved yet has no stored choice to look up
        if (!$contact->getId()) {
            return true;
        }

        $preference = $this->trackingPreferenceRepository->findOneByContactAndPurpose($contact, TrackingPreference::PURPOSE_ACTIVITY);

        return null === $preference || $preference->isAllowed();
    }

    public function setActivityTracking(Lead $contact, bool $allowed, ?string $source = null): void
    {
        $preference = $this->trackingPreferenceRepository->findOneByContactAndPurpose($contact, TrackingPreference::PURPOSE_ACTIVITY);

        if (null === $preference) {
            $preference = new TrackingPreference($contact, TrackingPreference::PURPOSE_ACTIVITY, $allowed, $source);
        } else {
            $preference->change($allowed, $source);
        }

        // The choice is stored first and on its own: withdrawing has to be as easy as agreeing, so nothing a listener does may
        // take it back or leave the contact with an error.
        $this->entityManager->persist($preference);
        $this->entityManager->flush();

        try {
            $this->dispatcher->dispatch(
                new TrackingPreferenceChangeEvent($contact, TrackingPreference::PURPOSE_ACTIVITY, $allowed, $source),
                TrackingPreferenceChangeEvent::TRACKING_PREFERENCE_CHANGE
            );
        } catch (\Throwable $exception) {
            // Any listener, also one of a plugin, can fail here. A tracking identifier it didn't get to is still forgotten
            // the first time it is used, see DeviceTrackingService::getTrackedDevice().
            $this->logger->error('A listener failed after a contact changed their tracking choice: '.$exception->getMessage(), [
                'contactId' => $contact->getId(),
                'exception' => $exception,
            ]);
        }
    }
}
