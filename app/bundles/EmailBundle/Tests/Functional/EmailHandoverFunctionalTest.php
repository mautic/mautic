<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Mailer\Handover\EmailHandoverClock;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\Lead;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email as MimeEmail;
use Symfony\Component\Mime\RawMessage;

final class EmailHandoverFunctionalTest extends MauticMysqlTestCase
{
    private const FROZEN_HANDOVER = '2030-01-01 12:00:00';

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

        $clock = self::getContainer()->get(EmailHandoverClock::class);
        $this->assertInstanceOf(EmailHandoverClock::class, $clock);
        $clock->freeze(new \DateTimeImmutable(self::FROZEN_HANDOVER));
    }

    public function testSyncSendWritesDateHandover(): void
    {
        $stat = $this->sendToNewContact();

        $this->assertHandedOverAroundNow($stat);
    }

    public function testQueuedSendWritesDateHandoverAfterConsume(): void
    {
        $stat = $this->sendToNewContact();
        $this->assertNotInstanceOf(\DateTimeInterface::class, $stat->getDateHandover());

        $this->consumeEmailTransport();

        $stat = $this->reloadStat($stat);
        $this->assertHandedOverAroundNow($stat);
    }

    public function testSentMessageUpdatesEachRecipientHashAndKeepsTheFirstTime(): void
    {
        $included  = $this->persistStat('hash-included');
        $fromLead  = $this->persistStat('hash-lead');
        $excluded  = $this->persistStat('hash-excluded');
        $untouched = $this->persistStat('hash-untouched');
        $timed     = $this->persistStat('hash-timed');
        $this->em->flush();

        $repository = $this->em->getRepository(Stat::class);
        $this->assertInstanceOf(StatRepository::class, $repository);
        $repository->markHandedOver([], new \DateTime('2020-01-01 00:00:00'));
        $repository->markHandedOver([''], new \DateTime('2020-01-01 00:00:00'));

        $this->dispatchSent((new MimeEmail())
            ->from('from@example.com')
            ->to('to@example.com')
            ->subject('Reset')
            ->text('Reset'));

        foreach ([$included, $fromLead, $excluded, $untouched, $timed] as $stat) {
            $this->assertNotInstanceOf(\DateTimeInterface::class, $this->reloadStat($stat)->getDateHandover());
        }

        $message = new MauticMessage();
        $message->from('from@example.com');
        $message->to('included@example.com');
        $message->subject('Handover');
        $message->html('<p>Hello</p>');
        $message->updateLeadIdHash('hash-lead');
        $metadata = new \ReflectionProperty(MauticMessage::class, 'metadata');
        $metadata->setValue($message, [
            'blank@example.com'    => ['hashId' => ''],
            'number@example.com'   => ['hashId' => 12],
            'excluded@example.com' => ['hashId' => 'hash-excluded', 'hashIdState' => false],
            'included@example.com' => ['hashId' => 'hash-included'],
        ]);

        $this->dispatchSent($message);

        $includedHandover = $this->reloadStat($included)->getDateHandover();
        $this->assertInstanceOf(\DateTimeInterface::class, $includedHandover);
        $this->assertSame(self::FROZEN_HANDOVER, $includedHandover->format('Y-m-d H:i:s'));
        $this->assertNotInstanceOf(\DateTimeInterface::class, $this->reloadStat($fromLead)->getDateHandover());
        $this->assertNotInstanceOf(\DateTimeInterface::class, $this->reloadStat($excluded)->getDateHandover());
        $this->assertNotInstanceOf(\DateTimeInterface::class, $this->reloadStat($untouched)->getDateHandover());

        $first = new \DateTime('2026-12-08 10:15:00');
        $repository->markHandedOver(['hash-timed'], $first);
        $repository->markHandedOver(
            ['hash-included', 'hash-lead', 'hash-timed', ''],
            new \DateTime('2026-12-08 18:00:00')
        );

        $this->assertSame($includedHandover->format('Y-m-d H:i:s'), $this->reloadStat($included)->getDateHandover()?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 18:00:00', $this->reloadStat($fromLead)->getDateHandover()?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-08 10:15:00', $this->reloadStat($timed)->getDateHandover()?->format('Y-m-d H:i:s'));
        $this->assertNotInstanceOf(\DateTimeInterface::class, $this->reloadStat($excluded)->getDateHandover());
    }

    public function testHandoverTimeIsStoredInUtc(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');

        try {
            $stat = $this->persistStat('hash-utc-'.uniqid());
            $this->em->flush();

            $when       = new \DateTime('2026-12-08 11:00:00');
            $repository = $this->em->getRepository(Stat::class);
            $this->assertInstanceOf(StatRepository::class, $repository);
            $repository->markHandedOver([$stat->getTrackingHash()], $when);

            $table = $this->em->getClassMetadata(Stat::class)->getTableName();
            $raw   = $this->em->getConnection()->fetchOne(
                'SELECT date_handover FROM '.$table.' WHERE tracking_hash = ?',
                [$stat->getTrackingHash()]
            );

            $this->assertSame('2026-12-08 10:00:00', $raw);
            $this->assertSame('2026-12-08 11:00:00', $this->reloadStat($stat)->getDateHandover()?->format('Y-m-d H:i:s'));
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function testAlreadyStampedHashIsNotAppliedToALaterStat(): void
    {
        $stampedHash = 'hash-stamped-'.uniqid();
        $missingHash = 'hash-missing-'.uniqid();

        $stamped = $this->persistStat($stampedHash);
        $stamped->setDateHandover(new \DateTime('2020-01-01 00:00:00'));
        $this->em->flush();

        $message = new MauticMessage();
        $message->from('from@example.com');
        $message->to('included@example.com');
        $message->subject('Handover');
        $message->html('<p>Hello</p>');
        $metadata = new \ReflectionProperty(MauticMessage::class, 'metadata');
        $metadata->setValue($message, [
            'stamped@example.com' => ['hashId' => $stampedHash],
            'missing@example.com' => ['hashId' => $missingHash],
        ]);
        $this->dispatchSent($message);

        $this->assertSame('2020-01-01 00:00:00', $this->reloadStat($stamped)->getDateHandover()?->format('Y-m-d H:i:s'));

        $late = $this->persistStat($missingHash);
        $this->em->flush();
        $this->assertSame(self::FROZEN_HANDOVER, $this->reloadStat($late)->getDateHandover()?->format('Y-m-d H:i:s'));

        $again = $this->persistStat($stampedHash);
        $this->em->flush();
        $this->assertNotInstanceOf(\DateTimeInterface::class, $this->reloadStat($again)->getDateHandover());
    }

    public function testStatInsertedAfterSendStillReceivesHandoverTime(): void
    {
        $hash = 'hash-after-send-'.uniqid();

        $message = new MauticMessage();
        $message->from('from@example.com');
        $message->to('after@example.com');
        $message->subject('Handover');
        $message->html('<p>Hello</p>');
        $message->updateLeadIdHash($hash);
        $this->dispatchSent($message);

        $stat = $this->persistStat($hash);
        $this->em->flush();

        $this->assertHandedOverAroundNow($this->reloadStat($stat));
    }

    public function testWorkerFailureLeavesDateHandoverNull(): void
    {
        $stat = $this->sendToNewContact();
        $this->assertNotInstanceOf(\DateTimeInterface::class, $stat->getDateHandover());

        $this->consumeEmailTransport();

        $stat = $this->reloadStat($stat);
        $this->assertNotInstanceOf(\DateTimeInterface::class, $stat->getDateHandover());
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

    private function assertHandedOverAroundNow(Stat $stat): void
    {
        $sent     = $stat->getDateSent();
        $handover = $stat->getDateHandover();
        $this->assertInstanceOf(\DateTimeInterface::class, $sent);
        $this->assertInstanceOf(\DateTimeInterface::class, $handover);
        $this->assertGreaterThanOrEqual($sent->getTimestamp(), $handover->getTimestamp());
        $this->assertSame(self::FROZEN_HANDOVER, $handover->format('Y-m-d H:i:s'));
    }

    private function persistStat(string $trackingHash): Stat
    {
        $stat = new Stat();
        $stat->setEmailAddress($trackingHash.'@example.com');
        $stat->setTrackingHash($trackingHash);
        $stat->setDateSent(new \DateTime('2026-12-08 09:00:00'));
        $this->em->persist($stat);

        return $stat;
    }

    private function dispatchSent(RawMessage $message): void
    {
        $event = new SentMessageEvent(new SentMessage($message, Envelope::create($message)));
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch($event);
    }
}
