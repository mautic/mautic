<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Ai;

interface TextGeneratorInterface
{
    /**
     * @param non-empty-string $model
     *
     * @throws TextGenerationException
     */
    public function generate(string $model, string $instructions, string $prompt): string;
}
