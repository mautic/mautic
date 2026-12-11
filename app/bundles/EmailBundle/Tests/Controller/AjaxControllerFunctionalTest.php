<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Controller;

use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Event\EmailEvent;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Entity\Redirect;
use Mautic\PageBundle\Entity\Trackable;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Email as EmailMime;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AjaxControllerFunctionalTest extends MauticMysqlTestCase
{
    #[DataProvider('provideSendToDncStatus')]
    public function testGetEmailSendToDncStatusAction(bool $sendToDnc, string $expectedTranslationKey): void
    {
        $email = $this->createEmailWithParams(
            'Email DNC Status',
            'Email DNC Subject',
            'list',
            'beefree-empty',
            'Test html'
        );
        $email->setSendToDnc($sendToDnc);
        $this->em->persist($email);
        $this->em->flush();

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax', [
            'action' => 'email:getEmailSendToDncStatus',
            'id'     => $email->getId(),
        ]);
        $this->assertResponseIsSuccessful();

        $content = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($content);
        $this->assertArrayHasKey('sendToDncStatus', $content);
        $this->assertSame($sendToDnc, $content['sendToDncStatus']);
        $this->assertSame(
            self::getContainer()->get(TranslatorInterface::class)->trans($expectedTranslationKey),
            $content['sendToDncText']
        );
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function provideSendToDncStatus(): iterable
    {
        yield 'send to dnc enabled' => [true, 'mautic.core.form.yes'];
        yield 'send to dnc disabled' => [false, 'mautic.core.form.no'];
    }

    public function testGetEmailSendToDncStatusActionWithoutIdReturnsEmptyResponse(): void
    {
        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax', ['action' => 'email:getEmailSendToDncStatus']);
        $this->assertResponseIsSuccessful();

        $content = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame([], $content);
    }

    public function testSendTestEmailAction(): void
    {
        /** @var CoreParametersHelper $parameters */
        $parameters = self::getContainer()->get(CoreParametersHelper::class);

        $this->client->request(Request::METHOD_POST, '/s/ajax?action=email:sendTestEmail');
        self::assertResponseIsSuccessful();

        $this->assertQueuedEmailCount(0, message: 'Test emails should never be queued.');
        $this->assertEmailCount(1);

        $email = KernelTestCase::getMailerMessage();
        $this->assertInstanceOf(EmailMime::class, $email);

        /** @var UserHelper $userHelper */
        $userHelper = self::getContainer()->get(UserHelper::class);
        $user       = $userHelper->getUser();

        $this->assertSame('Mautic test email', $email->getSubject());
        $this->assertSame('Hi! This is a test email from Mautic. Testing...testing...1...2...3!', $email->getTextBody());
        $this->assertCount(1, $email->getFrom());
        $this->assertSame($parameters->get('mailer_from_name'), $email->getFrom()[0]->getName());
        $this->assertSame($parameters->get('mailer_from_email'), $email->getFrom()[0]->getAddress());
        $this->assertCount(1, $email->getTo());
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame($user->getFirstName().' '.$user->getLastName(), $email->getTo()[0]->getName());
        $this->assertSame($user->getEmail(), $email->getTo()[0]->getAddress());
    }

    public function testSendTestEmailActionReturnsFailureWhenTransportThrowsUnexpectedError(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->once())
            ->method('send')
            ->willThrowException(new \RuntimeException('The provider rejected the test message.'));

        self::getContainer()->set('mailer.transport', $transport);

        $this->client->request(Request::METHOD_POST, '/s/ajax?action=email:sendTestEmail');

        self::assertResponseIsSuccessful();
        $this->assertSame([
            'success' => 0,
            'message' => 'The provider rejected the test message.',
        ], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testGetDeliveredCount(): void
    {
        $contact1 = $this->createContact('john@example.com');
        $contact2 = $this->createContact('paul@example.com');

        $this->em->flush();
        $email   = $this->createEmailWithParams(
            'Email A',
            'Email A Subject',
            'list',
            'beefree-empty',
            'Test html'
        );
        $this->em->flush();

        $this->createEmailStat($contact1, $email);
        $this->createEmailStat($contact2, $email);
        $email->setSentCount(2);
        $this->em->persist($email);
        $this->em->flush();

        $this->createDoNotContact($contact2, $email, DoNotContact::BOUNCED);
        $this->em->flush();

        $this->client->xmlHttpRequest(Request::METHOD_GET, "/s/ajax?action=email:getEmailDeliveredCount&id={$email->getId()}");
        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        $this->assertSame([
            'success'         => 1,
            'delivered'       => 1,
        ], json_decode($response->getContent(), true));
    }

    public function testGetDeliveredCountWithTranslations(): void
    {
        $contactEn1 = $this->createContact('john@example.com');
        $contactEn2 = $this->createContact('paul@example.com');
        $contactPl1 = $this->createContact('szczepan@example.com');
        $contactPl2 = $this->createContact('jadwiga@example.com');
        $this->em->flush();

        $emailEn   = $this->createEmailWithParams(
            'Email EN',
            'Email EN Subject',
            'list',
            'beefree-empty',
            'Test html EN'
        );
        $emailEn->setLanguage('en');
        $this->em->flush();

        $emailPl   = $this->createEmailWithParams(
            'Email PL',
            'Email PL Subject',
