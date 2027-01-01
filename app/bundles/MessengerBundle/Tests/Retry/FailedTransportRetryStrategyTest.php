<?php

declare(strict_types=1);

namespace Mautic\MessengerBundle\Tests\Retry;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\MessengerBundle\Retry\RetryStrategy;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final class FailedTransportRetryStrategyTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        parent::tearDown();

        restore_exception_handler();
    }

    private const int SAMPLE_COUNT = 200;

    public function testFailedTransportRetriesWithTheJitterSettingAndSymfonyRetryValues(): void
    {
        $this->bootKernelWithJitterSetting(0);

        $failedRetryStrategy = $this->getFailedRetryStrategy();

        $this->assertSame(1000, $failedRetryStrategy->getWaitingTime($this->createEnvelope(0)));
        $this->assertSame(2000, $failedRetryStrategy->getWaitingTime($this->createEnvelope(1)));
        $this->assertSame(4000, $failedRetryStrategy->getWaitingTime($this->createEnvelope(2)));
        $this->assertTrue($failedRetryStrategy->isRetryable($this->createEnvelope(2)));
        $this->assertFalse($failedRetryStrategy->isRetryable($this->createEnvelope(3)));
    }

    public function testFailedTransportSpreadsWaitingTimesByTheJitterSetting(): void
    {
        $this->bootKernelWithJitterSetting(0.5);

        $failedRetryStrategy = $this->getFailedRetryStrategy();

        $waitingTimes = [];
        for ($sample = 0; $sample < self::SAMPLE_COUNT; ++$sample) {
            $waitingTimes[] = $failedRetryStrategy->getWaitingTime($this->createEnvelope(0));
        }

        $this->assertGreaterThanOrEqual(500, min($waitingTimes));
        $this->assertLessThanOrEqual(1500, max($waitingTimes));
        $this->assertNotEmpty(array_filter($waitingTimes, static fn (int $waitingTime): bool => $waitingTime < 900 || $waitingTime > 1100));
    }

    /**
     * Boots the kernel with a RetryStrategy whose jitter setting is the given value and whose other retry settings differ from Symfony's.
     */
    private function bootKernelWithJitterSetting(int|float $jitter): void
    {
        self::bootKernel();

        $parametersHelper = $this->createMock(CoreParametersHelper::class);
        $parametersHelper->method('get')->willReturnCallback(static fn (string $name): int|float|null => [
            'messenger_retry_strategy_max_retries' => 8,
            'messenger_retry_strategy_delay'       => 5000,
            'messenger_retry_strategy_multiplier'  => 3.0,
            'messenger_retry_strategy_max_delay'   => 60000,
            'messenger_retry_strategy_jitter'      => $jitter,
        ][$name] ?? null);
        self::getContainer()->set(RetryStrategy::class, new RetryStrategy($parametersHelper));
    }

    /**
     * Returns the retry strategy that Messenger uses for the failed transport.
     */
    private function getFailedRetryStrategy(): RetryStrategyInterface
    {
        $retryStrategyLocator = self::getContainer()->get('messenger.retry_strategy_locator');
        $this->assertInstanceOf(ServiceLocator::class, $retryStrategyLocator);

        $failedRetryStrategy = $retryStrategyLocator->get('failed');
        $this->assertInstanceOf(RetryStrategyInterface::class, $failedRetryStrategy);

        return $failedRetryStrategy;
    }

    /**
     * Returns an envelope that has already been retried the given number of times.
     */
    private function createEnvelope(int $retryCount): Envelope
    {
        $envelope = new Envelope(new \stdClass());

        return 0 === $retryCount ? $envelope : $envelope->with(new RedeliveryStamp($retryCount));
    }
}
