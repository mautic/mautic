<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Form\DataTransformer;

use Symfony\Component\Form\DataTransformerInterface;

/**
 * @implements DataTransformerInterface<int, float|int|string>
 */
final readonly class SecondsConversionTransformer implements DataTransformerInterface
{
    public function __construct(
        private string $viewFormat = 'H',
    ) {
    }

    /**
     * Converts to format.
     *
     * @return int
     */
    public function reverseTransform(mixed $value): mixed
    {
        $value = (int) $value;

        match ($this->viewFormat) {
            'i'     => $value *= 60,
            'H'     => $value *= 3600,
            'd'     => $value *= 86400,
            'm'     => $value *= 2_592_000,
            default => $value,
        };

        return $value;
    }

    /**
     * Converts to seconds.
     *
     * @return float|int
     */
    public function transform(mixed $value): mixed
    {
        $value = (int) $value;

        match ($this->viewFormat) {
            'i'     => $value /= 60,
            'H'     => $value /= 3600,
            'd'     => $value /= 86400,
            'm'     => $value /= 2_592_000,
            default => $value,
        };

        return $value;
    }
}
