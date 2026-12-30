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
        $segment          = $this->createSegmentWithContacts();
        $email            = $this->createEmailWithBccAddresses($segment);
        $isFirstBatch     = true;
        $changeFirstBatch = static function (EmailSendEvent $event) use (&$isFirstBatch): void {
            if ($isFirstBatch) {
                $event->getHelper()?->message->bcc('listener@example.com');
            }
            $isFirstBatch = false;
        };
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(EmailEvents::EMAIL_PRE_SEND, $changeFirstBatch);

        self::getContainer()->get(EmailModel::class)->sendEmailToLists($email, [$segment]);

        $configuredAddresses = ['copy@example.com', 'archive@example.com'];
        $this->assertSame([['listener@example.com'], $configuredAddresses, $configuredAddresses], $batchTransport->getBccAddresses());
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
