<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Controller\Api;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ListApiControllerRebuildIntervalTest extends MauticMysqlTestCase
{
    public function testTheIntervalInVersion1(): void
    {
        $segment = $this->requestVersion1(Request::METHOD_POST, '/api/segments/new', ['name' => 'Segment', 'rebuildIntervalMinutes' => 30], Response::HTTP_CREATED)['list'];
        $this->assertSame(30, $segment['rebuildIntervalMinutes']);

        $editUrl = "/api/segments/{$segment['id']}/edit";

        $segment = $this->requestVersion1(Request::METHOD_PATCH, $editUrl, ['name' => 'Renamed'])['list'];
        $this->assertSame(30, $segment['rebuildIntervalMinutes']);

        $response = $this->requestVersion1(Request::METHOD_PATCH, $editUrl, ['rebuildIntervalMinutes' => 5], Response::HTTP_BAD_REQUEST);
        $this->assertStringContainsString('Use a rebuild interval from 15 to 1440 minutes, or leave it empty.', (string) $response['errors'][0]['message']);

        $segment = $this->requestVersion1(Request::METHOD_PATCH, $editUrl, ['rebuildIntervalMinutes' => null])['list'];
        $this->assertNull($segment['rebuildIntervalMinutes']);
    }

    public function testTheIntervalInVersion2(): void
    {
        $segment = $this->requestVersion2(Request::METHOD_POST, '/api/v2/segments', [
            'name'                   => 'Segment',
            'publicName'             => 'Segment',
            'alias'                  => 'segment',
            'rebuildIntervalMinutes' => 30,
        ], Response::HTTP_CREATED);
        $this->assertSame(30, $segment['rebuildIntervalMinutes']);

        $url = "/api/v2/segments/{$segment['id']}";

        $segment = $this->requestVersion2(Request::METHOD_PATCH, $url, ['name' => 'Renamed']);
        $this->assertSame(30, $segment['rebuildIntervalMinutes']);

        $this->requestVersion2(Request::METHOD_PATCH, $url, ['rebuildIntervalMinutes' => 5], Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->em->clear();
        $this->assertSame(30, $this->requestVersion2(Request::METHOD_GET, $url)['rebuildIntervalMinutes']);

        $segment = $this->requestVersion2(Request::METHOD_PATCH, $url, ['rebuildIntervalMinutes' => null]);
        $this->assertNull($segment['rebuildIntervalMinutes'] ?? null);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function requestVersion1(string $method, string $url, array $payload, int $expectedStatusCode = Response::HTTP_OK): array
    {
        $this->client->request($method, $url, $payload);

        return $this->getResponseData($expectedStatusCode);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function requestVersion2(string $method, string $url, array $payload = [], int $expectedStatusCode = Response::HTTP_OK): array
    {
        $this->client->request($method, $url, [], [], [
            'CONTENT_TYPE' => Request::METHOD_PATCH === $method ? 'application/merge-patch+json' : 'application/ld+json',
            'HTTP_ACCEPT'  => 'application/ld+json',
        ], json_encode($payload, JSON_THROW_ON_ERROR));

        return $this->getResponseData($expectedStatusCode);
    }

    /**
     * @return array<string, mixed>
     */
    private function getResponseData(int $expectedStatusCode): array
    {
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertSame($expectedStatusCode, $this->client->getResponse()->getStatusCode(), $content);

        return json_decode($content, true, 512, JSON_THROW_ON_ERROR);
    }
}
