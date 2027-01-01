<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\StageBundle\Entity\Stage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class RejectedRequestTest extends MauticMysqlTestCase
{
    public function testAnswerNamesEveryRejectedField(): void
    {
        $this->createStage();

        $error = $this->getErrorOfRequest(Request::METHOD_POST, '/api/v2/stages', ['CONTENT_TYPE' => 'application/ld+json'], '{"name": "", "weight": 71}', Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertSame("weight: Another stage with this weight already exists.\nname: A name is required.", $error['message']);
        $this->assertSame(['weight' => ['Another stage with this weight already exists.'], 'name' => ['A name is required.']], $error['details'] ?? null);
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideWrongFormats')]
    public function testAnswerNamesTheSupportedFormats(string $method, array $headers, int $statusCode, string $expectedMessage): void
    {
        $stage = $this->createStage();
        $path  = Request::METHOD_PATCH === $method ? "/api/v2/stages/{$stage->getId()}" : '/api/v2/stages';

        $error = $this->getErrorOfRequest($method, $path, $headers, '{"name": "New stage", "weight": 72}', $statusCode);

        $this->assertSame($headers['CONTENT_TYPE'] ?? null, $this->client->getRequest()->server->get('CONTENT_TYPE'), 'The request has only the given headers.');
        $this->assertSame($expectedMessage, $error['message']);
        $this->assertArrayNotHasKey('details', $error);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, int, string}>
     */
    public static function provideWrongFormats(): iterable
    {
        $contentTypeMessage = 'The Content-Type header is missing or its format is not supported. Supported formats: ';
        $newStageMessage    = $contentTypeMessage.'application/ld+json, application/json, application/vnd.api+json';
        yield 'new stage in a format that is not supported' => [Request::METHOD_POST, ['CONTENT_TYPE' => 'image/png'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $newStageMessage];
        yield 'new stage in HTML, which is only for answers' => [Request::METHOD_POST, ['CONTENT_TYPE' => 'text/html'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $newStageMessage];
        yield 'new stage in an empty format' => [Request::METHOD_POST, ['CONTENT_TYPE' => ''], Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $newStageMessage];
        yield 'new stage in a format that is not valid in JSON' => [Request::METHOD_POST, ['CONTENT_TYPE' => "image/\xFF"], Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $newStageMessage];

        $changedStageMessage = $contentTypeMessage.'application/merge-patch+json, application/vnd.api+json';
        yield 'changed stage in the format of a new one' => [Request::METHOD_PATCH, ['CONTENT_TYPE' => 'application/ld+json'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $changedStageMessage];
        yield 'changed stage without a Content-Type header' => [Request::METHOD_PATCH, [], Response::HTTP_UNSUPPORTED_MEDIA_TYPE, $changedStageMessage];

        $acceptMessage = 'The format in the Accept header is not supported. Supported formats: application/ld+json, application/json, application/vnd.api+json, text/html';
        yield 'answer in a format that is not supported' => [Request::METHOD_POST, ['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'image/png'], Response::HTTP_NOT_ACCEPTABLE, $acceptMessage];
        yield 'answer in a format that is not valid in JSON' => [Request::METHOD_POST, ['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => "image/\xFF"], Response::HTTP_NOT_ACCEPTABLE, $acceptMessage];
        yield 'answer to a changed stage in a format that is not supported' => [Request::METHOD_PATCH, ['CONTENT_TYPE' => 'application/merge-patch+json', 'HTTP_ACCEPT' => 'image/png'], Response::HTTP_NOT_ACCEPTABLE, $acceptMessage];
    }

    public function testAnswerNamesOnlyTheFormatOfTheAddress(): void
    {
        $error = $this->getErrorOfRequest(Request::METHOD_GET, '/api/v2/stages.json', ['HTTP_ACCEPT' => 'application/ld+json'], '', Response::HTTP_NOT_ACCEPTABLE);

        $this->assertSame('The format in the Accept header is not supported. Supported formats: application/json', $error['message']);
    }

    private function createStage(): Stage
    {
        $stage = new Stage();
        $stage->setName('Stage');
        $stage->setWeight(71);
        $this->em->persist($stage);
        $this->em->flush();

        return $stage;
    }

    /**
     * Sends a request to the API and returns the error of the answer.
     *
     * @param array<string, string> $headers
     *
     * @return array{message: string, code: int, type: null, details?: array<string, string[]>}
     */
    private function getErrorOfRequest(string $method, string $path, array $headers, string $content, int $statusCode): array
    {
        $this->client->request($method, $path, [], [], $headers, $content);

        $this->assertResponseStatusCodeSame($statusCode);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($statusCode, $answer['errors'][0]['code']);

        return $answer['errors'][0];
    }
}
