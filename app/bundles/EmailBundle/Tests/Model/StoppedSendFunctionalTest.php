<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Model;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\EmailBundle\Tests\Helper\Transport\BatchTransport;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\UserBundle\Entity\User;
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

    /**
     * A batch goes out as one message per sender, and the first message may have left.
     */
    public function testContactsOfTheNextSenderStayPending(): void
    {
        self::getContainer()->set('mailer.mailer', new Mailer(new BatchTransport()));
        $segment = $this->createSegmentWithContacts();
        $this->giveContactsTwoOwners();
        $email = $this->createEmail($segment);

        $contactIds = $this->sendUntilMessage(1, $email, $segment);

        $this->assertNotEmpty($contactIds);
        $this->assertEqualsCanonicalizing($contactIds, $this->getContactIdsWithStat($email));
    }

    /**
     * The second contact has the address of the first one, but gets the message of another sender.
     */
    public function testContactOfTheNextSenderStaysPendingWithAnAddressThatIsUsedTwice(): void
    {
        self::getContainer()->set('mailer.mailer', new Mailer(new BatchTransport(false, self::CONTACTS + 1)));
        $segment = $this->createSegmentWithContacts();
        $this->giveContactsTwoOwners();
        [$firstContact, $secondContact] = $this->em->getRepository(Lead::class)->findBy([], ['id' => 'ASC'], 2);
        $secondContact->setEmail($firstContact->getEmail());
        $this->em->persist($secondContact);
        $this->em->flush();
        $email = $this->createEmail($segment);

        $contactIds = $this->sendUntilMessage(1, $email, $segment);

        $this->assertContains((int) $firstContact->getId(), $contactIds);
        $this->assertNotContains((int) $secondContact->getId(), $contactIds);
        $this->assertEqualsCanonicalizing($contactIds, $this->getContactIdsWithStat($email));
    }

    public function testContactsOfASenderWhoseMessageFailedStayPending(): void
    {
        self::getContainer()->set('mailer.mailer', new Mailer(new BatchTransport(true)));
        $segment = $this->createSegmentWithContacts();
        $this->giveContactsTwoOwners();
        $email = $this->createEmail($segment, '');

        $contactIds = $this->sendUntilMessage(2, $email, $segment);

        $this->assertNotEmpty($contactIds);
        $this->assertEqualsCanonicalizing($contactIds, $this->getContactIdsWithStat($email));
    }

    public function testMessageOfTheLastSenderKeepsTheBccAddress(): void
    {
        $batchTransport = new BatchTransport(false, self::CONTACTS + 1);
        self::getContainer()->set('mailer.mailer', new Mailer($batchTransport));
        $segment = $this->createSegmentWithContacts();
        $this->giveContactsTwoOwners();
        $email = $this->createEmail($segment);
        $email->setBccAddress('copy@example.com');

        self::getContainer()->get(EmailModel::class)->sendEmailToLists($email, [$segment]);

        $this->assertCount(2, $batchTransport->getMetadatas());
        $this->assertSame('copy@example.com', $batchTransport->getMessage()->getBcc()[0]->getAddress());
        $this->assertCount(self::CONTACTS, $this->getAddressesWithStat($email));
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

    /**
     * @return int[] the contact IDs of the message that was being sent
     */
    private function sendUntilMessage(int $messageNumber, Email $email, LeadList $segment): array
    {
        $numberOfMessages = 0;
        $contactIds       = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(EmailEvents::EMAIL_PRE_SEND, static function (EmailSendEvent $event) use (&$numberOfMessages, &$contactIds, $messageNumber): void {
            if (++$numberOfMessages === $messageNumber) {
                $contactIds = array_map(intval(...), array_column($event->getHelper()->message->getMetadata(), 'leadId'));

                throw new \RuntimeException('The send stops here.');
            }
        });

        $this->sendUntilItStops($email, $segment);

        return $contactIds;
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

    private function giveContactsTwoOwners(): void
    {
        $owners = $this->em->getRepository(User::class)->findBy(['username' => ['admin', 'sales']]);
        $this->assertCount(2, $owners);

        foreach ($this->em->getRepository(Lead::class)->findBy([], ['id' => 'ASC']) as $index => $contact) {
            $contact->setOwner($owners[$index % 2]);
            $this->em->persist($contact);
        }

        $this->em->flush();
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
        $email->setUseOwnerAsMailer(true);
        $email->addList($segment);
        $this->em->persist($email);
        $this->em->flush();

        return $email;
    }

    /**
     * @return int[] the IDs of the contacts that the next send skips, because they count as sent
     */
    private function getContactIdsWithStat(Email $email): array
    {
        return array_map(intval(...), $this->connection->fetchFirstColumn(
            sprintf('SELECT lead_id FROM %s WHERE email_id = ?', $this->em->getClassMetadata(Stat::class)->getTableName()),
            [$email->getId()]
        ));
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
