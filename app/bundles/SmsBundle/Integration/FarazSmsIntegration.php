<?php

declare(strict_types=1);

namespace Mautic\SmsBundle\Integration;

use Mautic\PluginBundle\Integration\AbstractIntegration;

final class FarazSmsIntegration extends AbstractIntegration
{
    protected bool $coreIntegration = true;

    public function getName(): string
    {
        return 'FarazSms';
    }

    public function getDisplayName()
    {
        return 'Faraz SMS';
    }

    public function getDescription()
    {
        return 'mautic.sms.farazsms.description';
    }

    public function getSecretKeys(): array
    {
        return ['password'];
    }

    /**
     * @return array<string, string>
     */
    public function getRequiredKeyFields(): array
    {
        return [
            'username' => 'mautic.sms.farazsms.line_number',
            'password' => 'mautic.sms.farazsms.api_key',
        ];
    }

    public function getAuthenticationType(): string
    {
        return 'none';
    }
}
