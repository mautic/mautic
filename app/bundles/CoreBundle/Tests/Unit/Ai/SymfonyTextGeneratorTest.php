<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Ai;

use Mautic\CoreBundle\Ai\SymfonyTextGenerator;
use Mautic\CoreBundle\Ai\TextGenerationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Exception\UnexpectedResultTypeException;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\HttpClient\Exception\TransportException;

final class SymfonyTextGeneratorTest extends TestCase
{
    private const string MODEL = 'test-model';

    public function testReturnsTextUsingTheSelectedModelAndSeparateMessageRoles(): void
    {
        $platform = MockPlatformFactory::createPlatform(static function (Model $model, array|string $payload): string {
            self::assertSame(self::MODEL, $model->getName());
            self::assertSame([
                'messages' => [
                    ['role' => 'system', 'content' => 'Rewrite the subject line.'],
                    ['role' => 'user', 'content' => 'News from the team'],
                ],
                'model' => self::MODEL,
            ], $payload);

            return 'What the team has been working on';
        });

        $generator = new SymfonyTextGenerator($platform);

        $this->assertSame('What the team has been working on', $generator->generate(self::MODEL, 'Rewrite the subject line.', 'News from the team'));
    }

    #[DataProvider('failureProvider')]
    public function testReportsFailuresAsATextGenerationException(\Closure $response, string $cause): void
    {
        $generator = new SymfonyTextGenerator(MockPlatformFactory::createPlatform($response));

        try {
            $generator->generate(self::MODEL, 'Give a short answer.', 'What is new?');
            $this->fail('The failure was not reported.');
        } catch (TextGenerationException $exception) {
            $this->assertInstanceOf($cause, $exception->getPrevious());
        }
    }

    /**
     * @return iterable<string, array{\Closure, class-string<\Throwable>}>
     */
    public static function failureProvider(): iterable
    {
        yield 'result that is not text' => [
            static fn (): ObjectResult => new ObjectResult(['answer' => 'Not plain text']),
            UnexpectedResultTypeException::class,
        ];

        yield 'connection failure' => [
            static fn (): never => throw new TransportException('Connection timed out'),
            TransportException::class,
        ];
    }
}
