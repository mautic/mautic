<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\IpLookup;

final class IpwhoLookup extends AbstractRemoteDataLookup
{
    /**
     * Translation key; the configuration UI passes it through the translator.
     */
    public function getAttribution(): string
    {
        return 'mautic.core.ip_lookup.ipwho.attribution';
    }

    protected function shouldPerformLookup(): bool
    {
        if (empty($this->auth)) {
            $this->logger?->warning('IP LOOKUP: IPWho.org needs an API key.');

            return false;
        }

        return true;
    }

    protected function getUrl(): string
    {
        return 'https://api.ipwho.org/ip/'.$this->ip;
    }

    /**
     * @return array<string, string>
     */
    protected function getHeaders(): array
    {
        return ['Authorization' => 'Bearer '.$this->auth];
    }

    protected function parseResponse(mixed $response): void
    {
        $result = json_decode((string) $response, true);

        if (!is_array($result) || true !== ($result['success'] ?? null) || !is_array($result['data'] ?? null)) {
            $this->logger?->warning('IP LOOKUP: IPWho.org returned no data for the IP address.');

            return;
        }

        $location   = $result['data']['geoLocation'] ?? [];
        $timezone   = $result['data']['timezone'] ?? [];
        $connection = $result['data']['connection'] ?? [];

        $this->city         = $location['city'] ?? '';
        $this->region       = $location['region'] ?? '';
        $this->zipcode      = $location['postal_Code'] ?? '';
        $this->country      = $location['country'] ?? '';
        $this->latitude     = $location['latitude'] ?? '';
        $this->longitude    = $location['longitude'] ?? '';
        $this->timezone     = $timezone['time_zone'] ?? '';
        $this->isp          = $connection['isp'] ?? '';
        $this->organization = $connection['org'] ?? '';
    }
}
