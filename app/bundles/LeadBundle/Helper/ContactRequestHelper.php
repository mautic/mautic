<?php

namespace Mautic\LeadBundle\Helper;

use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Helper\ClickthroughHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Helper\BotRatioHelper;
use Mautic\LeadBundle\DataObject\LeadManipulator;
use Mautic\LeadBundle\Deduplicate\ContactMerger;
use Mautic\LeadBundle\Deduplicate\Exception\SameContactException;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Event\ContactIdentificationEvent;
use Mautic\LeadBundle\Exception\ContactNotFoundException;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class ContactRequestHelper
{
    private ?Lead $trackedContact = null;

    private array $queryFields = [];

    private array $publiclyUpdatableFieldValues = [];

    public function __construct(
        private readonly LeadModel $leadModel,
        private readonly ContactTracker $contactTracker,
        private readonly IpLookupHelper $ipLookupHelper,
        private readonly RequestStack $requestStack,
        private readonly LoggerInterface $logger,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ContactMerger $contactMerger,
        private readonly StatRepository $statRepository,
        private readonly BotRatioHelper $botRatioHelper,
        private readonly ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper,
    ) {
    }

    /**
     * @param array<string, mixed> $queryFields
     */
    public function getContactFromQuery(array $queryFields = []): ?Lead
    {
        $request = $this->getCurrentRequest();
        if ($request && $request->cookies->get('Blocked-Tracking')) {
            return null;
        }

        $ipAddress = $this->ipLookupHelper->getIpAddress();
        if (!$ipAddress->isTrackable()) {
            return null;
        }

        $dateTime  = new \DateTime();
        $userAgent = $request ? $request->server->get('HTTP_USER_AGENT') : '';
        if (!empty($queryFields['ct'])) {
            $queryFields['ct'] = (is_array($queryFields['ct'])) ? $queryFields['ct'] : ClickthroughHelper::decodeArrayFromUrl($queryFields['ct']);
        }

        if (isset($queryFields['ct']['stat'])) {
            /** @var Stat $stat */
            $stat = $this->statRepository->findOneBy(['trackingHash' => $queryFields['ct']['stat']]);
            // Checked with the address of the request, on an entity that is never saved: the one that is saved
            // matches no scanner when addresses are anonymised
            $requestAddress = new IpAddress((string) $this->ipLookupHelper->getIpAddressFromRequest());
            if (null !== $stat && $this->botRatioHelper->isHitByBot($stat, $dateTime, $requestAddress, (string) $userAgent)) {
                return null;
            }
        }

        unset($queryFields['page_url']); // This is set now automatically by PageModel
        $this->queryFields    = $queryFields;

        try {
            $foundContact = $this->getContactFromUrl();

            if (!$this->contactTrackingPreferenceHelper->allowsActivityTracking($foundContact)) {
                // A link or a field value still tells who the contact is, so the caller can leave them alone.
                // Nothing of the request is written to their profile: no IP address, field value or tag, and the
                // visitor counts as untracked for whatever else handles the request.
                $this->ipLookupHelper->markVisitorAsUntracked();

                // What is already saved for them is still read, so a page can show in their language
                if ($foundContact->getId() && [] === $foundContact->getFields()) {
                    $foundContact = $this->leadModel->getEntity($foundContact->getId()) ?? $foundContact;
                }

                return $foundContact;
            }

            $this->trackedContact = $foundContact;
            $this->contactTracker->setTrackedContact($this->trackedContact);
        } catch (ContactNotFoundException) {
        }

        if (!$this->trackedContact) {
            $this->trackedContact = $this->contactTracker->getContact();
        }

        if (!$this->trackedContact) {
            return null;
        }

        if ($this->ipLookupHelper->isVisitorUntracked() && !$this->trackedContact->getId()) {
            // The browser of a contact who turned tracking off. The contact made up for this request is never saved,
            // so no IP address, field value or tag of the request is written to it: saving the tags would turn it
            // into a new contact after all.
            return $this->trackedContact;
        }

        $this->prepareContactFromRequest();

        return $this->trackedContact;
    }

    /**
     * @throws ContactNotFoundException
     */
    private function getContactFromUrl(): Lead
    {
        $request = $this->getCurrentRequest();

        if ($request && $request->cookies->get('Blocked-Tracking')) {
            throw new ContactNotFoundException();
        }

        // Check for a lead requested through clickthrough query parameter
        if (isset($this->queryFields['ct'])) {
            $clickthrough = (is_array($this->queryFields['ct'])) ? $this->queryFields['ct'] : ClickthroughHelper::decodeArrayFromUrl($this->queryFields['ct']);
        } elseif ($request && $clickthrough = $request->attributes->all()['ct'] ?? $request->query->all()['ct'] ?? $request->request->all()['ct'] ?? []) {
            $clickthrough = ClickthroughHelper::decodeArrayFromUrl($clickthrough);
        }

        if (!is_array($clickthrough)) {
            throw new ContactNotFoundException();
        }

        try {
            return $this->getContactFromClickthrough($clickthrough);
        } catch (ContactNotFoundException) {
        }

        if ([] !== $this->queryFields) {
            /** @var Lead $foundContact */
            [$foundContact, $this->publiclyUpdatableFieldValues] = $this->leadModel->checkForDuplicateContact(
                $this->queryFields,
                true,
                true
            );

            if ($this->trackedContact && $this->trackedContact->getId() && $foundContact->getId()) {
                try {
                    $foundContact = $this->contactMerger->merge($this->trackedContact, $foundContact);
                } catch (SameContactException) {
                }
            }

            if (null === $this->trackedContact || $foundContact->getId() !== $this->trackedContact->getId()) {
                // A contact was found by a publicly updatable field
                if (!$foundContact->isNew()) {
                    return $foundContact;
                }
            }
        }

        throw new ContactNotFoundException();
    }

    /**
     * Identify a contact through a clickthrough URL.
     *
     * @throws ContactNotFoundException
     */
    private function getContactFromClickthrough(array $clickthrough): Lead
    {
        $event = new ContactIdentificationEvent($clickthrough);
        $this->eventDispatcher->dispatch($event);

        if ($contact = $event->getIdentifiedContact()) {
            $this->logger->debug("LEAD: Contact ID# {$contact->getId()} tracked through clickthrough query by the ".$event->getIdentifier().' channel');

            // Merge tracked visitor into the clickthrough contact
            return $this->mergeWithTrackedContact($contact);
        }

        throw new ContactNotFoundException();
    }

    private function prepareContactFromRequest(): void
    {
        $ipAddress          = $this->ipLookupHelper->getIpAddress();
        $contactIpAddresses = $this->trackedContact->getIpAddresses();
        if (!$contactIpAddresses->contains($ipAddress)) {
            $this->trackedContact->addIpAddress($ipAddress);
        }

        if ([] !== $this->publiclyUpdatableFieldValues) {
            $this->leadModel->setFieldValues(
                $this->trackedContact,
                $this->publiclyUpdatableFieldValues,
                false,
                true,
                true
            );
        }

        // Assume a web request as this is likely a tracking request from DWC or tracking code
        $this->trackedContact->setManipulator(
            new LeadManipulator(
                'page',
                'hit',
                null,
                $this->queryFields['page_url'] ?? ''
            )
        );

        if (isset($this->queryFields['tags'])) {
            $this->leadModel->modifyTags($this->trackedContact, $this->queryFields['tags']);
        }
    }

    private function mergeWithTrackedContact(Lead $foundContact): Lead
    {
        if ($this->trackedContact && $this->trackedContact->getId() && $this->trackedContact->isAnonymous()) {
            try {
                return $this->contactMerger->merge($this->trackedContact, $foundContact);
            } catch (SameContactException) {
            }
        }

        return $foundContact;
    }

    private function getCurrentRequest(): ?Request
    {
        return $this->requestStack->getCurrentRequest();
    }
}
