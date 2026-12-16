<?php

declare(strict_types=1);

namespace Mautic\ChannelBundle\Event;

use Mautic\ChannelBundle\Entity\MessageQueue;
use Symfony\Contracts\EventDispatcher\Event;

final class MessageQueueBatchProcessEvent extends Event
{
    /**
     * @param MessageQueue[] $messages
     */
    public function __construct(
        private readonly array $messages,
        private readonly int|string $channel,
        private readonly int $channelId,
    ) {
    }

    public function checkContext(string $channel): bool
    {
        return $channel === $this->channel;
    }

    public function getMessages(): array
    {
        return $this->messages;
    }

    public function getChannel(): int|string
    {
        return $this->channel;
    }

    public function getChannelId(): int
    {
        return $this->channelId;
    }
}
