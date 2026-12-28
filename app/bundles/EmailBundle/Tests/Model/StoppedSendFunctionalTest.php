<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Model;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\EmailBundle\Tests\Helper\Transport\BatchTransport;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mime\Email as Message;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * A process cannot be killed in a test, so an error stops the send at the same place.
 */
final class StoppedSendFunctionalTest extends MauticMysqlTestCase
{
    private const CONTACTS = 6;

    public function testContactsOfABatchThatIsNotSentStayPending(): void
    {
        $batchTransport = new BatchTransport();
        self::getContainer()->set('mailer.mailer', new Mailer($batchTransport));
        $segment = $this->createSegmentWithContacts();
        $email   = $this->createEmail($segment);

        $this->sendUntilContact(6, $email, $segment);

        $sentAddresses = array_keys(array_merge(...$batchTransport->getMetadatas()));
        $this->assertCount(4, $sentAddresses);
        $this->assertEqualsCanonicalizing($sentAddresses, $this->getAddressesWithStat($email));
    }

    /**
     * The batch is not sent then.
     */
    public function testContactsOfABatchStayPendingAfterAnErrorInTheStatEvent(): void
    {
        $batchTransport = new BatchTransport();
        self::getContainer()->set('mailer.mailer', new Mailer($batchTransport));
        $segment = $this->createSegmentWithContacts();
        $email   = $this->createEmail($segment);
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(EmailEvents::ON_EMAIL_STAT_POST_SAVE, static fn (): never => throw new \RuntimeException('The send stops here.'));

        $this->sendUntilItStops($email, $segment);

        $this->assertSame([], $batchTransport->getMetadatas());
        $this->assertSame([], $this->getAddressesWithStat($email));
    }

    public function testContactsOfAFailedBatchStayPending(): void
    {
        self::getContainer()->set('mailer.mailer', new Mailer(new BatchTransport(true)));
        $segment = $this->createSegmentWithContacts();
        $email   = $this->createEmail($segment, '');

        $this->sendUntilContact(6, $email, $segment);

        $this->assertSame([], $this->getAddressesWithStat($email));
    }

    public function testContactWhoseEmailFailedStaysPending(): void
    {
        $segment        = $this->createSegmentWithContacts();
        $email          = $this->createEmail($segment);
        $triedAddresses = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(MessageEvent::class, static function (MessageEvent $event) use (&$triedAddresses): void {
            $message = $event->getMessage();
            self::assertInstanceOf(Message::class, $message);
            $triedAddresses[] = $message->getTo()[0]->getAddress();

            if (1 === count(array_unique($triedAddresses))) {
                throw new TransportException('The mail server is down.');
            }
        });

        $this->sendUntilContact(3, $email, $segment);

        $triedAddresses = array_values(array_unique($triedAddresses));
        $this->assertCount(2, $triedAddresses);
        $this->assertSame([$triedAddresses[1]], $this->getAddressesWithStat($email));
    }

    private function sendUntilContact(int $contactNumber, Email $email, LeadList $segment): void
    {
        $numberOfPreparedEmails = 0;
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(EmailEvents::EMAIL_ON_SEND, static function () use (&$numberOfPreparedEmails, $contactNumber): void {
            if (++$numberOfPreparedEmails === $contactNumber) {
                throw new \RuntimeException('The send stops here.');
            }
        });

        $this->sendUntilItStops($email, $segment);
    }

    private function sendUntilItStops(Email $email, LeadList $segment): void
    {
        try {
            self::getContainer()->get(EmailModel::class)->sendEmailToLists($email, [$segment]);
            $this->fail('The send must stop.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The send stops here.', $error->getMessage());
        }
    }

    private function createSegmentWithContacts(): LeadList
    {
        $segment = new LeadList();
        $segment->setName('Segment');
        $segment->setPublicName('Segment');
        $segment->setAlias('segment');
        $this->em->persist($segment);

        for ($number = 1; $number <= self::CONTACTS; ++$number) {
            $contact = new Lead();
            $contact->setEmail("contact{$number}@example.com");
            $this->em->persist($contact);
            $membership = new ListLead();
            $membership->setLead($contact);
            $membership->setList($segment);
            $membership->setDateAdded(new \DateTime());
            $this->em->persist($membership);
        }

        $this->em->flush();

        return $segment;
    }

    private function createEmail(LeadList $segment, string $subject = 'Subject'): Email
    {
        $email = new Email();
        $email->setName('Email');
        $email->setSubject($subject);
        $email->setCustomHtml('Content');
        $email->setEmailType('list');
        $email->setPublishUp(new \DateTime('-1 day'));
        $email->setContinueSending(true);
        $email->addList($segment);
        $this->em->persist($email);
        $this->em->flush();

        return $email;
    }

    /**
     * @return string[] the addresses that the next send skips, because they count as sent
     */
    private function getAddressesWithStat(Email $email): array
    {
        return $this->connection->fetchFirstColumn(
            sprintf('SELECT email_address FROM %s WHERE email_id = ?', $this->em->getClassMetadata(Stat::class)->getTableName()),
            [$email->getId()]
        );
    }
}
