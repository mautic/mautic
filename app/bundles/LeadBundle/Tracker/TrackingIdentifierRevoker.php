<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tracker;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\CookieHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Entity\LeadDeviceRepository;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Takes back the identifiers that let Mautic recognise a contact again once they turned tracking off.
 */
final readonly class TrackingIdentifierRevoker
{
    private const array COOKIES = ['mautic_device_id', 'mtc_id', 'mautic_referer_id', 'mautic_session_id'];

    public function __construct(
        private CookieHelper $cookieHelper,
        private LeadDeviceRepository $leadDeviceRepository,
        private EntityManagerInterface $entityManager,
        private DeviceTracker $deviceTracker,
    ) {
    }

    /**
     * Every device of the contact is forgotten, for a contact who turned tracking off.
     */
    public function revokeContact(Lead $contact): void
    {
        $this->revokeDevices($this->leadDeviceRepository->findBy(['lead' => $contact]));
    }

    /**
     * Only the devices with these tracking IDs are forgotten, for a browser whose visitor withdrew consent.
     * Other devices of the same contact stay as they are.
     *
     * @param string[] $trackingIds
     */
    public function revokeTrackingIds(array $trackingIds): void
    {
        $this->revokeDevices($this->leadDeviceRepository->findByTrackingIds($trackingIds));
    }

    /**
     * @param LeadDevice[] $devices
     */
    private function revokeDevices(array $devices): void
    {
        // Without its tracking ID, Mautic stops recognising a browser that kept the device ID in a cookie or in localStorage
        foreach ($devices as $device) {
            if (null !== $device->getTrackingId()) {
                $device->setTrackingId(null);
                $this->entityManager->persist($device);
            }
        }

        $this->entityManager->flush();
        $this->deviceTracker->reset();
        $this->expireCookies();
    }

    private function expireCookies(): void
    {
        $names = self::COOKIES;

        // Contacts tracked before 2.13.0 also have a cookie named after their session ID that holds the contact ID.
        // Mautic made that ID from letters and digits only, so no other value gets to name a cookie to expire.
        $sessionId = $this->cookieHelper->getCookie('mautic_session_id');
        if (is_string($sessionId) && 1 === preg_match('/^[A-Za-z0-9]{1,64}$/', $sessionId)) {
            $names[] = $sessionId;
        }

        foreach ($names as $name) {
            // SameSite=None like when they were written, so the browser also takes the expiry from a request sent by another site
            $this->cookieHelper->deleteCookie($name, sameSite: Cookie::SAMESITE_NONE);
        }
    }
}
