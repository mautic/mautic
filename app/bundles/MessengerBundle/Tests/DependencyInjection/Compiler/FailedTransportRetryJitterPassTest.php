<?php

declare(strict_types=1);

namespace Mautic\MessengerBundle\Tests\DependencyInjection\Compiler;

use Mautic\MessengerBundle\DependencyInjection\Compiler\FailedTransportRetryJitterPass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\ExpressionLanguage\Expression;

final class FailedTransportRetryJitterPassTest extends TestCase
{
    public function testFailedRetryStrategyTakesTheJitterSettingAndKeepsItsOtherValues(): void
    {
        $container = new ContainerBuilder();
        $container->setDefinition(
            FailedTransportRetryJitterPass::FAILED_RETRY_STRATEGY_ID,
            (new ChildDefinition('messenger.retry.abstract_multiplier_retry_strategy'))
                ->replaceArgument(0, 5)
                ->replaceArgument(1, 500)
                ->replaceArgument(2, 3.0)
                ->replaceArgument(3, 60000)
                ->replaceArgument(4, 0.1)
        );

        (new FailedTransportRetryJitterPass())->process($container);

        $failedRetryStrategy = $container->getDefinition(FailedTransportRetryJitterPass::FAILED_RETRY_STRATEGY_ID);
        $this->assertSame(5, $failedRetryStrategy->getArgument(0));
        $this->assertSame(500, $failedRetryStrategy->getArgument(1));
        $this->assertEqualsWithDelta(3.0, $failedRetryStrategy->getArgument(2), PHP_FLOAT_EPSILON);
        $this->assertSame(60000, $failedRetryStrategy->getArgument(3));

        $jitter = $failedRetryStrategy->getArgument(4);
        $this->assertInstanceOf(Expression::class, $jitter);
        $this->assertSame("service('Mautic\\\\MessengerBundle\\\\Retry\\\\RetryStrategy').getJitter()", (string) $jitter);
    }

    public function testFailedTransportWithItsOwnRetryServiceIsLeftAlone(): void
    {
        $container = new ContainerBuilder();

        (new FailedTransportRetryJitterPass())->process($container);

        $this->assertFalse($container->hasDefinition(FailedTransportRetryJitterPass::FAILED_RETRY_STRATEGY_ID));
    }
}
