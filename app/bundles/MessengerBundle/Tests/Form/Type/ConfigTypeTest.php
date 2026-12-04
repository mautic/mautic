<?php

declare(strict_types=1);

namespace Mautic\MessengerBundle\Tests\Form\Type;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\MessengerBundle\Retry\RetryStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;

final class ConfigTypeTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    private const MULTIPLIER_FIELD = 'config[messengerconfig][messenger_retry_strategy_multiplier]';

    /**
     * The multiplier uses GreaterThanOrEqual(1); the other retry fields use
     * GreaterThanOrEqual(0), so this exact message is unique to the multiplier.
     */
    private const MIN_MULTIPLIER_ERROR = 'greater than or equal to 1';

    public function testZeroMaxRetriesTurnsRetriesOff(): void
    {
        $this->submitField('config[messengerconfig][messenger_retry_strategy_max_retries]', '0');
        $this->setUpSymfony($this->configParams);

        $this->assertFalse(self::getContainer()->get(RetryStrategy::class)->isRetryable(new Envelope(new \stdClass())));
    }

    public function testBlankMaxRetriesIsRejected(): void
    {
        $this->assertStringContainsString('should not be blank', $this->submitField('config[messengerconfig][messenger_retry_strategy_max_retries]', ''));
    }

    public function testFailedMessagesAreRetriedAfterABlankMaxRetriesIsSubmitted(): void
    {
        $this->submitField('config[messengerconfig][messenger_retry_strategy_max_retries]', '');
        $this->setUpSymfony($this->configParams);

        $this->assertTrue(self::getContainer()->get(RetryStrategy::class)->isRetryable(new Envelope(new \stdClass())));
    }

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

    /**
     * Submits the queue settings form with the given value in the given field and returns the response HTML.
     */
    private function submitField(string $fieldName, string $value): string
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('config[buttons][save]')->form();
        $form->setValues([
            'config[coreconfig][site_url]'           => 'https://mautic-community.local', // required
            'config[leadconfig][contact_columns]'    => ['name', 'email', 'id'],
            'config[companyconfig][company_columns]' => ['companyname', 'companyemail', 'companywebsite', 'score', 'leadcount', 'id'],
            $fieldName                               => $value,
        ]);

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        return $this->client->getResponse()->getContent() ?: '';
    }
}
