<?php

declare(strict_types=1);

namespace Mautic\PluginBundle\Event;

use Mautic\PluginBundle\Integration\AbstractIntegration;

final class PluginIntegrationAuthCallbackUrlEvent extends AbstractPluginIntegrationEvent
{
    public function __construct(
        AbstractIntegration $integration,
        private string $callbackUrl,
    ) {
        $this->integration = $integration;
    }

    public function getCallbackUrl(): string
    {
        return $this->callbackUrl;
    }

    public function setCallbackUrl(string $callbackUrl): void
    {
        $this->callbackUrl = $callbackUrl;

        $this->stopPropagation();
    }
}
