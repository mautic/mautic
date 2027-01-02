<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

final class QuickEmailTemplatePersistenceTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams['email_frequency_number']               = 0;
        $this->configParams['messenger_retry_strategy_max_retries'] = 0;
        $this->configParams['messenger_retry_strategy_delay']       = 0;

        if ('testFailedQuickEmailLeavesTheTemplateUnchanged' === $this->name()) {
            $this->configParams['messenger_dsn_email'] = 'sync://';
            $this->configParams['mailer_dsn']          = 'smtp://127.0.0.1:1?timeout=1';
        }

        parent::setUp();
    }

    public function testSuccessfulQuickEmailLeavesTheTemplateUnchanged(): void
    {
        $lead     = $this->persistLead();
        $template = $this->persistTemplate();
        $this->persistDnc($lead);

        $seenEmail  = null;
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $listener = static function (EmailSendEvent $event) use (&$seenEmail): void {
            $seenEmail = $event->getEmail();
        };
        $dispatcher->addListener(EmailEvents::EMAIL_ON_SEND, $listener);

        try {
            $this->submitQuickEmail($lead, $template, 'admin@example.com');
        } finally {
            $dispatcher->removeListener(EmailEvents::EMAIL_ON_SEND, $listener);
        }
        $this->assertResponseIsSuccessful();
        $this->assertInstanceOf(Email::class, $seenEmail);
        $this->assertSame('template', $seenEmail->getEmailType());
        $this->assertSame(3, $seenEmail->getRevision());
        $this->assertSame(20, $seenEmail->getSentCount());
        $this->assertSame(4, $seenEmail->getReadCount());

        $stored = $this->reloadTemplate($template);
        $this->assertTemplateUnchanged($stored);
        $this->assertSame(3, $stored->getRevision());
        $this->assertSame(20, $stored->getSentCount());
        $this->assertSame(4, $stored->getReadCount());
        $stat = $this->em->getRepository(Stat::class)->findOneBy(['emailAddress' => $lead->getEmail()]);
        $this->assertInstanceOf(Stat::class, $stat);
        $this->assertSame($stored->getId(), $stat->getEmail()?->getId());

        $messages = self::getMailerMessages();
        $this->assertCount(1, $messages);
        $raw = $messages[0]->toString();
        $this->assertStringContainsString('Hey John', $raw);
        $this->assertStringContainsString('Saved preheader', $raw);
        $this->assertStringNotContainsString('Saved body', $raw);
        $this->assertStringNotContainsString('List-Unsubscribe', $raw);

        $model = self::getContainer()->get(EmailModel::class);
        $this->assertInstanceOf(EmailModel::class, $model);
        $result = $model->sendEmail($stored, [[
            'id'        => $lead->getId(),
            'email'     => $lead->getEmail(),
            'firstname' => 'John',
            'lastname'  => 'Doe',
        ]], ['ignoreDNC' => $stored->getSendToDnc()]);

        $this->assertSame([], $result);
        $this->assertCount(1, self::getMailerMessages());
        $this->assertTemplateUnchanged($this->reloadTemplate($template));
    }

    public function testQuickEmailSendListenerSeesPublishedTemplateMetadataWhenTemplateIsFlushed(): void
    {
        $lead     = $this->persistLead();
        $template = $this->persistTemplate();
        $dateAdded = $template->getDateAdded();
        $this->assertInstanceOf(\DateTimeInterface::class, $dateAdded);

        $seenEmail = null;
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $listener = function (EmailSendEvent $event) use (&$seenEmail): void {
            $seenEmail = $event->getEmail();
            $templateId = $seenEmail?->getId();
            if (null === $templateId) {
                return;
            }

            $stored = $this->em->find(Email::class, $templateId);
            if ($stored instanceof Email) {
                $this->em->persist($stored);
                $this->em->flush();
            }
        };
        $dispatcher->addListener(EmailEvents::EMAIL_ON_SEND, $listener);

        try {
            $this->submitQuickEmail($lead, $template, 'admin@example.com');
        } finally {
            $dispatcher->removeListener(EmailEvents::EMAIL_ON_SEND, $listener);
        }

        $this->assertResponseIsSuccessful();
        $this->assertInstanceOf(Email::class, $seenEmail);
        $this->assertTrue($seenEmail->isPublished());
        $this->assertInstanceOf(\DateTimeInterface::class, $seenEmail->getDateAdded());
        $this->assertSame($dateAdded->getTimestamp(), $seenEmail->getDateAdded()->getTimestamp());

        $stored = $this->reloadTemplate($template);
        $this->assertTemplateUnchanged($stored);
        $this->assertTrue($stored->isPublished());
        $this->assertInstanceOf(\DateTimeInterface::class, $stored->getDateAdded());
    }

    public function testFailedQuickEmailLeavesTheTemplateUnchanged(): void
    {
        $lead     = $this->persistLead();
        $template = $this->persistTemplate();

        $this->submitQuickEmail($lead, $template, 'admin@example.com');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Failed to send', (string) $this->client->getResponse()->getContent());

        $stored = $this->reloadTemplate($template);
        $this->assertTemplateUnchanged($stored);
        $this->assertSame(3, $stored->getRevision());
        $this->assertSame(20, $stored->getSentCount());
        $this->assertSame(4, $stored->getReadCount());
        $this->assertSame(0, $this->em->getRepository(Stat::class)->count(['emailAddress' => $lead->getEmail()]));
    }

    private function submitQuickEmail(Lead $lead, Email $template, string $from): void
    {
        $this->client->request(Request::METHOD_GET, '/s/contacts/email/'.$lead->getId());
        $this->assertResponseIsSuccessful();
        $content = json_decode((string) $this->client->getResponse()->getContent());
        $crawler = new Crawler($content->newContent, $this->client->getInternalRequest()->getUri());
        $form    = $crawler->filter('form')->form();
        $form->setValues([
            'lead_quickemail[fromname]'       => 'Admin',
            'lead_quickemail[from]'           => $from,
            'lead_quickemail[replyToAddress]' => 'oneoff-reply@example.com',
            'lead_quickemail[subject]'        => 'Hello {contactfield=firstname}',
            'lead_quickemail[body]'           => '<html><body><p>Hey {contactfield=firstname}</p></body></html>',
            'lead_quickemail[list]'           => 0,
            'lead_quickemail[templates]'      => $template->getId(),
        ]);
        $this->client->submit($form);
    }

    private function persistLead(): Lead
    {
        $lead = new Lead();
        $lead->setEmail('john-'.uniqid('', true).'@doe.email');
        $lead->setFirstname('John');
        $lead->setLastname('Doe');
        $this->em->persist($lead);
        $this->em->flush();

        return $lead;
    }

    private function persistTemplate(): Email
    {
        $email = new Email();
        $email->setName('Saved template');
        $email->setSubject('Saved subject');
        $email->setCustomHtml('<html><body><p>Saved body</p></body></html>');
        $email->setFromAddress('saved@example.com');
        $email->setFromName('Saved Name');
        $email->setReplyToAddress('saved-reply@example.com');
        $email->setPreheaderText('Saved preheader');
        $email->setSendToDnc(false);
        $email->setEmailType('template');
        $email->setIsPublished(true);
        $email->setRevision(3);
        $email->setSentCount(20);
        $email->setReadCount(4);
        $this->em->persist($email);
        $this->em->flush();

        return $email;
    }

    private function persistDnc(Lead $lead): void
    {
        $dnc = new DoNotContact();
        $dnc->setLead($lead);
        $dnc->setChannel('email');
        $dnc->setReason(DoNotContact::UNSUBSCRIBED);
        $dnc->setDateAdded(new \DateTime());
        $this->em->persist($dnc);
        $this->em->flush();
    }

    private function reloadTemplate(Email $template): Email
    {
        $id = $template->getId();
        $this->em->clear();
        $stored = $this->em->find(Email::class, $id);
        $this->assertInstanceOf(Email::class, $stored);

        return $stored;
    }

    private function assertTemplateUnchanged(Email $stored): void
    {
        $this->assertSame('Saved subject', $stored->getSubject());
        $this->assertSame('<html><body><p>Saved body</p></body></html>', $stored->getCustomHtml());
        $this->assertSame('saved@example.com', $stored->getFromAddress());
        $this->assertSame('Saved Name', $stored->getFromName());
        $this->assertSame('saved-reply@example.com', $stored->getReplyToAddress());
        $this->assertSame('Saved preheader', $stored->getPreheaderText());
        $this->assertFalse($stored->getSendToDnc());
    }
}
