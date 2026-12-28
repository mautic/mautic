<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Ai;

use Symfony\AI\Platform\Exception\ExceptionInterface as PlatformException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

/**
 * @internal
 */
#[Exclude]
final readonly class SymfonyTextGenerator implements TextGeneratorInterface
{
    public function __construct(
        private PlatformInterface $platform,
    ) {
    }

    public function generate(string $model, string $instructions, string $prompt): string
    {
        $messages = new MessageBag(Message::forSystem($instructions), Message::ofUser($prompt));

        try {
            return $this->platform->invoke($model, $messages)->asText();
        } catch (PlatformException|HttpClientException $exception) {
            throw TextGenerationException::fromPrevious($exception);
        }
    }
}
