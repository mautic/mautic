<?php

declare(strict_types=1);

namespace Mautic\MessengerBundle\DependencyInjection\Compiler;

use Mautic\MessengerBundle\Retry\RetryStrategy;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\ExpressionLanguage\Expression;

final class FailedTransportRetryJitterPass implements CompilerPassInterface
{
    public const string FAILED_RETRY_STRATEGY_ID = 'messenger.retry.multiplier_retry_strategy.failed';

    private const int JITTER_ARGUMENT_INDEX = 4;

    /**
     * Gives the failed transport's retry strategy the jitter setting and keeps its other retry values.
     * Symfony builds that strategy only when the failed transport has no retry strategy service of its own.
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::FAILED_RETRY_STRATEGY_ID)) {
            return;
        }

        $container->getDefinition(self::FAILED_RETRY_STRATEGY_ID)->replaceArgument(
            self::JITTER_ARGUMENT_INDEX,
            new Expression(sprintf('service(%s).getJitter()', var_export(RetryStrategy::class, true)))
        );
    }
}
