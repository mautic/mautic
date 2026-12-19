<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tracker;

use Mautic\LeadBundle\Entity\Lead;

/**
 * The value a page hit or a download of a contact who turned tracking off gets in place of the tracking ID of a device.
 */
final class UntrackedTrackingId
{
    /**
     * Always the same for a contact, so that "unique" counts still count the contact once. It is made from the contact ID
     * the row holds anyway, is never sent to a browser and doesn't lead to a device.
     */
    public static function forContact(?Lead $contact, string $secret): string
    {
        if (null === $contact || !$contact->getId()) {
            return bin2hex(random_bytes(12));
        }

        return substr(hash_hmac('sha256', 'untracked-contact:'.$contact->getId(), $secret), 0, 24);
    }
}
