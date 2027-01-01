<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\PointBundle\Entity\Point;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class InvalidRequestTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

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

    /**
     * JSON has no value for NAN, so the request is right and the response cannot be built.
     */
    #[DataProvider('provideRequestsWithAResponse')]
    public function testResponseThatCannotBeBuiltIsAServerError(string $method, string $contentType, string $content): void
    {
        $pointAction = new Point();
        $pointAction->setName('Point action');
        $pointAction->setType('page.hit');
        $pointAction->setDelta(1);
        $pointAction->setProperties(['page_hits' => NAN]);
        $this->em->persist($pointAction);
        $this->em->flush();
        $this->em->clear();

        $this->client->request($method, '/api/v2/points/'.$pointAction->getId(), [], [], ['CONTENT_TYPE' => $contentType], $content);

        $this->assertResponseStatusCodeSame(Response::HTTP_INTERNAL_SERVER_ERROR);
        $this->assertSame($this->getGeneralMessage(Response::HTTP_INTERNAL_SERVER_ERROR), $this->getErrorMessage());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideRequestsWithAResponse(): iterable
    {
        yield 'read' => [Request::METHOD_GET, 'application/ld+json', ''];
        yield 'change' => [Request::METHOD_PATCH, 'application/merge-patch+json', '{"name": "New name"}'];
    }

    public function testMessageOfABadRequestOutsideTheApiIsNotShown(): void
    {
        $company = $this->createCompany('Company', 'company@mautic.test');
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/s/companies/company/export/'.$company->getId().'?filetype=unknown', [], [], ['HTTP_ACCEPT' => 'application/json']);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertSame($this->getGeneralMessage(Response::HTTP_BAD_REQUEST), $this->getErrorMessage());
    }

    public function testOriginalErrorOfAnInvalidRequestIsLogged(): void
    {
        $logger = self::getContainer()->get(LoggerInterface::class);
        $this->assertInstanceOf(Logger::class, $logger);
        $logHandler = new TestHandler();
        $logger->pushHandler($logHandler);

        $this->client->request(Request::METHOD_POST, '/api/v2/stages', [], [], ['CONTENT_TYPE' => 'application/ld+json'], '{"name": ');

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $records = array_values(array_filter($logHandler->getRecords(), static fn (LogRecord $record): bool => str_contains($record->message, 'Syntax error')));
        $this->assertCount(1, $records);
        $this->assertSame(Level::Error, $records[0]->level);
        $this->assertInstanceOf(NotEncodableValueException::class, $records[0]->context['exception']);
    }

    private function getErrorMessage(): string
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['errors'][0]['message'];
    }

    private function getGeneralMessage(int $statusCode): string
    {
        return self::getContainer()->get(TranslatorInterface::class)->trans('mautic.core.error.generic', ['%code%' => $statusCode]);
    }
}
