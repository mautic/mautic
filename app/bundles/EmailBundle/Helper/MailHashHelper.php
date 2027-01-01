<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;

final readonly class MailHashHelper
{
    private const string FORWARD_KEY_CONTEXT = 'mautic.email_forward';

    public function __construct(
        private CoreParametersHelper $coreParametersHelper,
    ) {
    }

    public function getEmailHash(string $email): string
    {
        $secret = $this->coreParametersHelper->get('secret_key');

        return self::getEmailHashForSecret($email, $secret);
    }

    /**
     * Signs the link to the copy of an email that its recipients pass on. It is made from the email alone, so it
     * is the same for every recipient and says nothing about who passed it on.
     */
    public function getForwardHash(int $emailId): string
    {
        // A key of its own, so this signature can never be taken for the hash of an email address
        $key = hash_hmac('sha256', self::FORWARD_KEY_CONTEXT, (string) $this->coreParametersHelper->get('secret_key'));

        return hash_hmac('sha256', (string) $emailId, $key);
    }

    public static function getEmailHashForSecret(string $email, string $secret): string
    {
        return hash_hmac('sha256', $email, $secret);
    }
}
