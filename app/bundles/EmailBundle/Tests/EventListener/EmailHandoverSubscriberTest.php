<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\EventListener;

use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\EventListener\EmailHandoverSubscriber;
use Mautic\EmailBundle\Mailer\Handover\EmailHandoverMarker;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\SentMessage;

final class EmailHandoverSubscriberTest extends TestCase
{
    public function testStorageFailureDoesNotFailTheSend(): void
    {
        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())
            ->method('markHandedOver')
            ->willThrowException(new \RuntimeException('database unavailable'));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $message = (new MauticMessage())
            ->from('from@example.com')
            ->to('to@example.com')
            ->subject('Sent')
            ->text('Sent');
        $message->updateLeadIdHash('hash-a');

        $marker = new EmailHandoverMarker($repository);

        $subscriber = new EmailHandoverSubscriber($marker, $logger);
        $subscriber->onSentMessage(new SentMessageEvent(new SentMessage($message, Envelope::create($message))));
    }
}
