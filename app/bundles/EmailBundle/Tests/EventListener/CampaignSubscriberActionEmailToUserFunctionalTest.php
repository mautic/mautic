<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\EventListener;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\UserBundle\Entity\User;

final class CampaignSubscriberActionEmailToUserFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    public function testEmailWithUnsubscribeLinkIsSentToUserForContactWithoutEmailAddress(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);

        $contact = $this->createLead('Contact without email address');
        $email   = $this->createEmail('Email to user');
        $email->setCustomHtml('<a href="{unsubscribe_url}">Unsubscribe</a>');
        $this->em->flush();

        $campaign = $this->createCampaign('Campaign');
        $this->createEvent('Send email to user', $campaign, 'email.send.to.user', 'action', [
            'user_id'   => [$user->getId()],
            'useremail' => ['email' => $email->getId()],
        ]);
        $this->addContactToCampaign($contact, $campaign);
        $this->em->flush();
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        $this->assertQueuedEmailCount(1);
        $message = $this->getMailerMessage();
        $this->assertInstanceOf(MauticMessage::class, $message);
        $this->assertSame($user->getEmail(), $message->getTo()[0]->getAddress());
    }
}
