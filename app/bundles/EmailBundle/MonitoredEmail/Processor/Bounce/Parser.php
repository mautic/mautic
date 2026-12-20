<?php

namespace Mautic\EmailBundle\MonitoredEmail\Processor\Bounce;

use Mautic\EmailBundle\MonitoredEmail\Exception\BounceNotFound;
use Mautic\EmailBundle\MonitoredEmail\Message;

final readonly class Parser
{
    public function __construct(
        private Message $message,
    ) {
    }

    /**
     * @return string|null
     */
    public function getFailedRecipients()
    {
        return $this->message->xHeaders['x-failed-recipients'] ?? null;
    }

    /**
     * @throws BounceNotFound
     */
    public function parse(): BouncedEmail
    {
        $bouncerAddress = array_find_key($this->message->to, fn($name, $to): bool => str_contains($to, '+bounce'));
        // First parse for a DSN report
        $dsnParser = new DsnParser();
        try {
            $bounce = $dsnParser->getBounce($this->message);
        } catch (BounceNotFound) {
            // DSN report wasn't found so try parsing the body itself
            $bodyParser = new BodyParser();
            $bounce     = $bodyParser->getBounce($this->message, $this->getFailedRecipients());
        }

        $bounce->setBounceAddress($bouncerAddress);

        return $bounce;
    }
}
