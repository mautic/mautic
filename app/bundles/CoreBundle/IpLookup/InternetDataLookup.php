<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\IpLookup;

final class InternetDataLookup extends AbstractRemoteDataLookup
{
    public function getAttribution(): string
    {
        return '<a href="https://internetdata.io/" target="_blank">InternetData</a> needs a free API key from <a href="https://app.internetdata.io/" target="_blank">app.internetdata.io</a>. See its <a href="https://internetdata.io/terms" target="_blank">terms</a> and <a href="https://internetdata.io/privacy" target="_blank">privacy policy</a>.';
    }

    protected function shouldPerformLookup(): bool
    {
        if (empty($this->auth)) {
            $this->logger?->warning('IP LOOKUP: InternetData needs an API key.');

            return false;
        }

        return true;
    }

    protected function getUrl(): string
    {
        return 'https://api.internetdata.io/'.rawurlencode((string) $this->ip);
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
        $data = json_decode((string) $response, true);

        if (!is_array($data)) {
            return;
        }

        $location = is_array($data['location'] ?? null) ? $data['location'] : [];

        $this->country   = $location['country_name'] ?? '';
        $this->region    = $location['region'] ?? '';
        $this->city      = $location['city'] ?? '';
        $this->zipcode   = $location['postal_code'] ?? '';
        $this->latitude  = $location['latitude'] ?? '';
        $this->longitude = $location['longitude'] ?? '';
        $this->timezone  = $location['timezone'] ?? '';

        // The network that announces the address, and the company that uses it, which only a key's full answers carry
        $this->isp          = $data['asn']['name'] ?? '';
        $this->organization = $data['company']['name'] ?? '';
    }
}
