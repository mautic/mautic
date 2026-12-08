<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\EventListener;

use Mautic\EmailBundle\Mailer\Handover\EmailHandoverMarker;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\SentMessageEvent;

final class EmailHandoverSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly EmailHandoverMarker $marker,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            SentMessageEvent::class => 'onSentMessage',
        ];
    }

    public function onSentMessage(SentMessageEvent $event): void
    {
        try {
            $this->marker->markHandedOverFromMessage($event->getMessage()->getOriginalMessage());
        } catch (\Throwable $exception) {
            $this->logger->error('Email handover time could not be stored.', ['exception' => $exception]);
        }
    }
}
