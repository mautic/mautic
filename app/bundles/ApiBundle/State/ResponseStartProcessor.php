<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\HttpFoundation\Request;

/**
 * Marks the request once its data is read and saved, and only the response is left to build. An error from then on is an
 * error of the server. The priority puts it after the processor of API Platform that saves the data, and before the ones
 * that build the response.
 *
 * @implements ProcessorInterface<mixed, mixed>
 */
#[AsDecorator(
    decorates: 'api_platform.state_processor.main',
    priority: 120
)]
final readonly class ResponseStartProcessor implements ProcessorInterface
{
    public const REQUEST_ATTRIBUTE = '_api_response_started';

    /**
     * @param ProcessorInterface<mixed, mixed> $processor
     */
    public function __construct(
        private ProcessorInterface $processor,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $request = $context['request'] ?? null;
        if ($request instanceof Request) {
            $request->attributes->set(self::REQUEST_ATTRIBUTE, true);
        }

        return $this->processor->process($data, $operation, $uriVariables, $context);
    }
}
