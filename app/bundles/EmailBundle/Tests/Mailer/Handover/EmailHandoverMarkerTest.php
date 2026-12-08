<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Mailer\Handover;

use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Mailer\Handover\EmailHandoverMarker;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

final class EmailHandoverMarkerTest extends TestCase
{
    public function testWritesUniqueHashesFromMetadataAndLeadHash(): void
    {
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())
            ->method('markHandedOver')
            ->with(['hash-a', 'hash-b'], $this->isInstanceOf(\DateTimeInterface::class));

        $message = new MauticMessage();
        $message->addMetadata('a@example.com', ['hashId' => 'hash-a']);
        $message->addMetadata('b@example.com', ['hashId' => 'hash-a']);
        $message->updateLeadIdHash('hash-b');

        (new EmailHandoverMarker($repository))->markHandedOverFromMessage($message);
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
            ->with(['hash-b'], $this->isInstanceOf(\DateTimeInterface::class));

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
            ->with(['hash-ok'], $this->isInstanceOf(\DateTimeInterface::class));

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
            ->with(['hash-a'], $this->identicalTo($when));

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
