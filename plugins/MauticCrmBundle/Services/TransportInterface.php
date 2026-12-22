<?php

declare(strict_types=1);

namespace MauticPlugin\MauticCrmBundle\Services;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

interface TransportInterface
{
    public function post(string|UriInterface $uri, array $options): ResponseInterface;

    public function put(string|UriInterface $uri, array $options): ResponseInterface;

    public function get(string|UriInterface $uri, array $options): ResponseInterface;

    public function delete(string|UriInterface $uri, array $options): ResponseInterface;
}
