<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\Lead;

final class EmailHandoverFunctionalTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams['email_frequency_number']               = 0;
        $this->configParams['messenger_retry_strategy_max_retries'] = 0;
        $this->configParams['messenger_retry_strategy_delay']       = 0;
        // Serialize like a real queue. The plain in-memory transport keeps the live message,
        // which Mautic clears after it has been queued.
        $this->configParams['messenger_dsn_email'] = 'in-memory://default?serialize=true';

        if ('testSyncSendWritesDateHandover' === $this->name()) {
            $this->configParams['messenger_dsn_email'] = 'sync://';
        }

        if ('testWorkerFailureLeavesDateHandoverNull' === $this->name()) {
            $this->configParams['mailer_dsn'] = 'smtp://127.0.0.1:1?timeout=1';
        }

        parent::setUp();
    }

    public function testSyncSendWritesDateHandover(): void
    {
        $stat = $this->sendToNewContact();

        $this->assertInstanceOf(\DateTimeInterface::class, $stat->getDateHandover());
    }

    public function testQueuedSendWritesDateHandoverAfterConsume(): void
    {
        $stat = $this->sendToNewContact();
        $this->assertNull($stat->getDateHandover());

        $this->consumeEmailTransport();

        $stat = $this->reloadStat($stat);
        $this->assertInstanceOf(\DateTimeInterface::class, $stat->getDateHandover());
    }

    public function testWorkerFailureLeavesDateHandoverNull(): void
    {
        $stat = $this->sendToNewContact();
        $this->assertNull($stat->getDateHandover());

        $this->consumeEmailTransport();

        $stat = $this->reloadStat($stat);
        $this->assertNull($stat->getDateHandover());
    }

    private function sendToNewContact(): Stat
    {
        $lead = new Lead();
        $lead->setEmail('handover-'.uniqid('', true).'@example.com');
        $this->em->persist($lead);

        $email = new Email();
        $email->setName('Handover');
        $email->setSubject('Handover');
        $email->setIsPublished(true);
        $email->setCustomHtml('<p>Hello</p>');
        $this->em->persist($email);
        $this->em->flush();

        /** @var EmailModel $emailModel */
        $emailModel = self::getContainer()->get(EmailModel::class);
        $emailModel->sendEmail($email, [[
            'id'        => $lead->getId(),
            'email'     => $lead->getEmail(),
            'firstname' => 'Ada',
            'lastname'  => 'Lovelace',
        ]]);

        $stat = $this->em->getRepository(Stat::class)->findOneBy(['emailAddress' => $lead->getEmail()]);
        $this->assertInstanceOf(Stat::class, $stat);

        return $this->reloadStat($stat);
    }

    private function reloadStat(Stat $stat): Stat
    {
        $id = $stat->getId();
        $this->em->clear();

        $reloaded = $this->em->find(Stat::class, $id);
        $this->assertInstanceOf(Stat::class, $reloaded);

        return $reloaded;
    }

    private function consumeEmailTransport(): void
    {
        $this->testSymfonyCommand('messenger:consume', [
            'receivers'    => ['email'],
            '--limit'      => 1,
            '--time-limit' => 10,
        ]);
    }
}
