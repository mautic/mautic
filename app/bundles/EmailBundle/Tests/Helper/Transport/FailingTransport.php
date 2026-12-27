<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Helper\Transport;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/**
 * Rejects the emails to some addresses. It accepts everything after 20 emails, so that a send that never stops trying ends too.
 */
final class FailingTransport extends AbstractTransport
{
    /**
     * @var array<string, AbstractTransport>
     */
    private array $transports = []; // @phpstan-ignore-line

    /**
     * @var string[]
     */
    public array $recipients = [];

    /**
     * @param string[] $failingAddresses
     */
    public function __construct(
        private readonly array $failingAddresses,
    ) {
        parent::__construct();

        $this->transports['main'] = $this;
    }

    public function __toString(): string
    {
        return 'failing://';
    }

    protected function doSend(SentMessage $message): void
    {
        $address            = $message->getEnvelope()->getRecipients()[0]->getAddress();
        $this->recipients[] = $address;

        if (count($this->recipients) <= 20 && in_array($address, $this->failingAddresses, true)) {
            throw new TransportException('The mail server is down.');
        }
    }
}
