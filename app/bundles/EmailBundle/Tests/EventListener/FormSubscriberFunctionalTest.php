<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\EventListener;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\FormBundle\Tests\FormTestHelperTrait;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;

final class FormSubscriberFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;
    use FormTestHelperTrait;

    protected $useCleanupRollback = false;

    public function testEmailIsSentToUserWhenContactTrackingIsBlocked(): void
    {
        $user = $this->getService(UserRepository::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);

        $email = $this->createEmail('Form notification');
        $email->setCustomHtml('<html><body>New submission</body></html>');
        $this->em->flush();

        $form = $this->createFormViaApi($this->getPayLoad() + [
            'actions' => [
                [
                    'name'       => 'Send email to user',
                    'type'       => 'email.send.user',
                    'properties' => [
                        'useremail' => ['email' => $email->getId()],
                        'user_id'   => [$user->getId()],
                    ],
                ],
            ],
        ]);

        $this->logoutUser();
        $this->client->getCookieJar()->set(new Cookie('Blocked-Tracking', '1'));

        $crawler = $this->client->request(Request::METHOD_GET, "/form/{$form['id']}");
        $this->assertResponseIsSuccessful();

        // The sent messages are only available for the last request, so do not follow the redirect.
        $this->client->followRedirects(false);
        $this->client->submit(
            $crawler->filter('form[id=mauticform_submissiontestform]')->form(),
            ['mauticform[name]' => 'Name']
        );
        $this->assertResponseRedirects();

        $messages = self::getMailerMessages();
        $this->assertCount(1, $messages);
        $this->assertInstanceOf(MauticMessage::class, $messages[0]);
        $this->assertSame('Test Subject', $messages[0]->getSubject());
        $this->assertSame($user->getEmail(), $messages[0]->getTo()[0]->getAddress());
    }
}
