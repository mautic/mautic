<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Model;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\EmailBundle\Tests\Helper\Transport\BatchTransport;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Mailer;

final class SendEmailToContactFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    private const CONTACT_COUNT = 5;

    /**
     * @return iterable<string, array{int, string[]}>
     */
    public static function provideBatchLimits(): iterable
    {
        yield 'two contacts fit beside the two BCC addresses' => [4, ['copy@example.com', 'archive@example.com']];
        yield 'the two BCC addresses fill a batch, so they are left out' => [2, []];
    }

    /**
     * @param string[] $expectedBccAddresses
     */
    #[DataProvider('provideBatchLimits')]
    public function testBccAddressesOfEachBatch(int $batchLimit, array $expectedBccAddresses): void
    {
        $batchTransport = new BatchTransport(false, $batchLimit);
        self::getContainer()->set('mailer.mailer', new Mailer($batchTransport));
        $segment = $this->createSegmentWithContacts();
        $email   = $this->createEmailWithBccAddresses($segment);

        [$sentCount] = self::getContainer()->get(EmailModel::class)->sendEmailToLists($email, [$segment]);

        $this->assertSame(self::CONTACT_COUNT, $sentCount);
        $this->assertSame(array_fill(0, 3, $expectedBccAddresses), $batchTransport->getBccAddresses());
        $this->assertSame([2, 2, 1], array_map(count(...), $batchTransport->getMetadatas()));
        $this->assertCount(self::CONTACT_COUNT, array_merge(...$batchTransport->getMetadatas()));
    }

    public function testBccAddressesOfAListenerStayInTheirBatch(): void
    {
        $batchTransport = new BatchTransport(false, 4);
        self::getContainer()->set('mailer.mailer', new Mailer($batchTransport));
        $segment = $this->createSegmentWithContacts();
        $email   = $this->createEmailWithBccAddresses($segment);
        $this->changeCopyAddressesOfFirstMessage();

        self::getContainer()->get(EmailModel::class)->sendEmailToLists($email, [$segment]);

        $configuredAddresses = ['copy@example.com', 'archive@example.com'];
        $this->assertSame([['listener@example.com'], $configuredAddresses, $configuredAddresses], $batchTransport->getBccAddresses());
    }

    public function testCopyAddressesOfAListenerStayWithTheirSender(): void
    {
        $batchTransport = new BatchTransport(false, 10);
        self::getContainer()->set('mailer.mailer', new Mailer($batchTransport));
        $segment = $this->createSegment('segment', []);
        $owners  = $this->em->getRepository(User::class)->findBy(['username' => ['admin', 'sales']], ['id' => 'ASC']);
        foreach ($owners as $owner) {
            $contact = $this->createLead('Contact', $owner->getUserIdentifier(), "contact-of-{$owner->getUserIdentifier()}@example.com");
            $contact->setOwner($owner);
            $this->createListLead($segment, $contact);
        }
        $email = $this->createEmailWithBccAddresses($segment);
        $email->setUseOwnerAsMailer(true);
        $this->em->persist($email);
        $this->em->flush();
        $this->changeCopyAddressesOfFirstMessage();

        self::getContainer()->get(EmailModel::class)->sendEmailToLists($email, [$segment]);

        $this->assertCount(2, $owners);
        $this->assertEqualsCanonicalizing(array_map(static fn (User $owner): string => $owner->getEmail(), $owners), $batchTransport->getFromAddresses());
        $this->assertSame([['listener@example.com'], ['copy@example.com', 'archive@example.com']], $batchTransport->getBccAddresses());
        $this->assertSame([['listener-cc@example.com'], []], $batchTransport->getCcAddresses());
    }

    /**
     * Adds a listener that replaces the CC and BCC addresses of the first message and leaves the next ones as they are.
     */
    private function changeCopyAddressesOfFirstMessage(): void
    {
        $isFirstMessage = true;
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            EmailEvents::EMAIL_PRE_SEND,
            static function (EmailSendEvent $event) use (&$isFirstMessage): void {
                if ($isFirstMessage) {
                    $event->getHelper()?->message->cc('listener-cc@example.com')->bcc('listener@example.com');
                }
                $isFirstMessage = false;
            }
        );
    }

    private function createSegmentWithContacts(): LeadList
    {
        $segment = $this->createSegment('segment', []);

        for ($number = 1; $number <= self::CONTACT_COUNT; ++$number) {
            $this->createListLead($segment, $this->createLead('Contact', (string) $number, "contact{$number}@example.com"));
        }

        return $segment;
    }

    private function createEmailWithBccAddresses(LeadList $segment): Email
    {
        $email = $this->createEmail('Email');
        $email->setCustomHtml('Content');
        $email->setEmailType('list');
        $email->setBccAddress('copy@example.com, archive@example.com');
        $email->setPublishUp(new \DateTime('-1 day'));
        $email->setContinueSending(true);
        $email->addList($segment);
        $this->em->flush();

        return $email;
    }
}
