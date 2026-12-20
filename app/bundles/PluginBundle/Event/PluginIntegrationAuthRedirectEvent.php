<?php

declare(strict_types=1);

namespace Mautic\PluginBundle\Event;

use Mautic\PluginBundle\Integration\AbstractIntegration;

final class PluginIntegrationAuthRedirectEvent extends AbstractPluginIntegrationEvent
{
    public function __construct(
        AbstractIntegration $integration,
        private string $authUrl,
    ) {
        $this->integration = $integration;
    }

    public function getAuthUrl(): string
    {
        return $this->authUrl;
    }

    public function setAuthUrl(string $authUrl): void
    {
        $this->authUrl = $authUrl;

        $this->stopPropagation();
    }
}
