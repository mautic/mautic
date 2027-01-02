<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Helper;

final readonly class EmailAddressLinkMatcher
{
    public function __construct(private MailHashHelper $mailHash)
    {
    }

    public function matchesLink(string $value, string $secretHash, ?string $statEmailAddress = null): bool
    {
        $matchesSecretHash = hash_equals($this->mailHash->getEmailHash($value), $secretHash);
        $normalizedValue   = strtolower($value);
        if (!$matchesSecretHash && $normalizedValue !== $value) {
            $matchesSecretHash = hash_equals($this->mailHash->getEmailHash($normalizedValue), $secretHash);
        }

        $matchesStatEmail = true;
        if (null !== $statEmailAddress) {
            $matchesStatEmail  = strtolower($value) === strtolower($statEmailAddress);
            $matchesSecretHash = $matchesSecretHash
                || hash_equals($this->mailHash->getEmailHash($statEmailAddress), $secretHash);
        }

        return $matchesSecretHash && $matchesStatEmail;
    }
}
