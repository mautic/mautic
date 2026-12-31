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
        $stage = new Stage();
        $stage->setName('Stage');
        $stage->setWeight(71);
        $this->em->persist($stage);
        $this->em->flush();

        $error = $this->getErrorOfNewStage(['CONTENT_TYPE' => 'application/ld+json'], '{"name": "", "weight": 71}', Response::HTTP_UNPROCESSABLE_ENTITY);

        $this->assertSame("weight: Another stage with this weight already exists.\nname: A name is required.", $error['message']);
        $this->assertSame(['weight' => ['Another stage with this weight already exists.'], 'name' => ['A name is required.']], $error['details'] ?? null);
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideWrongFormats')]
    public function testAnswerNamesTheSupportedFormats(array $headers, int $statusCode): void
    {
        $error = $this->getErrorOfNewStage($headers, '{"name": "Stage", "weight": 71}', $statusCode);

        $this->assertStringContainsString('image/png', $error['message']);
        $this->assertStringContainsString('application/ld+json', $error['message']);
        $this->assertArrayNotHasKey('details', $error);
    }

    /**
     * @return iterable<string, array{array<string, string>, int}>
     */
    public static function provideWrongFormats(): iterable
    {
        yield 'format of the request' => [['CONTENT_TYPE' => 'image/png'], Response::HTTP_UNSUPPORTED_MEDIA_TYPE];
        yield 'format of the answer' => [['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'image/png'], Response::HTTP_NOT_ACCEPTABLE];
    }

    /**
     * Sends a new stage to the API and returns the error of the answer.
     *
     * @param array<string, string> $headers
     *
     * @return array{message: string, code: int, type: null, details?: array<string, string[]>}
     */
    private function getErrorOfNewStage(array $headers, string $content, int $statusCode): array
    {
        $this->client->request(Request::METHOD_POST, '/api/v2/stages', [], [], $headers, $content);

        $this->assertResponseStatusCodeSame($statusCode);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($statusCode, $answer['errors'][0]['code']);

        return $answer['errors'][0];
    }
}
