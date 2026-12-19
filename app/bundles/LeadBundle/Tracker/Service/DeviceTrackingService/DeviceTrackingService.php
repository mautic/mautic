<?php

namespace Mautic\LeadBundle\Tracker\Service\DeviceTrackingService;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\CookieHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Helper\RandomHelper\RandomHelperInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Entity\LeadDeviceRepository;
use Mautic\LeadBundle\Helper\ContactTrackingPreferenceHelper;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RequestStack;

final class DeviceTrackingService implements DeviceTrackingServiceInterface
{
    private ?LeadDevice $trackedDevice = null;

    public function __construct(
        private readonly CookieHelper $cookieHelper,
        private readonly EntityManagerInterface $entityManager,
        private readonly LeadDeviceRepository $leadDeviceRepository,
        private readonly RandomHelperInterface $randomHelper,
        private readonly RequestStack $requestStack,
        private readonly CorePermissions $security,
        private readonly ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper,
        private readonly IpLookupHelper $ipLookupHelper,
    ) {
    }

    public function isTracked(): bool
    {
        return null !== $this->getTrackedDevice();
    }

    public function getTrackedDevice(): ?LeadDevice
    {
        if (!$this->security->isAnonymous()) {
            // Do not track Mautic users
            return null;
        }

        if ($this->trackedDevice) {
            return $this->trackedDevice;
        }

        $trackingId = $this->getTrackedIdentifier();
        if (null === $trackingId) {
            return null;
        }

        $device = $this->leadDeviceRepository->getByTrackingId($trackingId);
        if (null === $device || $this->contactTrackingPreferenceHelper->allowsActivityTracking($device->getLead())) {
            return $device;
        }

        // A tracking ID that outlived the contact's choice to turn tracking off is forgotten the first time it is used
        $device->setTrackingId(null);
        $this->entityManager->persist($device);
        $this->entityManager->flush();
        $this->clearTrackingCookies();
        // This request comes from the browser of that contact, so it creates no new contact and gets no new cookie,
        // which could be merged back into their profile later
        $this->ipLookupHelper->markVisitorAsUntracked();

        return null;
    }

    /**
     * @return LeadDevice
     */
    public function trackCurrentDevice(LeadDevice $device, bool $replaceExistingTracking = false)
    {
        $trackedDevice = $this->getTrackedDevice();
        if (null !== $trackedDevice && false === $replaceExistingTracking) {
            return $trackedDevice;
        }

        if (null !== $existingDevice = $this->leadDeviceRepository->findExistingDevice($device)) {
            $device = $existingDevice;
        }

        // The device of a contact who turned tracking off gets no tracking ID, so nothing is stored or sent that would recognise them again
        if (!$this->contactTrackingPreferenceHelper->allowsActivityTracking($device->getLead())) {
            $device->setTrackingId(null);
            $this->entityManager->persist($device);
            $this->entityManager->flush();
            $this->clearTrackingCookies();

            // Replaces a device tracked earlier in the request, so its tracking ID isn't taken for this contact's
            $this->trackedDevice = $device;

            return $device;
        }

        if (empty($device->getTrackingId())) {
            // Ensure all devices have a tracking ID (new devices will not and pre 2.13.0 devices may not)
            $device->setTrackingId($this->getUniqueTrackingIdentifier());

            $this->entityManager->persist($device);
            $this->entityManager->flush();
        }

        // Store the device in case a service uses this within the same session
        $this->trackedDevice = $device;

        $this->createTrackingCookies($device);

        return $device;
    }

    public function clearTrackingCookies(): void
    {
        // SameSite=None like when they were written, so the browser also takes the expiry from a request sent by another site
        $this->cookieHelper->deleteCookie('mautic_device_id', sameSite: Cookie::SAMESITE_NONE);
        $this->cookieHelper->deleteCookie('mtc_id', sameSite: Cookie::SAMESITE_NONE);
    }

    public function reset(): void
    {
        $this->trackedDevice = null;
    }

    private function getTrackedIdentifier(): ?string
    {
        $request = $this->requestStack->getCurrentRequest();

        if (null === $request) {
            return null;
        }

        if ($this->trackedDevice) {
            // Use the device tracked in case the cookies were just created
            return $this->trackedDevice->getTrackingId();
        }

        $deviceTrackingId = $this->cookieHelper->getCookie('mautic_device_id');
        if (null === $deviceTrackingId) {
            return $request->attributes->all()['mautic_device_id'] ?? $request->query->all()['mautic_device_id'] ?? $request->request->all()['mautic_device_id'] ?? null;
        }

        return $deviceTrackingId;
    }

    private function getUniqueTrackingIdentifier(): string
    {
        do {
            $generatedIdentifier = $this->randomHelper->generate(23);
            $device              = $this->leadDeviceRepository->getByTrackingId($generatedIdentifier);
        } while (null !== $device);

        return $generatedIdentifier;
    }

    private function createTrackingCookies(LeadDevice $device): void
    {
        // Device cookie
        $this->cookieHelper->setCookie('mautic_device_id', $device->getTrackingId(), 31_536_000, sameSite: Cookie::SAMESITE_NONE);

        // Mainly for landing pages so that JS has the same access as 3rd party tracking code
        $this->cookieHelper->setCookie('mtc_id', $device->getLead()->getId(), null, sameSite: Cookie::SAMESITE_NONE);
    }
}
