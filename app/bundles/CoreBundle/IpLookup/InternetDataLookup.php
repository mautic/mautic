<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\IpLookup;

final class InternetDataLookup extends AbstractRemoteDataLookup
{
    public function getAttribution(): string
    {
        return 'mautic.core.ip_lookup.internetdata.attribution';
    }

    /**
     * A free key answers the country without a city, so a saved country is enough. Otherwise every
     * visit from the same address would spend another lookup of the key's quota.
     */
    public function hasSufficientDetails(array $details): bool
    {
        return !empty($details['country']) || parent::hasSufficientDetails($details);
    }

    protected function shouldPerformLookup(): bool
    {
        if (empty($this->auth)) {
            $this->logger?->warning('IP LOOKUP: InternetData needs an API key.');

            return false;
        }

        return true;
    }

    protected function lookup(): void
    {
        // The service instance is reused, so a failed lookup must not keep the previous address's details
        $this->setDetails([]);

        parent::lookup();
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

        if (is_array($data)) {
            $this->setDetails($data);
        }
    }

    /**
     * @param array<mixed> $data a decoded answer, or an empty array to clear every detail
     */
    private function setDetails(array $data): void
    {
        $location = $this->section($data, 'location');

        $this->country   = $this->text($location, 'country_name');
        $this->region    = $this->text($location, 'region');
        $this->city      = $this->text($location, 'city');
        $this->zipcode   = $this->text($location, 'postal_code');
        $this->latitude  = $this->coordinate($location, 'latitude', 90);
        $this->longitude = $this->coordinate($location, 'longitude', 180);
        $this->timezone  = $this->text($location, 'timezone');

        // The network that announces the address, and the company that uses it, which only a paid plan's key answers
        $this->isp          = $this->text($this->section($data, 'asn'), 'name');
        $this->organization = $this->text($this->section($data, 'company'), 'name');
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private function section(array $data, string $key): array
    {
        return is_array($data[$key] ?? null) ? $data[$key] : [];
    }

    /**
     * @param array<mixed> $data
     */
    private function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /**
     * A number too large for a float decodes to infinity, which the saved details could not be encoded with.
     *
     * @param array<mixed> $data
     */
    private function coordinate(array $data, string $key, int $limit): string|float
    {
        $value = $data[$key] ?? null;

        return (is_int($value) || is_float($value)) && abs($value) <= $limit ? (float) $value : '';
    }
}
