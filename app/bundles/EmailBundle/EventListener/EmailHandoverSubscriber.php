<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\EventListener;

use Mautic\EmailBundle\Mailer\Handover\EmailHandoverMarker;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\SentMessageEvent;

final class EmailHandoverSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly EmailHandoverMarker $marker,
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
        $this->marker->markHandedOverFromMessage($event->getMessage()->getOriginalMessage());
    }
}
