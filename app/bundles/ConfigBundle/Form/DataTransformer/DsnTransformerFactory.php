<?php

declare(strict_types=1);

namespace Mautic\ConfigBundle\Form\DataTransformer;

use Mautic\ConfigBundle\Form\Type\EscapeTransformer;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Symfony\Component\Form\DataTransformerInterface;

class DsnTransformerFactory
{
    public function __construct(
        private readonly CoreParametersHelper $coreParametersHelper,
        private readonly EscapeTransformer $escapeTransformer,
    ) {
    }

    /**
     * @param DataTransformerInterface<\Mautic\CoreBundle\Helper\Dsn\Dsn, \Mautic\CoreBundle\Helper\Dsn\Dsn>|null $credentialTransformer
     */
    public function create(string $configKey, bool $allowEmpty, ?DataTransformerInterface $credentialTransformer = null): DsnTransformer
    {
        return new DsnTransformer($this->coreParametersHelper, $this->escapeTransformer, $configKey, $allowEmpty, $credentialTransformer);
    }
}
