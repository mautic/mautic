<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Mailer\Handover;

use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Mailer\Handover\EmailHandoverClock;
use Mautic\EmailBundle\Mailer\Handover\EmailHandoverMarker;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Message;

final class EmailHandoverMarkerTest extends TestCase
{
    public function testWritesUniqueHashesFromMetadata(): void
    {
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())
            ->method('markHandedOver')
            ->with(['hash-a'], $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn(1);

        $message = new MauticMessage();
        $message->addMetadata('a@example.com', ['hashId' => 'hash-a']);
        $message->addMetadata('b@example.com', ['hashId' => 'hash-a']);
        $message->updateLeadIdHash('hash-a');

        (new EmailHandoverMarker($repository))->markHandedOverFromMessage($message);
    }

    public function testWritesTheLeadHashWhenTheMessageHasNoRecipientMetadata(): void
    {
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())
            ->method('markHandedOver')
            ->with(['hash-b'], $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn(1);

        $message = new MauticMessage();
        $message->updateLeadIdHash('hash-b');

        (new EmailHandoverMarker($repository))->markHandedOverFromMessage($message);
    }

    public function testFullBatchDoesNotStampOrRememberTheNextContact(): void
    {
        $when       = new \DateTime('2026-12-08 10:15:00');
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())
            ->method('markHandedOver')
            ->with(['hash-batch'], $this->identicalTo($when))
            ->willReturn(1);

        $marker  = new EmailHandoverMarker($repository);
        $message = $this->messageWith([
            'queued@example.com' => ['hashId' => 'hash-batch'],
        ], 'hash-next');
        $message->text('Hello');
        $marker->attachTrackingHashes($message);

        $header = $message->getHeaders()->get(EmailHandoverMarker::HASH_HEADER);
        $this->assertInstanceOf(UnstructuredHeader::class, $header);
        $this->assertSame('hash-batch', $header->getBody());

        $marker->markHandedOverFromMessage($message, $when);

        $next = new Stat();
        $next->setTrackingHash('hash-next');
        $marker->applyToStat($next);
        $this->assertNotInstanceOf(\DateTimeInterface::class, $next->getDateHandover());

        $queued = new Stat();
        $queued->setTrackingHash('hash-batch');
        $marker->applyToStat($queued);
        $this->assertNotInstanceOf(\DateTimeInterface::class, $queued->getDateHandover());
    }

    public function testLateStatForTheSentBatchDoesNotTakeTheNextContactsTime(): void
    {
        $when       = new \DateTime('2026-12-08 10:15:00');
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())
            ->method('markHandedOver')
            ->with(['hash-batch'], $this->identicalTo($when))
            ->willReturn(0);

        $marker = new EmailHandoverMarker($repository);
        $marker->markHandedOverFromMessage($this->messageWith([
            'queued@example.com' => ['hashId' => 'hash-batch'],
        ], 'hash-next'), $when);

        $late = new Stat();
        $late->setTrackingHash('hash-batch');
        $marker->applyToStat($late);
        $this->assertSame($when, $late->getDateHandover());

        $next = new Stat();
        $next->setTrackingHash('hash-next');
        $marker->applyToStat($next);
        $this->assertNotInstanceOf(\DateTimeInterface::class, $next->getDateHandover());
    }

    public function testSkipsHashWhenNoStatWillBeStored(): void
    {
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->never())->method('markHandedOver');

        $message = $this->messageWith([
            'a@example.com' => ['hashId' => 'hash-a', 'hashIdState' => false],
        ], 'hash-a');

        (new EmailHandoverMarker($repository))->markHandedOverFromMessage($message);
    }

    public function testWritesIncludedHashesAndSkipsExcludedOnes(): void
    {
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())
            ->method('markHandedOver')
            ->with(['hash-b'], $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn(1);

        $message = $this->messageWith([
            'a@example.com' => ['hashId' => 'hash-a', 'hashIdState' => false],
            'b@example.com' => ['hashId' => 'hash-b'],
            'c@example.com' => ['hashId' => 'hash-b'],
        ], 'hash-a');

        (new EmailHandoverMarker($repository))->markHandedOverFromMessage($message);
    }

    public function testSkipsBlankAndNonStringHashes(): void
    {
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())
            ->method('markHandedOver')
            ->with(['hash-ok'], $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn(1);

        $message = $this->messageWith([
            'a@example.com' => ['hashId' => ''],
            'b@example.com' => ['hashId' => 12],
            'c@example.com' => [],
            'd@example.com' => ['hashId' => 'hash-ok'],
        ], '');

        (new EmailHandoverMarker($repository))->markHandedOverFromMessage($message);
    }

    public function testDoesNotQueryWhenAMauticMessageHasNoHash(): void
    {
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->never())->method('markHandedOver');

        (new EmailHandoverMarker($repository))->markHandedOverFromMessage($this->messageWith([], null));
    }

    public function testForwardsTheGivenInstant(): void
    {
        $when       = new \DateTime('2026-12-08 10:15:00');
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())
            ->method('markHandedOver')
            ->with(['hash-a'], $this->identicalTo($when))
            ->willReturn(1);

        $message = new MauticMessage();
        $message->addMetadata('a@example.com', ['hashId' => 'hash-a']);

        (new EmailHandoverMarker($repository))->markHandedOverFromMessage($message, $when);
    }

    public function testIgnoresMessagesThatAreNotMauticMessages(): void
    {
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->never())->method('markHandedOver');

        (new EmailHandoverMarker($repository))->markHandedOverFromMessage(new Email());
    }

    public function testReadsHashesFromTheHeaderOfASignedMessage(): void
    {
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())
            ->method('markHandedOver')
            ->with(['hash-b'], $this->isInstanceOf(\DateTimeInterface::class))
            ->willReturn(1);

        $marker  = new EmailHandoverMarker($repository);
        $message = $this->messageWith([
            'a@example.com' => ['hashId' => 'hash-a', 'hashIdState' => false],
            'b@example.com' => ['hashId' => 'hash-b'],
        ], 'hash-a');
        $message->text('Hello');
        $marker->attachTrackingHashes($message);

        $signed = new Message($message->getHeaders(), $message->getBody());

        $marker->markHandedOverFromMessage($signed);
    }

    public function testAppliesTheTimeWhenTheStatIsInsertedAfterTheSend(): void
    {
        $when       = new \DateTime('2026-12-08 10:15:00');
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())->method('markHandedOver')->willReturn(0);

        $marker  = new EmailHandoverMarker($repository);
        $message = new MauticMessage();
        $message->addMetadata('a@example.com', ['hashId' => 'hash-a']);
        $marker->markHandedOverFromMessage($message, $when);

        $alreadyWritten = new Stat();
        $alreadyWritten->setTrackingHash('hash-a');
        $alreadyWritten->setDateHandover(new \DateTime('2020-01-01 00:00:00'));
        $marker->applyToStat($alreadyWritten);
        $this->assertSame('2020-01-01 00:00:00', $alreadyWritten->getDateHandover()?->format('Y-m-d H:i:s'));

        $late = new Stat();
        $late->setTrackingHash('hash-a');
        $marker->applyToStat($late);
        $this->assertSame($when, $late->getDateHandover());

        $consumed = new Stat();
        $consumed->setTrackingHash('hash-a');
        $marker->applyToStat($consumed);
        $this->assertNotInstanceOf(\DateTimeInterface::class, $consumed->getDateHandover());
    }

    public function testResetForgetsHashesThatWereNotWrittenYet(): void
    {
        $when       = new \DateTime('2026-12-08 10:15:00');
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())->method('markHandedOver')->willReturn(0);

        $marker = new EmailHandoverMarker($repository);
        $marker->markHandedOverFromMessage($this->messageWith([
            'a@example.com' => ['hashId' => 'hash-a'],
            'b@example.com' => ['hashId' => 'hash-b'],
        ], null), $when);

        $beforeReset = new Stat();
        $beforeReset->setTrackingHash('hash-a');
        $marker->applyToStat($beforeReset);
        $this->assertSame($when, $beforeReset->getDateHandover());

        $marker->reset();

        $afterReset = new Stat();
        $afterReset->setTrackingHash('hash-b');
        $marker->applyToStat($afterReset);
        $this->assertNotInstanceOf(\DateTimeInterface::class, $afterReset->getDateHandover());
    }

    public function testUsesTheFrozenClockWhenNoInstantIsGiven(): void
    {
        $when = new \DateTimeImmutable('2030-01-01 12:00:00');
        $clock = new EmailHandoverClock();
        $clock->freeze($when);

        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())
            ->method('markHandedOver')
            ->with(['hash-a'], $this->identicalTo($when))
            ->willReturn(0);

        $marker  = new EmailHandoverMarker($repository, $clock);
        $message = new MauticMessage();
        $message->addMetadata('a@example.com', ['hashId' => 'hash-a']);
        $marker->markHandedOverFromMessage($message);

        $late = new Stat();
        $late->setTrackingHash('hash-a');
        $marker->applyToStat($late);
        $this->assertSame('2030-01-01 12:00:00', $late->getDateHandover()?->format('Y-m-d H:i:s'));
    }

    /**
     * @param array<string, array<string, mixed>> $metadata
     */
    private function messageWith(array $metadata, ?string $leadHash): MauticMessage
    {
        $message  = new MauticMessage();
        $property = new \ReflectionProperty(MauticMessage::class, 'metadata');
        $property->setValue($message, $metadata);
        $message->updateLeadIdHash($leadHash);

        return $message;
    }
}
