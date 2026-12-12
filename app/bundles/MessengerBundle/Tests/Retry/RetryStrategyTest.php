<?php

declare(strict_types=1);

namespace Mautic\MessengerBundle\Tests\Retry;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\MessengerBundle\Retry\RetryStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final class RetryStrategyTest extends TestCase
{
    private const int SAMPLE_COUNT = 200;

    public function testIsRetryableStopsAtMaxRetries(): void
    {
        $retryStrategy = $this->createRetryStrategy(['messenger_retry_strategy_max_retries' => 3]);

        $this->assertTrue($retryStrategy->isRetryable($this->createEnvelope(0)));
        $this->assertTrue($retryStrategy->isRetryable($this->createEnvelope(2)));
        $this->assertFalse($retryStrategy->isRetryable($this->createEnvelope(3)));
    }

    public function testWaitingTimeGrowsByMultiplierWithoutJitter(): void
    {
        $retryStrategy = $this->createRetryStrategy(['messenger_retry_strategy_jitter' => 0]);

        $this->assertSame(1000, $retryStrategy->getWaitingTime($this->createEnvelope(0)));
        $this->assertSame(2000, $retryStrategy->getWaitingTime($this->createEnvelope(1)));
        $this->assertSame(4000, $retryStrategy->getWaitingTime($this->createEnvelope(2)));
    }

    public function testWaitingTimeIsCappedByMaxDelay(): void
    {
        $retryStrategy = $this->createRetryStrategy([
            'messenger_retry_strategy_max_delay' => 3000,
            'messenger_retry_strategy_jitter'    => 0,
        ]);

        $this->assertSame(3000, $retryStrategy->getWaitingTime($this->createEnvelope(3)));
    }

    public function testZeroJitterGivesTheSameWaitingTimeEveryTime(): void
    {
        $retryStrategy = $this->createRetryStrategy(['messenger_retry_strategy_jitter' => 0]);

        $this->assertSame([1000], $this->collectDistinctWaitingTimes($retryStrategy, 0));
    }

    public function testJitterSpreadsWaitingTimesWithinItsShare(): void
    {
        $retryStrategy = $this->createRetryStrategy(['messenger_retry_strategy_jitter' => 0.1]);

        $waitingTimes = $this->collectDistinctWaitingTimes($retryStrategy, 0);

        $this->assertGreaterThan(1, count($waitingTimes));
        $this->assertGreaterThanOrEqual(900, min($waitingTimes));
        $this->assertLessThanOrEqual(1100, max($waitingTimes));
    }

    #[DataProvider('jitterSettingProvider')]
    public function testJitterSettingIsKeptBetweenZeroAndOne(float $jitterSetting, float $expectedJitter): void
    {
        $retryStrategy = $this->createRetryStrategy(['messenger_retry_strategy_jitter' => $jitterSetting]);

        $this->assertSame($expectedJitter, $retryStrategy->getJitter());
    }

    /**
     * @return iterable<string, array{float, float}>
     */
    public static function jitterSettingProvider(): iterable
    {
        yield 'below 0' => [-0.5, 0.0];
        yield 'from 0 to 1' => [0.25, 0.25];
        yield 'above 1' => [1.5, 1.0];
    }

    #[DataProvider('outOfRangeJitterProvider')]
    public function testOutOfRangeJitterIsKeptBetweenZeroAndOne(float $jitter, int $shortestWaitingTime, int $longestWaitingTime): void
    {
        $retryStrategy = $this->createRetryStrategy(['messenger_retry_strategy_jitter' => $jitter]);

        $waitingTimes = $this->collectDistinctWaitingTimes($retryStrategy, 0);

        $this->assertGreaterThanOrEqual($shortestWaitingTime, min($waitingTimes));
        $this->assertLessThanOrEqual($longestWaitingTime, max($waitingTimes));
    }

    /**
     * @return iterable<string, array{float, int, int}>
     */
    public static function outOfRangeJitterProvider(): iterable
    {
        yield 'below 0 acts as 0' => [-0.5, 1000, 1000];
        yield 'above 1 acts as 1' => [1.5, 0, 2000];
    }

    /**
     * Returns a RetryStrategy reading the default retry settings, with the given settings replacing them.
     *
     * @param array<string, int|float> $parameters
     */
    private function createRetryStrategy(array $parameters): RetryStrategy
    {
        $parameters += [
            'messenger_retry_strategy_max_retries' => 3,
            'messenger_retry_strategy_delay'       => 1000,
            'messenger_retry_strategy_multiplier'  => 2.0,
            'messenger_retry_strategy_max_delay'   => 0,
            'messenger_retry_strategy_jitter'      => 0.1,
        ];

        $parametersHelper = $this->createMock(CoreParametersHelper::class);
        $parametersHelper->method('get')->willReturnCallback(static fn (string $name) => $parameters[$name] ?? null);

        return new RetryStrategy($parametersHelper);
    }

    /**
     * Returns an envelope that has already been retried the given number of times.
     */
    private function createEnvelope(int $retryCount): Envelope
    {
        $envelope = new Envelope(new \stdClass());

        return 0 === $retryCount ? $envelope : $envelope->with(new RedeliveryStamp($retryCount));
    }

    /**
     * Returns the distinct waiting times of SAMPLE_COUNT envelopes retried the given number of times.
     *
     * @return list<int>
     */
    private function collectDistinctWaitingTimes(RetryStrategy $retryStrategy, int $retryCount): array
    {
        $waitingTimes = [];

        for ($sample = 0; $sample < self::SAMPLE_COUNT; ++$sample) {
            $waitingTimes[] = $retryStrategy->getWaitingTime($this->createEnvelope($retryCount));
        }

        return array_values(array_unique($waitingTimes));
    }
}
