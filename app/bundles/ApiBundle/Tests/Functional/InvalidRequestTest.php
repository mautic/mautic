<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class InvalidRequestTest extends MauticMysqlTestCase
{
    #[DataProvider('provideInvalidRequests')]
    public function testInvalidRequestIsABadRequest(string $method, string $path, string $contentType, string $content, string $expectedMessage): void
    {
        $this->client->request($method, $path, [], [], ['CONTENT_TYPE' => $contentType], $content);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertSame(
            ['errors' => [['message' => $expectedMessage, 'code' => Response::HTTP_BAD_REQUEST, 'type' => null]]],
            json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function provideInvalidRequests(): iterable
    {
        yield 'broken JSON' => [Request::METHOD_POST, '/api/v2/stages', 'application/ld+json', '{"name": ', 'Syntax error'];
        yield 'broken JSON, rejected before API Platform reads it' => [Request::METHOD_POST, '/api/v2/stages', 'application/json', '{"name": ', 'Invalid json message received'];
        yield 'broken JSON in the v1 API' => [Request::METHOD_POST, '/api/stages/new', 'application/json', '{"name": ', 'Invalid json message received'];
        yield 'text in place of a number' => [Request::METHOD_POST, '/api/v2/stages', 'application/ld+json', '{"name": "Stage", "weight": "text"}', 'The type of the "weight" attribute must be "int", "string" given.'];
        yield 'unknown category' => [Request::METHOD_POST, '/api/v2/stages', 'application/ld+json', '{"name": "Stage", "weight": 71, "category": "/api/v2/categories/999999"}', 'Item not found for "/api/v2/categories/999999".'];
        yield 'page that does not exist' => [Request::METHOD_GET, '/api/v2/stages?page=0', 'application/ld+json', '', 'Page should not be less than 1'];
    }

    public function testRejectedValueIsUnprocessable(): void
    {
        $this->client->request(Request::METHOD_POST, '/api/v2/stages', [], [], ['CONTENT_TYPE' => 'application/ld+json'], '{"name": "", "weight": 71}');

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
