<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Model\EmailModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\TransportInterface;

final class EmailQueueUnavailableFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    protected function setUp(): void
    {
        parent::setUp();

        $emailQueue = $this->createStub(TransportInterface::class);
        $emailQueue->method('send')->willThrowException(new TransportException('The queue is unavailable'));
        self::getContainer()->set('messenger.transport.email', $emailQueue);
    }

    public function testSegmentEmailLeavesItsContactsPending(): void
    {
        $segment = $this->createSegment('newsletter', []);
        $this->createListLead($segment, $this->createLead('Ada', 'One', 'ada@example.com'));
        $this->createListLead($segment, $this->createLead('Bob', 'Two', 'bob@example.com'));

        $email = $this->createEmail('Newsletter');
        $email->setEmailType('list');
        $email->setPublishUp(new \DateTime('-1 hour'));
        $email->setContinueSending(true);
        $email->addList($segment);
        $this->em->flush();

        $commandTester = $this->testSymfonyCommand('mautic:broadcasts:send', ['--channel' => 'email', '--id' => $email->getId(), '--limit' => 2]);

        $this->assertMatchesRegularExpression('/Email: Newsletter\s*\|\s*0\s*\|\s*2\s*\|/', $commandTester->getDisplay());
        $this->assertNotCountedAsSent($email);
        $this->assertSame(2, (int) self::getContainer()->get(EmailModel::class)->getPendingLeads($email, null, true));
    }

    public function testCampaignEmailIsScheduledAgain(): void
    {
        $email    = $this->createEmail('Welcome');
        $campaign = $this->createCampaign('Onboarding');
        $contact  = $this->createLead('Ada', 'One', 'ada@example.com');
        $this->em->flush();

        $event = $this->createEvent('Send the welcome email', $campaign, 'email.send', 'action', ['email' => $email->getId()]);
        $this->addContactToCampaign($contact, $campaign);
        $this->em->flush();
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        $this->assertNotCountedAsSent($email);
        $this->em->clear();
        $log = $this->em->getRepository(LeadEventLog::class)->findOneBy(['event' => $event->getId(), 'lead' => $contact->getId()]);
        $this->assertInstanceOf(LeadEventLog::class, $log);
        $this->assertTrue($log->getIsScheduled());
        $this->assertSame('The queue is unavailable', $log->getMetadata()['reason'] ?? null);
    }

    public function testApiReportsTheFailedSend(): void
    {
        $email   = $this->createEmail('Receipt');
        $contact = $this->createLead('Ada', 'One', 'ada@example.com');
        $this->em->flush();

        $this->client->request(Request::METHOD_POST, "/api/emails/{$email->getId()}/contact/{$contact->getId()}/send");

        $this->assertResponseIsSuccessful();
        $this->assertSame(
            ['success' => false, 'failed' => 'The queue is unavailable'],
            json_decode((string) $this->client->getResponse()->getContent(), true)
        );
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
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT download_count FROM '.MAUTIC_TABLE_PREFIX.'assets WHERE id = ?', [$asset->getId()]));
    }

    private function assertNotCountedAsSent(Email $email): void
    {
        $this->assertSame(0, $this->em->getRepository(Stat::class)->count(['email' => $email->getId()]));
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT sent_count FROM '.MAUTIC_TABLE_PREFIX.'emails WHERE id = ?', [$email->getId()]));
    }
}
