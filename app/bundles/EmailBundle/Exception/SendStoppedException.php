<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Exception;

/**
 * An error closed the entity manager during a send, so nobody after it gets the email.
 */
final class SendStoppedException extends \RuntimeException
{
    /**
     * @param array<int, string> $errors           the error message of each contact who failed before the stop, by contact ID
     * @param int[]              $unsentContactIds the contacts without a result
     */
    public function __construct(
        private readonly array $errors,
        private readonly array $unsentContactIds,
        \Throwable $previous,
    ) {
        parent::__construct($previous->getMessage(), 0, $previous);
    }

    /**
     * @return array<int, string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * @return int[]
     */
    public function getUnsentContactIds(): array
    {
        return $this->unsentContactIds;
    }
}
