<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\IpLookup;

use GuzzleHttp\Client;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Psr\Log\LoggerInterface;

abstract class AbstractLookup
{
    public ?string $city = '';

    public ?string $region = '';

    public ?string $zipcode = '';

    public ?string $country = '';

    public string|float|null $latitude = '';

    public string|float|null $longitude = '';

    public ?string $isp = '';

    public ?string $organization = '';

    public ?string $timezone = '';

    public ?string $extra = '';

    /**
     * @var string|null IP Address
     */
    protected $ip;

    /**
     * Return attribution HTML displayed in the configuration UI, or the translation key that holds it.
     *
     * @return string
     */
    abstract public function getAttribution();

    /**
     * Executes the lookup of the IP address.
     */
    abstract protected function lookup(): void;

    public function __construct(
        protected ?string $auth = null,
        protected ?array $config = null,
        protected ?string $cacheDir = null,
        protected ?LoggerInterface $logger = null,
        protected ?Client $client = null,
        protected ?CoreParametersHelper $coreParametersHelper = null,
    ) {
    }

    public function setIpAddress(string $ip): static
    {
        $this->ip = $ip;

        if ($this->shouldPerformLookup()) {
            // Fetch details from the service
            $this->lookup();
        }

        return $this;
    }

    /**
     * Return details of the IP address lookup.
     *
     * @return array<string, mixed>
     */
    public function getDetails(): array
    {
        return [
            'city'         => $this->city,
            'region'       => $this->region,
            'zipcode'      => $this->zipcode,
            'country'      => $this->country,
            'latitude'     => $this->latitude,
            'longitude'    => $this->longitude,
            'isp'          => $this->isp,
            'organization' => $this->organization,
            'timezone'     => $this->timezone,
            'extra'        => $this->extra,
        ];
    }

    /**
     * Whether the details saved from an earlier lookup are enough to not look the same address up again.
     *
     * @param array<string, mixed> $details
     */
    public function hasSufficientDetails(array $details): bool
    {
        return !empty($details['city']);
    }

    protected function shouldPerformLookup(): bool
    {
        return true;
    }
}
