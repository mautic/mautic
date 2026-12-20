<?php

namespace Mautic\CoreBundle\IpLookup;

use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;

abstract class AbstractRemoteDataLookup extends AbstractLookup
{
    /**
     * Method to use when communicating with the service.
     *
     * @var string
     */
    protected $method = 'get';

    /**
     * Get the URL to fetch data from.
     *
     * @return mixed
     */
    abstract protected function getUrl();

    /**
     * @return mixed
     */
    abstract protected function parseResponse(mixed $response);

    /**
     * @return array<string, mixed>
     */
    protected function getHeaders(): array
    {
        return [];
    }

    /**
     * @return array{}
     */
    protected function getParameters(): array
    {
        return [];
    }

    /**
     * Fetch data from lookup service.
     */
    protected function lookup(): void
    {
        $url = $this->getUrl();

        try {
            $response = ('post' == $this->method) ?
                $this->client->post($url, [
                    RequestOptions::FORM_PARAMS => $this->getParameters(),
                    RequestOptions::HEADERS     => $this->getHeaders(),
                    RequestOptions::TIMEOUT     => 10,
                ]) :
                $this->client->get($url, [
                    RequestOptions::HEADERS => $this->getHeaders(),
                    RequestOptions::TIMEOUT => 10,
                ]);

            $this->parseResponse($response->getBody());
        } catch (GuzzleException $guzzleException) {
            if ($this->logger) {
                $this->logger->warning('IP LOOKUP: '.$guzzleException->getMessage());
            }
        }
    }
}
