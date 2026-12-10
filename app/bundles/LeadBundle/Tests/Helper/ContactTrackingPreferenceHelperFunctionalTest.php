<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Helper;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\TrackingPreference;
use Mautic\LeadBundle\Event\TrackingPreferenceChangeEvent;
use Mautic\LeadBundle\Helper\ContactTrackingPreferenceHelper;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class ContactTrackingPreferenceHelperFunctionalTest extends MauticMysqlTestCase
{
    // The test needs a real rollback of the helper's own transaction
    protected $useCleanupRollback = false;

    /**
     * Withdrawing has to be as easy as agreeing: a listener that fails, such as one of a plugin, must not take the choice
     * back or leave the contact with an error. A tracking identifier it didn't get to is forgotten when it is next used.
     */
    public function testChoiceIsStoredWhenAListenerFails(): void
    {
        $contact = new Lead();
        $contact->setEmail('contact@example.com');
        $this->em->persist($contact);
        $this->em->flush();

        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            TrackingPreferenceChangeEvent::TRACKING_PREFERENCE_CHANGE,
            static fn () => throw new \RuntimeException('Listener failed'),
            10
        );

        $helper = self::getContainer()->get(ContactTrackingPreferenceHelper::class);
        $helper->setActivityTracking($contact, false, TrackingPreference::SOURCE_PREFERENCE_CENTRE);

        $this->assertSame(
            1,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.TrackingPreference::TABLE_NAME.' WHERE lead_id = ? AND allowed = 0', [$contact->getId()]),
            'The choice is stored although a listener failed.'
        );
        $this->assertTrue($this->em->isOpen(), 'The rest of the request can still save what the contact changed.');
        $this->assertFalse($helper->allowsActivityTracking($contact));
    }
}
