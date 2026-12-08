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

        $message = new MauticMessage();
        $metadata = new \ReflectionProperty(MauticMessage::class, 'metadata');
        $metadata->setValue($message, [
            'a@example.com' => ['hashId' => 'hash-a', 'hashIdState' => false],
        ]);
        $message->updateLeadIdHash('hash-a');

        (new EmailHandoverMarker($repository))->markHandedOverFromMessage($message);
    }

    public function testIgnoresMessagesThatAreNotMauticMessages(): void
    {
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->never())->method('markHandedOver');

        (new EmailHandoverMarker($repository))->markHandedOverFromMessage(new Email());
    }
}
