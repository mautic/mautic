<?php

declare(strict_types=1);

namespace Mautic\MessengerBundle;

use Mautic\MessengerBundle\DependencyInjection\Compiler\FailedTransportRetryJitterPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class MauticMessengerBundle extends Bundle
{
    /**
     * Adds the compiler pass that gives the failed transport the retry jitter setting.
     */
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new FailedTransportRetryJitterPass());
    }
}
