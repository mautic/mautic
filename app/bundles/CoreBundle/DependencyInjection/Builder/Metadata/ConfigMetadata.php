<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\DependencyInjection\Builder\Metadata;

use Mautic\CoreBundle\DependencyInjection\Builder\BundleMetadata;

final class ConfigMetadata
{
    private array $ipLookupServices = [];

    public function __construct(
        private readonly BundleMetadata $metadata,
    ) {
    }

    public function build(): void
    {
        $directory = $this->metadata->getDirectory();

        // Check for a single config file
        if (!file_exists($directory.'/Config/config.php')) {
            return;
        }

        $config = include $directory.'/Config/config.php';

        if (!is_array($config)) {
            return;
        }

        if (is_array($config['ip_lookup_services'] ?? null)) {
            $this->ipLookupServices = array_merge($this->ipLookupServices, $config['ip_lookup_services']);
        }

        if (is_array($config['parameters'] ?? null)) {
            $config['parameters'] = $this->encodeParameters($config['parameters']);
        }

        $this->metadata->setConfig($config);
    }

    public function getIpLookupServices(): array
    {
        return $this->ipLookupServices;
    }

    /**
     *  Encodes percent signs so they are not compiled in the container.
     */
    private function encodeParameters(mixed $valueToEncode): mixed
    {
        if (is_array($valueToEncode)) {
            foreach ($valueToEncode as $key => $value) {
                $valueToEncode[$key] = $this->encodeParameters($value);
            }

            return $valueToEncode;
        }

        return is_string($valueToEncode) ? str_replace('%', '%%', $valueToEncode) : $valueToEncode;
    }
}
