<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

final class EmailStatSendTokenFunctionalTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams['email_frequency_number'] = 0;

        parent::setUp();
    }

    public function testUserSendStoresEachRecipientsSendTokens(): void
    {
        $this->listenForProbeToken();
        $lead  = $this->persistLead('ada@example.com', 'Ada');
        $email = $this->persistEmail();

        $errors = $this->emailModel()->sendEmailToUser($email, [], $this->leadFields($lead), [], [], true, [
            'one@example.com',
            'two@example.com',
        ]);

        $this->assertSame([], $errors);
        $this->assertEachStatHasItsOwnProbe($this->statsFor($lead));
    }

    public function testPreSendVetoSkipsSendTokensAndTheStat(): void
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $veto = static function (EmailSendEvent $event): void {
            $event->enableFatal();
            $event->addError('vetoed');
        };
        $onSend = function (): never {
            $this->fail('EMAIL_ON_SEND ran after a fatal pre-send veto');
        };
        $dispatcher->addListener(EmailEvents::EMAIL_PRE_SEND, $veto);
        $dispatcher->addListener(EmailEvents::EMAIL_ON_SEND, $onSend);

        try {
            $lead  = $this->persistLead('veto@example.com', 'Ada');
            $email = $this->persistEmail();
            $errors = $this->emailModel()->sendEmailToUser($email, [], $this->leadFields($lead), [], [], true, [
                'one@example.com',
            ]);

            $this->assertNotSame([], $errors);
            $this->em->clear();
            $this->assertSame([], $this->em->getRepository(Stat::class)->findBy(['emailAddress' => $lead->getEmail()]));
        } finally {
            $dispatcher->removeListener(EmailEvents::EMAIL_PRE_SEND, $veto);
            $dispatcher->removeListener(EmailEvents::EMAIL_ON_SEND, $onSend);
        }
    }

    public function testSampleSendStoresTheRecipientsSendTokens(): void
    {
        $this->listenForProbeToken();
        $lead  = $this->persistLead('grace@example.com', 'Grace');
        $email = $this->persistEmail();
        $user  = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);

        $errors = $this->emailModel()->sendSampleEmailToUser($email, $user->getId(), $this->leadFields($lead), [], [], true);

        $this->assertSame([], $errors);
        $this->assertEachStatHasItsOwnProbe($this->statsFor($lead));
    }

    public function testQuickEmailStoresSendTokensOnTheStat(): void
    {
        $lead = $this->persistLead('john@doe.email', 'John');

        $this->client->request(Request::METHOD_GET, '/s/contacts/email/'.$lead->getId());
        $this->assertResponseIsSuccessful();
        $content = json_decode((string) $this->client->getResponse()->getContent());
        $crawler = new Crawler($content->newContent, $this->client->getInternalRequest()->getUri());
        $form    = $crawler->filter('form')->form();
        $form->setValues([
            'lead_quickemail[fromname]' => 'Admin',
            'lead_quickemail[from]'     => 'admin@example.com',
            'lead_quickemail[subject]'  => 'Hello {contactfield=firstname}',
            'lead_quickemail[body]'     => '<html><body><p>Hey {contactfield=firstname}</p></body></html>',
            'lead_quickemail[list]'     => 0,
        ]);
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $stats = $this->statsFor($lead);
        $this->assertCount(1, $stats);
        $this->assertSame('John', $stats[0]->getTokens()['{contactfield=firstname}'] ?? null);
    }

    private function listenForProbeToken(): void
    {
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            EmailEvents::EMAIL_ON_SEND,
            static function (EmailSendEvent $event): void {
                $event->addTokens(['{probe}' => (string) $event->getIdHash()]);
            }
        );
    }

    private function persistLead(string $email, string $firstname): Lead
    {
        $lead = new Lead();
        $lead->setEmail($email);
        $lead->setFirstname($firstname);
        $this->em->persist($lead);
        $this->em->flush();

        return $lead;
    }

    private function persistEmail(): Email
    {
        $email = new Email();
        $email->setName('Stat tokens');
        $email->setSubject('Stat tokens');
        $email->setCustomHtml('<p>Hello {contactfield=firstname}</p>');
        $email->setEmailType('template');
        $email->setIsPublished(true);
        $this->em->persist($email);
        $this->em->flush();

        return $email;
    }

    /**
     * @return array<string, string>
     */
    private function leadFields(Lead $lead): array
    {
        return [
            'id'        => (string) $lead->getId(),
            'email'     => (string) $lead->getEmail(),
            'firstname' => (string) $lead->getFirstname(),
        ];
    }

    private function emailModel(): EmailModel
    {
        $model = self::getContainer()->get(EmailModel::class);
        $this->assertInstanceOf(EmailModel::class, $model);

        return $model;
    }

    /**
     * @return list<Stat>
     */
    private function statsFor(Lead $lead): array
    {
        $this->em->clear();
        $stats = $this->em->getRepository(Stat::class)->findBy(['emailAddress' => $lead->getEmail()]);
        $this->assertNotEmpty($stats);

        return array_values($stats);
    }

    /**
     * @param list<Stat> $stats
     */
    private function assertEachStatHasItsOwnProbe(array $stats): void
    {
        $hashes = [];
        foreach ($stats as $stat) {
            $hash = $stat->getTrackingHash();
            $this->assertIsString($hash);
            $this->assertNotSame('', $hash);
            $this->assertSame($hash, $stat->getTokens()['{probe}'] ?? null);
            $hashes[] = $hash;
        }

        $this->assertSame($hashes, array_values(array_unique($hashes)));
    }
}
