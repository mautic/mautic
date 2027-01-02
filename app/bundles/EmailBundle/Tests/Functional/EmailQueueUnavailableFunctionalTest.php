<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\ChannelBundle\Entity\MessageQueue;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Command\SendWinnerEmailCommand;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\EmailBundle\Tests\Helper\Transport\BatchTransport;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EmailQueueUnavailableFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    private const QUEUE_ERROR = 'Connection to queue.example.com refused';

    private const MAX_QUEUE_CALLS = 10;

    private int $queueCallCount = 0;

    private int $queuedEmailCount = 0;

    /**
     * @var array<string, int> the number of contacts whose message the queue took, by the subject of the email
     */
    private array $queuedContactCounts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setEmailQueue();
    }

    public function testSegmentEmailLeavesItsContactsPending(): void
    {
        $email = $this->createSegmentEmail(2);

        $commandTester = $this->testSymfonyCommand('mautic:broadcasts:send', ['--channel' => 'email', '--id' => $email->getId(), '--limit' => 2]);

        $this->assertMatchesRegularExpression('/Email: Newsletter\s*\|\s*0\s*\|\s*2\s*\|/', $commandTester->getDisplay());
        $this->assertNotCountedAsSent($email);
        $this->assertPendingContactCount(2, $email);
    }

    public function testBroadcastEndsWithAnErrorUntilTheQueueIsBack(): void
    {
        $emails = [$this->createSegmentEmail(1), $this->createSegmentEmail(1)];

        $commandTester = $this->testSymfonyCommand('mautic:broadcasts:send', ['--channel' => 'email']);

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString($this->translate('mautic.email.send.stopped.queue_unavailable'), $commandTester->getDisplay());
        $this->assertSame(1, $this->queueCallCount, 'The second email is not tried.');

        $this->setEmailQueue(2);
        $commandTester = $this->testSymfonyCommand('mautic:broadcasts:send', ['--channel' => 'email']);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertPendingContactCount(0, $emails[0]);
        $this->assertPendingContactCount(0, $emails[1]);
    }

    public function testBatchedBroadcastStops(): void
    {
        $email = $this->createSegmentEmail(3);

        $commandTester = $this->testSymfonyCommand('mautic:broadcasts:send', ['--channel' => 'email', '--id' => $email->getId(), '--limit' => 100, '--batch' => 1]);

        $this->assertSame(1, $this->queueCallCount);
        $this->assertStringNotContainsString('100%', $commandTester->getDisplay());
        $this->assertPendingContactCount(3, $email);
    }

    public function testManualSendStopsAndLeavesTheContactsPending(): void
    {
        $email = $this->createSegmentEmail(3);

        $response = $this->sendBatchManually($email, 3, 2);

        $this->assertSame([0, 3], $response['progress']);
        $this->assertSame(['sent' => 0, 'failed' => 0, 'failedRecipients' => []], $response['stats']);
        $this->assertSame($this->translate('mautic.email.send.stopped.queue_unavailable'), $response['error'] ?? null);
        $this->assertSame(1, $this->queueCallCount);
        $this->assertNotCountedAsSent($email);
        $this->assertPendingContactCount(3, $email);
    }

    public function testManualSendCountsOnlyTheEmailsOfTheQueue(): void
    {
        $this->setEmailQueue(1);
        $email = $this->createSegmentEmail(3);

        $response = $this->sendBatchManually($email, 3, 3);

        $this->assertSame([1, 3], $response['progress']);
        $this->assertSame(['sent' => 1, 'failed' => 0, 'failedRecipients' => []], $response['stats']);
        $this->assertSame(2, $this->queueCallCount);
        $this->assertPendingContactCount(2, $email);
    }

    public function testManualSendCountsAnInvalidAddressAsFailed(): void
    {
        $this->useBatchTransport();
        $email          = $this->createSegmentEmail(3);
        $invalidContact = $this->em->getRepository(Lead::class)->findOneBy(['email' => 'contact2@example.com']);
        $this->assertInstanceOf(Lead::class, $invalidContact);
        $invalidContact->setEmail('no address');
        $this->em->persist($invalidContact);
        $this->em->flush();

        $response = $this->sendBatchManually($email, 3, 3);

        $this->assertSame(['sent' => 0, 'failed' => 1, 'failedRecipients' => [$invalidContact->getId() => 'no address']], $response['stats']);
        $this->assertSame([1, 3], $response['progress']);
        $this->assertSame(1, $this->queueCallCount);
        $this->assertNotCountedAsSent($email);
        $this->assertPendingContactCount(2, $email);
    }

    public function testManualSendGoesOnWhenTheQueueIsBack(): void
    {
        $email = $this->createSegmentEmail(2);
        $this->sendBatchManually($email, 2, 2);
        $this->setEmailQueue(2);

        $response = $this->sendBatchManually($email, 2, 2);

        $this->assertArrayNotHasKey('error', $response);
        $this->assertSame([2, 2], $response['progress']);
        $this->assertPendingContactCount(0, $email);
    }

    public function testApiSendToSegmentsAnswersThatTheQueueIsUnavailable(): void
    {
        $this->setEmailQueue(1);
        $email = $this->createSegmentEmail(3);

        $this->client->request(Request::METHOD_POST, "/api/emails/{$email->getId()}/send", ['batch' => 1]);

        $this->assertResponseStatusCodeSame(Response::HTTP_SERVICE_UNAVAILABLE);
        $error = json_decode((string) $this->client->getResponse()->getContent(), true)['errors'][0];
        $this->assertSame($this->translate('mautic.email.queue.unavailable'), $error['message']);
        $this->assertSame(['sentCount' => 1], $error['details']);
        $this->assertSame(2, $this->queueCallCount);
        $this->assertPendingContactCount(2, $email);
    }

    public function testCampaignEmailIsScheduledAgain(): void
    {
        $this->assertCampaignEmailIsScheduledAgain($this->createEmail('Welcome'), [
            $this->createLead('Ada', 'One', 'ada@example.com'),
            $this->createLead('Bob', 'Two', 'bob@example.com'),
        ]);
    }

    public function testCampaignEmailOfTwoContactsWithTheSameAddressIsScheduledAgain(): void
    {
        $this->useBatchTransport();
        $email = $this->createEmail('Welcome');
        $email->setUseOwnerAsMailer(true);
        $contacts = [];
        foreach (['admin', 'sales'] as $username) {
            $contact = $this->createLead('Contact of', $username, 'shared@example.com');
            $contact->setOwner($this->em->getRepository(User::class)->findOneBy(['username' => $username]));
            $contacts[] = $contact;
        }

        $this->assertCampaignEmailIsScheduledAgain($email, $contacts);
        $this->assertSame(1, $this->queueCallCount);
    }

    /**
     * Two contacts get the email and two get its variant, each pair in one message. The next send shares the contacts out by the counts in memory.
     */
    #[TestWith([0], 'the queue takes no message')]
    #[TestWith([1], 'the queue takes one message')]
    #[TestWith([2], 'the queue takes both messages')]
    public function testAbTestCountsOnlyTheContactsOfTheQueue(int $availableEmailCount): void
    {
        $this->setEmailQueue($availableEmailCount);
        $this->useBatchTransport();
        $email   = $this->createEmail('Welcome');
        $variant = $this->createEmail('Welcome with an offer');
        $email->addVariantChild($variant);
        $variant->setVariantParent($email);
        foreach ([$email, $variant] as $sentEmail) {
            $sentEmail->setSubject($sentEmail->getName());
            $sentEmail->setVariantStartDate(new \DateTime('-1 day'));
            $sentEmail->setVariantSettings(['weight' => 50, 'winnerCriteria' => 'email.openrate']);
        }

        $contacts = [];
        for ($number = 1; $number <= 4; ++$number) {
            $contacts[] = $this->createLead('Contact', (string) $number, "contact{$number}@example.com");
        }
        $this->em->flush();

        self::getContainer()->get(EmailModel::class)->sendEmail($email, array_map(
            static fn (Lead $contact): array => ['id' => $contact->getId(), 'email' => $contact->getEmail(), 'firstname' => $contact->getFirstname(), 'lastname' => $contact->getLastname()],
            $contacts
        ));

        $this->assertSame($availableEmailCount, $this->queuedEmailCount);
        $this->assertSame(2 * $availableEmailCount, array_sum($this->queuedContactCounts));
        foreach ([$email, $variant] as $sentEmail) {
            $queuedContactCount = $this->queuedContactCounts[$sentEmail->getSubject()] ?? 0;
            $this->assertSame($queuedContactCount, $sentEmail->getSentCount());
            $this->assertSame($queuedContactCount, $sentEmail->getVariantSentCount());
        }
    }

    public function testSendOfWinnersStopsUntilTheQueueIsBack(): void
    {
        $firstWinner  = $this->createEmailWithWinningVariant();
        $secondWinner = $this->createEmailWithWinningVariant();
        $this->em->clear();

        $commandTester = $this->sendWinnersWithLock();

        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode(), $commandTester->getDisplay());
        $this->assertStringContainsString($this->translate('mautic.email.send.stopped.queue_unavailable'), $commandTester->getDisplay());
        $this->assertSame(1, $this->queueCallCount, 'The second winner is not tried.');
        $this->assertPendingContactCount(1, $this->em->find(Email::class, $firstWinner->getId()));
        $this->assertPendingContactCount(1, $this->em->find(Email::class, $secondWinner->getId()));

        $this->setEmailQueue(2);
        $commandTester = $this->sendWinnersWithLock();

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode(), $commandTester->getDisplay());
        $this->assertStringNotContainsString($this->translate('mautic.email.send.stopped.queue_unavailable'), $commandTester->getDisplay());
        $this->assertPendingContactCount(0, $this->em->find(Email::class, $secondWinner->getId()));

        $this->testSymfonyCommand('mautic:broadcasts:send', ['--channel' => 'email']);

        $this->assertPendingContactCount(0, $this->em->find(Email::class, $firstWinner->getId()));
    }

    /**
     * Runs the command with its lock, which testSymfonyCommand() leaves out.
     */
    private function sendWinnersWithLock(): CommandTester
    {
        $commandTester = new CommandTester((new Application(self::$kernel))->find(SendWinnerEmailCommand::COMMAND_NAME));
        $commandTester->execute([]);

        return $commandTester;
    }

    /**
     * Creates an email with three contacts. The first one got the email and the second one its variant, which wins because it was opened. The
     * third contact waits for the winner.
     */
    private function createEmailWithWinningVariant(): Email
    {
        $email   = $this->createSegmentEmail(3);
        $variant = $this->createEmail('Newsletter with an offer');
        $variant->setEmailType('list');
        $variant->setLists($email->getLists()->toArray());
        $email->addVariantChild($variant);
        $variant->setVariantParent($email);
        $email->setVariantSettings(['totalWeight' => 40, 'winnerCriteria' => 'email.openrate', 'sendWinnerDelay' => 1]);
        $variant->setVariantSettings(['weight' => 20]);
        $testStartDate = new \DateTime('-3 hours');
        foreach ([1 => $email, 2 => $variant] as $contactNumber => $sentEmail) {
            $sentEmail->setVariantStartDate($testStartDate);
            $contact = $this->em->getRepository(Lead::class)->findOneBy(['email' => "contact{$contactNumber}@example.com"], ['id' => 'DESC']);
            $this->assertInstanceOf(Lead::class, $contact);
            $this->em->persist($sentEmail);
            $this->createStat($sentEmail, $contact, $testStartDate, $sentEmail === $variant);
        }
        $this->em->flush();

        return $variant;
    }

    private function createStat(Email $email, Lead $contact, \DateTime $dateSent, bool $isRead): void
    {
        $stat = new Stat();
        $stat->setEmail($email);
        $stat->setLead($contact);
        $stat->setEmailAddress($contact->getEmail());
        $stat->setDateSent($dateSent);
        $stat->setIsRead($isRead);
        $this->em->persist($stat);
    }

    /**
     * Runs a campaign that sends the email to the two contacts, and checks that both wait for the next try.
     *
     * @param Lead[] $contacts
     */
    private function assertCampaignEmailIsScheduledAgain(Email $email, array $contacts): void
    {
        $campaign = $this->createCampaign('Onboarding');
        foreach ($contacts as $contact) {
            $this->addContactToCampaign($contact, $campaign);
        }
        $this->em->flush();

        $event = $this->createEvent('Send the welcome email', $campaign, 'email.send', 'action', ['email' => $email->getId()]);
        $this->em->flush();
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        $this->assertNotCountedAsSent($email);
        $logs = $this->em->getRepository(LeadEventLog::class)->findBy(['event' => $event->getId()]);
        $this->assertCount(2, $logs);
        foreach ($logs as $log) {
            $this->assertTrue($log->getIsScheduled());
            $this->assertSame($this->translate('mautic.email.queue.unavailable'), $log->getMetadata()['reason'] ?? null);
        }
    }

    /**
     * Emails that wait because of a frequency rule are tried a limited number of times. Here each has one try left, and the queue takes only the first one.
     */
    public function testEmailOfAFrequencyRuleKeepsItsLastTry(): void
    {
        $this->setEmailQueue(1);
        $email = $this->createEmail('Welcome');
        $this->createDueMessage($email, $this->createLead('Ada', 'One', 'ada@example.com'));
        $this->createDueMessage($email, $this->createLead('Bob', 'Two', 'bob@example.com'));

        $this->testSymfonyCommand('mautic:messages:send');

        $this->assertSame(2, $this->queueCallCount);
        $this->em->clear();
        $waitingMessage = $this->em->getRepository(MessageQueue::class)->findOneBy(['success' => false]);
        $this->assertInstanceOf(MessageQueue::class, $waitingMessage);
        $this->assertSame(2, $waitingMessage->getAttempts());
        $this->assertGreaterThan(new \DateTime(), $waitingMessage->getScheduledDate());

        $waitingMessage->setScheduledDate(new \DateTime('-1 minute'));
        $this->em->persist($waitingMessage);
        $this->em->flush();
        $this->setEmailQueue(2);
        $this->testSymfonyCommand('mautic:messages:send');

        $this->assertSame(1, $this->queueCallCount);
        $this->em->clear();
        $this->assertSame(2, $this->em->getRepository(MessageQueue::class)->count(['success' => true]));
    }

    /**
     * Creates a message that is due and has one of its three tries left.
     */
    private function createDueMessage(Email $email, Lead $contact): void
    {
        $this->em->flush();
        $message = new MessageQueue();
        $message->setChannel('email');
        $message->setChannelId($email->getId());
        $message->setLead($contact);
        $message->setPriority(MessageQueue::PRIORITY_NORMAL);
        $message->setDatePublished(new \DateTime('-1 day'));
        $message->setScheduledDate(new \DateTime('-1 minute'));
        $message->setMaxAttempts(3);
        $message->setAttempts(2);
        $this->em->persist($message);
        $this->em->flush();
    }

    public function testApiReportsTheFailedSend(): void
    {
        $email   = $this->createEmail('Receipt');
        $contact = $this->createLead('Ada', 'One', 'ada@example.com');
        $this->em->flush();
        $logger = self::getContainer()->get(LoggerInterface::class);
        $this->assertInstanceOf(Logger::class, $logger);
        $logHandler = new TestHandler();
        $logger->pushHandler($logHandler);

        $this->client->request(Request::METHOD_POST, "/api/emails/{$email->getId()}/contact/{$contact->getId()}/send");

        $this->assertResponseIsSuccessful();
        $this->assertSame(
            ['success' => false, 'failed' => $this->translate('mautic.email.queue.unavailable')],
            json_decode((string) $this->client->getResponse()->getContent(), true)
        );
        $this->assertTrue($logHandler->hasErrorThatContains(self::QUEUE_ERROR));
        $this->assertNotCountedAsSent($email);
    }

    public function testFailedSendCountsNoAssetDownload(): void
    {
        $asset = new Asset();
        $asset->setTitle('Guide');
        $asset->setAlias('guide');
        $asset->setStorageLocation('remote');
        $asset->setRemotePath('https://example.com/guide.pdf');
        $this->em->persist($asset);

        $email = $this->createEmail('Guide');
        $email->addAssetAttachment($asset);
        $contact = $this->createLead('Ada', 'One', 'ada@example.com');
        $this->em->flush();

        $this->client->request(Request::METHOD_POST, "/api/emails/{$email->getId()}/contact/{$contact->getId()}/send");

        $this->assertResponseIsSuccessful();
        $this->em->clear();
        $this->assertSame(0, $this->em->find(Asset::class, $asset->getId())?->getDownloadCount());
    }

    /**
     * Replaces the email queue with one that takes the given number of emails and is unavailable after that.
     * It ends a send that never stops.
     */
    private function setEmailQueue(int $availableEmailCount = 0): void
    {
        $this->queueCallCount      = 0;
        $this->queuedEmailCount    = 0;
        $this->queuedContactCounts = [];

        $emailQueue = $this->createStub(TransportInterface::class);
        $emailQueue->method('send')->willReturnCallback(function (Envelope $envelope) use ($availableEmailCount): Envelope {
            if (++$this->queueCallCount > self::MAX_QUEUE_CALLS) {
                throw new \LogicException('The send does not stop');
            }

            if ($this->queuedEmailCount >= $availableEmailCount) {
                throw new TransportException(self::QUEUE_ERROR);
            }

            ++$this->queuedEmailCount;
            $this->countQueuedContacts($envelope);

            return $envelope;
        });
        self::getContainer()->set('messenger.transport.email', $emailQueue);
    }

    private function countQueuedContacts(Envelope $envelope): void
    {
        $sendEmailMessage = $envelope->getMessage();
        $this->assertInstanceOf(SendEmailMessage::class, $sendEmailMessage);
        $message = $sendEmailMessage->getMessage();
        $this->assertInstanceOf(MauticMessage::class, $message);

        $subject                             = (string) $message->getSubject();
        $this->queuedContactCounts[$subject] = ($this->queuedContactCounts[$subject] ?? 0) + count($message->getMetadata());
    }

    /**
     * Collects the contacts of a send in one message per sender, as the mailers that send in batches do.
     */
    private function useBatchTransport(): void
    {
        self::getContainer()->set('mailer.mailer', new Mailer(new BatchTransport(), self::getContainer()->get(MessageBusInterface::class)));
    }

    /**
     * Creates a published segment email with the given number of pending contacts.
     */
    private function createSegmentEmail(int $contactCount): Email
    {
        $segment = $this->createSegment('newsletter', []);
        for ($number = 1; $number <= $contactCount; ++$number) {
            $this->createListLead($segment, $this->createLead('Contact', (string) $number, "contact{$number}@example.com"));
        }

        $email = $this->createEmail('Newsletter');
        $email->setEmailType('list');
        $email->setPublishUp(new \DateTime('-1 hour'));
        $email->setContinueSending(true);
        $email->addList($segment);
        $this->em->flush();

        return $email;
    }

    /**
     * Sends one batch as the page of the manual send does, and returns its answer.
     *
     * @return array<string, mixed>
     */
    private function sendBatchManually(Email $email, int $pendingCount, int $batchLimit): array
    {
        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(Request::METHOD_POST, '/s/ajax?action=email:sendBatch', [
            'id'         => $email->getId(),
            'pending'    => $pendingCount,
            'batchlimit' => $batchLimit,
        ]);
        $this->assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function translate(string $messageId): string
    {
        return self::getContainer()->get(TranslatorInterface::class)->trans($messageId);
    }

    private function assertPendingContactCount(int $expectedCount, Email $email): void
    {
        $this->assertSame($expectedCount, (int) self::getContainer()->get(EmailModel::class)->getPendingLeads($email, null, true));
    }

    private function assertNotCountedAsSent(Email $email): void
    {
        $this->em->clear();
        $this->assertSame(0, $this->em->getRepository(Stat::class)->count(['email' => $email->getId()]));
        $this->assertSame(0, $this->em->find(Email::class, $email->getId())?->getSentCount());
    }
}
