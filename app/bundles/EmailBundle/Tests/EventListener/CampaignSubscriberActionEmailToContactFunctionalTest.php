<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\EventListener;

use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Model\AssetModel;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Entity\LeadEventLogRepository;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\EmailBundle\Event\EmailStatEvent;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\EmailBundle\Tests\Helper\Transport\BatchTransport;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CampaignSubscriberActionEmailToContactFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    protected function setUp(): void
    {
        if ('testErrorAfterTheDeliveryDoesNotRepeatTheEmail' === $this->name()) {
            $this->configParams['campaign_time_wait_on_event_false'] = 'null';
        }

        parent::setUp();
    }

    public function testOnCampaignTriggerActionSendEmailToContact(): void
    {
        $leadA = $this->createLead('Lead A', 'A', 'lead-a@test.com');
        $leadB = $this->createLead('Lead B');
        $leadC = $this->createLead('Lead C', 'D', 'lead-c@test.com');

        $campaign = $this->createCampaign('Campaign');

        $segment  = $this->createSegment('Segment A', [['object' => 'lead', 'glue' => 'and', 'field' => 'firstname', 'type' => 'text', 'operator' => 'startsWith', 'properties' => ['filter' => 'Lead']]]);

        $campaign->addList($segment);

        $category = $this->createCategory('CategoryA', 'category-a');

        $this->createLeadCategory($leadA, $category, true);
        $this->createLeadCategory($leadB, $category, true);
        $this->createLeadCategory($leadC, $category, false);

        $email      = $this->createEmailWithCategory('Email', $category);
        $property   = ['email' => $email->getId()];
        $this->createEvent('Event 1', $campaign, 'email.send', 'action', $property);

        $this->em->flush();
        $this->em->clear();

        $this->testSymfonyCommand('mautic:segments:update', ['--list-id' => $segment->getId()]);
        $this->testSymfonyCommand('mautic:campaigns:update', ['--campaign-id' => $campaign->getId()]);
        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        /** @var LeadEventLogRepository $logRepo */
        $logRepo  = self::getContainer()->get(LeadEventLogRepository::class);
        $metaData = [];
        foreach ($logRepo->getLeadLogs() as $leadLog) {
            if ($leadLog['metadata']) {
                $metaData[$leadLog['lead_id']] = $leadLog['metadata']['reason'];
            }
        }

        $translator = self::getContainer()->get(TranslatorInterface::class);
        $noEmailLog = $translator->trans(
            'mautic.email.contact_has_no_email',
            ['%contact%' => $leadB->getPrimaryIdentifier()]
        );
        $this->assertSame($noEmailLog, $metaData[$leadB->getId()], 'here');

        $unsubscribedLog = $translator->trans(
            'mautic.email.contact_has_unsubscribed_from_category',
            ['%contact%' => $leadC->getPrimaryIdentifier(), '%category%' => $category->getId()]
        );
        $this->assertSame($unsubscribedLog, $metaData[$leadC->getId()], 'here 2');
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function provideErrorsForOneContact(): iterable
    {
        yield 'content, one message for each contact' => [false, EmailEvents::EMAIL_ON_SEND];
        yield 'content, one message for four contacts' => [true, EmailEvents::EMAIL_ON_SEND];
        yield 'email stat, one message for each contact' => [false, EmailEvents::ON_EMAIL_STAT_PRE_SAVE];
        yield 'email stat, one message for four contacts' => [true, EmailEvents::ON_EMAIL_STAT_PRE_SAVE];
        yield 'saved email stat, one message for each contact' => [false, EmailEvents::ON_EMAIL_STAT_POST_SAVE];
        yield 'saved email stat, one message for four contacts' => [true, EmailEvents::ON_EMAIL_STAT_POST_SAVE];
    }

    #[DataProvider('provideErrorsForOneContact')]
    public function testErrorForOneContactDoesNotRepeatTheEmailToTheOthers(bool $isSentInBatches, string $eventName): void
    {
        $batchTransport            = $isSentInBatches ? $this->useBatchTransport() : null;
        [$campaign, $contactNames] = $this->createCampaignWithEmailAction();
        $failingContactId          = null;
        $numberOfPreparedEmails    = 0;
        self::getContainer()->get(EventDispatcherInterface::class)->addListener($eventName, static function (EmailSendEvent|EmailStatEvent $event) use (&$failingContactId, &$numberOfPreparedEmails): void {
            $contactId = (int) ($event instanceof EmailStatEvent ? $event->getStats()[0]->getLead()->getId() : $event->getLead()['id']);
            if (3 === ++$numberOfPreparedEmails) {
                $failingContactId = $contactId;
            }

            if ($contactId === $failingContactId) {
                throw new \RuntimeException('Made up');
            }
        }, 9999);

        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        $this->assertIsInt($failingContactId);
        $this->assertOnlyTheseContactsAreRetried([$failingContactId], $contactNames, $batchTransport);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideFailingBatches(): iterable
    {
        yield 'first batch' => [1, 4];
        yield 'last batch' => [2, 3];
    }

    #[DataProvider('provideFailingBatches')]
    public function testErrorForOneBatchDoesNotRepeatTheEmailToTheOthers(int $failingBatch, int $numberOfContactsInBatch): void
    {
        $batchTransport            = $this->useBatchTransport();
        [$campaign, $contactNames] = $this->createCampaignWithEmailAction();
        $numberOfBatches           = 0;
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(EmailEvents::EMAIL_PRE_SEND, static function () use (&$numberOfBatches, $failingBatch): void {
            if ($failingBatch === ++$numberOfBatches) {
                throw new \RuntimeException('Made up');
            }
        });

        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        $contactIdsWithoutEmail = array_keys($this->getNamesInEmails($contactNames, $batchTransport), [], true);
        $this->assertCount($numberOfContactsInBatch, $contactIdsWithoutEmail);
        $this->assertOnlyTheseContactsAreRetried($contactIdsWithoutEmail, $contactNames, $batchTransport);
    }

    /**
     * With their owners as senders, the two contacts are in different messages. Without, they share one message.
     */
    #[DataProvider('provideFailingMessages')]
    public function testErrorFailsTheRightContactOfTwoWithTheSameAddress(bool $isOwnerSender, int $numberOfFailingMessages): void
    {
        $expectedNumberOfMessages = $isOwnerSender ? 2 : 1;
        $batchTransport           = $this->useBatchTransport();
        $campaign                 = $this->createCampaign('Campaign');
        $email                    = $this->createEmail('Email');
        $email->setEmailType('template');
        $email->setUseOwnerAsMailer($isOwnerSender);
        $email->setCustomHtml('<html><body>Hello {contactfield=firstname}</body></html>');
        $this->em->flush();
        $this->createEvent('Send', $campaign, 'email.send', 'action', ['email' => $email->getId()]);
        foreach (['Anna' => 'admin', 'Bea' => 'sales'] as $name => $username) {
            $contact = $this->createLead($name, '', 'shared@example.com');
            $contact->setOwner($this->em->getRepository(User::class)->findOneBy(['username' => $username]));
            $this->addContactToCampaign($contact, $campaign);
        }
        $this->em->flush();
        $this->em->clear();
        $numberOfMessages = 0;
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(EmailEvents::EMAIL_PRE_SEND, static function () use (&$numberOfMessages, $numberOfFailingMessages): void {
            if (++$numberOfMessages <= $numberOfFailingMessages) {
                throw new \RuntimeException('Made up');
            }
        });

        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        $this->assertSame($expectedNumberOfMessages, $numberOfMessages);
        $namesInEmails = $this->getNamesInEmailsTo('shared@example.com', $batchTransport);
        $this->assertCount($expectedNumberOfMessages - $numberOfFailingMessages, $namesInEmails);
        $this->assertSame($namesInEmails, array_map(
            static fn (Stat $stat): string => $stat->getLead()->getFirstname(),
            $this->em->getRepository(Stat::class)->findAll()
        ));
        $retriedNames = array_map(
            static fn (LeadEventLog $log): string => $log->getLead()->getFirstname(),
            self::getContainer()->get(LeadEventLogRepository::class)->findBy(['isScheduled' => true])
        );
        $this->assertEqualsCanonicalizing(array_diff(['Anna', 'Bea'], $namesInEmails), $retriedNames);
        $this->em->clear();
        $this->assertSame($expectedNumberOfMessages - $numberOfFailingMessages, $this->em->find(Email::class, $email->getId())->getSentCount(true));
    }

    /**
     * @return iterable<string, array{bool, int}>
     */
    public static function provideFailingMessages(): iterable
    {
        yield 'first of two messages fails' => [true, 1];
        yield 'both messages fail' => [true, 2];
        yield 'shared message fails' => [false, 1];
    }

    public function testResultsAreKeptWhenTheLastBatchClosesEntityManager(): void
    {
        $batchTransport            = $this->useBatchTransport();
        [$campaign, $contactNames] = $this->createCampaignWithEmailAction();
        $numberOfBatches           = 0;
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(EmailEvents::EMAIL_PRE_SEND, function () use (&$numberOfBatches): void {
            if (2 === ++$numberOfBatches) {
                $this->em->close();

                throw new \RuntimeException('Made up');
            }
        });

        $this->triggerCampaignUntilItStops($campaign);

        $contactIdsWithoutEmail = array_keys($this->getNamesInEmails($contactNames, $batchTransport), [], true);
        $this->assertCount(3, $contactIdsWithoutEmail);
        $this->assertOnlyTheseContactsAreRetried($contactIdsWithoutEmail, $contactNames, $batchTransport);
    }

    /**
     * @return iterable<string, array{string, bool, int}>
     */
    public static function provideErrorsAfterDelivery(): iterable
    {
        yield 'marketing email, entity manager stays open' => ['marketing', false, 3];
        yield 'marketing email, entity manager is closed' => ['marketing', true, 3];
        yield 'marketing email, entity manager is closed before the last contact' => ['marketing', true, 6];
        yield 'transactional email, entity manager stays open' => ['transactional', false, 3];
        yield 'transactional email, entity manager is closed' => ['transactional', true, 3];
        yield 'transactional email, entity manager is closed before the last contact' => ['transactional', true, 6];
    }

    /**
     * The download of the attached asset is counted after the email is sent. The contacts after the error get the email in the next run, also when failed actions are never retried.
     */
    #[DataProvider('provideErrorsAfterDelivery')]
    public function testErrorAfterTheDeliveryDoesNotRepeatTheEmail(string $emailType, bool $isEntityManagerClosed, int $failingDownload): void
    {
        [$campaign, $contactNames] = $this->createCampaignWithEmailAction($emailType);
        $asset                     = new Asset();
        $asset->setTitle('Asset');
        $asset->setAlias('asset');
        $asset->setPath('asset.pdf');
        $this->em->persist($asset);
        $email = $this->em->getRepository(Email::class)->findOneBy([]);
        $email->addAssetAttachment($asset);
        $this->em->persist($email);
        $this->em->flush();
        $this->em->clear();
        $numberOfDownloads = 0;
        $assetModel        = $this->createStub(AssetModel::class);
        $assetModel->method('upDownloadCount')->willReturnCallback(function () use (&$numberOfDownloads, $isEntityManagerClosed, $failingDownload): void {
            if ($failingDownload === ++$numberOfDownloads) {
                if ($isEntityManagerClosed) {
                    $this->em->close();
                }

                throw new \RuntimeException('Made up');
            }
        });
        self::getContainer()->set(AssetModel::class, $assetModel);

        if ($isEntityManagerClosed) {
            $this->triggerCampaignUntilItStops($campaign);
            $this->assertSame($failingDownload, $numberOfDownloads);
            $this->assertCount(count($contactNames) - $failingDownload, self::getContainer()->get(LeadEventLogRepository::class)->findBy(['isScheduled' => true]));
            $this->connection->executeStatement('UPDATE '.$this->em->getClassMetadata(LeadEventLog::class)->getTableName().' SET trigger_date = ? WHERE is_scheduled = 1', ['2020-01-01 00:00:00']);
            $this->em->clear();
        }
        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        $this->assertSame(count($contactNames), $numberOfDownloads);
        $this->assertOnlyTheseContactsAreRetried([], $contactNames, null);
    }

    /**
     * @return iterable<string, array{string, bool, int}>
     */
    public static function provideStoppedSends(): iterable
    {
        yield 'marketing email, one message for each contact' => ['marketing', false, 5];
        yield 'marketing email, one message for four contacts' => ['marketing', true, 4];
        yield 'transactional email, one message for each contact' => ['transactional', false, 5];
        yield 'transactional email, one message for four contacts' => ['transactional', true, 4];
    }

    /**
     * The sixth of seven contacts closes the entity manager. Those who got the email do not get it again, and the others, also those who waited in a message that was not sent, get it in the next run.
     */
    #[DataProvider('provideStoppedSends')]
    public function testEachContactGetsTheEmailOnceWhenAnErrorClosesEntityManager(string $emailType, bool $isSentInBatches, int $numberOfSentEmails): void
    {
        $batchTransport            = $isSentInBatches ? $this->useBatchTransport() : null;
        [$campaign, $contactNames] = $this->createCampaignWithEmailAction($emailType);
        $numberOfSavedStats        = 0;
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(EmailEvents::ON_EMAIL_STAT_POST_SAVE, function () use (&$numberOfSavedStats): void {
            if (6 === ++$numberOfSavedStats) {
                $this->em->close();

                throw new \RuntimeException('Made up');
            }
        }, 9999);

        $this->triggerCampaignUntilItStops($campaign);

        $contactIdsWithoutEmail = array_keys($this->getNamesInEmails($contactNames, $batchTransport), [], true);
        $waitingLogs            = self::getContainer()->get(LeadEventLogRepository::class)->findBy(['isScheduled' => true], ['lead' => 'ASC']);
        $this->assertCount(7 - $numberOfSentEmails, $contactIdsWithoutEmail);
        $this->assertSame($contactIdsWithoutEmail, array_map(static fn (LeadEventLog $log): int => (int) $log->getLead()->getId(), $waitingLogs));
        $this->assertSame($numberOfSentEmails, $this->em->getRepository(Stat::class)->count([]));

        $this->connection->executeStatement('UPDATE '.$this->em->getClassMetadata(LeadEventLog::class)->getTableName().' SET trigger_date = ? WHERE is_scheduled = 1', ['2020-01-01 00:00:00']);
        $this->em->clear();
        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        $this->assertOnlyTheseContactsAreRetried([], $contactNames, $batchTransport);
    }

    private function triggerCampaignUntilItStops(Campaign $campaign): void
    {
        try {
            $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);
            $this->fail('The run must stop.');
        } catch (EntityManagerClosed) {
        }
        self::getContainer()->get(ManagerRegistry::class)->resetManager();
    }

    private function useBatchTransport(): BatchTransport
    {
        $batchTransport = new BatchTransport();
        self::getContainer()->set('mailer.mailer', new Mailer($batchTransport));

        return $batchTransport;
    }

    /**
     * @return array{Campaign, array<int, string>} the campaign and the first names of its contacts by contact ID
     */
    private function createCampaignWithEmailAction(string $emailType = 'transactional'): array
    {
        $campaign = $this->createCampaign('Campaign');
        $email    = $this->createEmail('Email');
        $email->setEmailType('template');
        $email->setCustomHtml('<html><body>Hello {contactfield=firstname}</body></html>');
        $this->em->flush();
        $this->createEvent('Send', $campaign, 'email.send', 'action', ['email' => $email->getId(), 'email_type' => $emailType]);

        $contactNames = [];
        foreach (['Anna', 'Bea', 'Carl', 'Dora', 'Eric', 'Fay', 'Gus'] as $name) {
            $contact = $this->createLead($name, '', $name.'@example.com');
            $this->addContactToCampaign($contact, $campaign);
            $this->em->flush();
            $contactNames[$contact->getId()] = $name;
        }
        $this->em->clear();

        return [$campaign, $contactNames];
    }

    /**
     * Every other contact must have got the email once, with their own name in it.
     *
     * @param int[]              $retriedContactIds
     * @param array<int, string> $contactNames
     */
    private function assertOnlyTheseContactsAreRetried(array $retriedContactIds, array $contactNames, ?BatchTransport $batchTransport): void
    {
        $expectedNames = array_map(static fn (string $name): array => [$name], $contactNames);
        $this->assertSame(array_replace($expectedNames, array_fill_keys($retriedContactIds, [])), $this->getNamesInEmails($contactNames, $batchTransport));

        $retryReasons = [];
        foreach (self::getContainer()->get(LeadEventLogRepository::class)->findBy(['isScheduled' => true], ['lead' => 'ASC']) as $log) {
            $retryReasons[$log->getLead()->getId()] = $log->getMetadata()['reason'];
        }
        $this->assertSame(array_fill_keys($retriedContactIds, 'An unexpected error occurred. The details are in the server log.'), $retryReasons);
        $this->assertCount(count($contactNames) - count($retriedContactIds), $this->em->getRepository(Stat::class)->findAll());
    }

    /**
     * @param array<int, string> $contactNames
     *
     * @return array<int, string[]> the first name in each email that a contact got, by contact ID
     */
    private function getNamesInEmails(array $contactNames, ?BatchTransport $batchTransport): array
    {
        return array_map(
            fn (string $name): array => $this->getNamesInEmailsTo($name.'@example.com', $batchTransport),
            $contactNames
        );
    }

    /**
     * @return string[] the first name in each email to this address
     */
    private function getNamesInEmailsTo(string $address, ?BatchTransport $batchTransport): array
    {
        if ($batchTransport) {
            return array_map(
                static fn (array $contact): string => $contact['tokens']['{contactfield=firstname}'],
                array_column($batchTransport->getMetadatas(), $address)
            );
        }

        $names = [];
        foreach ($this->getMailerMessages() as $message) {
            $this->assertInstanceOf(MauticMessage::class, $message);
            if (in_array($address, array_map(static fn (Address $recipient): string => $recipient->getAddress(), $message->getTo()), true)) {
                preg_match('/Hello (\w+)/', $message->getHtmlBody(), $matches);
                $names[] = $matches[1] ?? '';
            }
        }

        return $names;
    }

    private function createEmailWithCategory(string $name, Category $category): Email
    {
        $email = $this->createEmail($name);
        $email->setCategory($category);

        $this->em->persist($email);
        $this->em->flush();

        return $email;
    }
}
