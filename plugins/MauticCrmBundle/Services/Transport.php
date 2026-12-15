<?php

declare(strict_types=1);

namespace MauticPlugin\MauticCrmBundle\Services;

use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

final readonly class Transport implements TransportInterface
{
    public function __construct(
        private Client $client,
    ) {
    }

    public function post(string|UriInterface $uri, array $options = []): ResponseInterface
    {
        return $this->client->request('POST', $uri, $options);
    }

    public function put(string|UriInterface $uri, array $options = []): ResponseInterface
    {
        return $this->client->request('PUT', $uri, $options);
    }

    public function get(string|UriInterface $uri, array $options = []): ResponseInterface
    {
        return $this->client->request('GET', $uri, $options);
    }

    public function delete(string|UriInterface $uri, array $options = []): ResponseInterface
    {
        return $this->client->request('DELETE', $uri, $options);
    }
}
