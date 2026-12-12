<?php

declare(strict_types=1);

namespace Mautic\MessengerBundle\Tests\Form\Type;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

final class ConfigTypeTest extends MauticMysqlTestCase
{
    private const string MULTIPLIER_FIELD = 'config[messengerconfig][messenger_retry_strategy_multiplier]';

    /**
     * The multiplier uses GreaterThanOrEqual(1); the other retry fields use
     * GreaterThanOrEqual(0), so this exact message is unique to the multiplier.
     */
    private const string MIN_MULTIPLIER_ERROR = 'greater than or equal to 1';

    private const string JITTER_FIELD = 'config[messengerconfig][messenger_retry_strategy_jitter]';

    private const string JITTER_RANGE_ERROR = 'should be between 0 and 1';

    private const string BLANK_ERROR = 'should not be blank';

    /**
     * Regression for https://github.com/mautic/mautic/issues/16017.
     *
     * Symfony's MultiplierRetryStrategy throws an InvalidArgumentException at
     * runtime for any multiplier < 1, which previously crashed the queue worker
     * once the Queue Settings form had been saved with `0`. The form must
     * reject sub-1 multipliers with a validation error.
     *
     * @param numeric-string $value
     */
    #[DataProvider('belowOneMultiplierProvider')]
    public function testMultiplierBelowOneIsRejected(string $value): void
    {
        $this->assertStringContainsString(self::MIN_MULTIPLIER_ERROR, $this->submitField(self::MULTIPLIER_FIELD, $value), 'A multiplier below 1 must be rejected with a validation error.');
    }

    /**
     * @return iterable<string, array{numeric-string}>
     */
    public static function belowOneMultiplierProvider(): iterable
    {
        yield 'zero'     => ['0'];
        yield 'fraction' => ['0.5'];
    }

    public function testValidMultiplierIsAccepted(): void
    {
        $this->assertStringNotContainsString(self::MIN_MULTIPLIER_ERROR, $this->submitField(self::MULTIPLIER_FIELD, '3'), 'A multiplier >= 1 must not trigger the minimum-multiplier validation error.');
    }

    public function testJitterDefaultsToSymfonyDefault(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/messengerconfig');
        $this->assertResponseIsSuccessful();

        $this->assertSame('0.10', $crawler->filter('input[name="'.self::JITTER_FIELD.'"]')->attr('value'));
    }

    #[DataProvider('outOfRangeJitterProvider')]
    public function testJitterOutsideZeroToOneIsRejected(string $value): void
    {
        $this->assertStringContainsString(self::JITTER_RANGE_ERROR, $this->submitField(self::JITTER_FIELD, $value));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function outOfRangeJitterProvider(): iterable
    {
        yield 'below 0' => ['-0.1'];
        yield 'above 1' => ['1.5'];
    }

    #[DataProvider('inRangeJitterProvider')]
    public function testJitterFromZeroToOneIsAccepted(string $value): void
    {
        $response = $this->submitField(self::JITTER_FIELD, $value);

        $this->assertStringNotContainsString(self::JITTER_RANGE_ERROR, $response);
        $this->assertStringNotContainsString(self::BLANK_ERROR, $response);
    }

    public function testBlankJitterIsRejected(): void
    {
        $this->assertStringContainsString(self::BLANK_ERROR, $this->submitField(self::JITTER_FIELD, ''));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function inRangeJitterProvider(): iterable
    {
        yield 'off'  => ['0'];
        yield 'half' => ['0.5'];
        yield 'full' => ['1'];
    }

    /**
     * Submits the queue settings form with the given value in the given field and returns the response HTML.
     */
    private function submitField(string $fieldName, string $value): string
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit/messengerconfig');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('config[buttons][save]')->form();
        $form->setValues([
            $fieldName => $value,
        ]);

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        return $this->client->getResponse()->getContent() ?: '';
    }
}
