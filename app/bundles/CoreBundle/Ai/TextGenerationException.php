<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Ai;

final class TextGenerationException extends \RuntimeException
{
    public static function fromPrevious(\Throwable $previous): self
    {
        return new self('Text generation failed.', 0, $previous);
    }
}
