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
        private int|string $channel,
        private int $channelId,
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

    /**
     * @return mixed
     */
    public function getChannel()
    {
        return $this->channel;
    }

    /**
     * @return mixed
     */
    public function getChannelId()
    {
        return $this->channelId;
    }
}
