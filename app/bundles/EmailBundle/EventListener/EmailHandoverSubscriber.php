<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\EventListener;

use Mautic\EmailBundle\Mailer\Handover\EmailHandoverMarker;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\SentMessageEvent;

final readonly class EmailHandoverSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private EmailHandoverMarker $marker,
        private LoggerInterface $logger,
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
