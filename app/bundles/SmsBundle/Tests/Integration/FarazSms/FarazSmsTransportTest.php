<?php

declare(strict_types=1);

namespace Mautic\SmsBundle\Tests\Integration\FarazSms;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use Mautic\PluginBundle\Integration\AbstractIntegration;
use Mautic\SmsBundle\Integration\FarazSms\FarazSmsTransport;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AllowMockObjectsWithoutExpectations]
final class FarazSmsTransportTest extends TestCase
{
    #[DataProvider('provideResponses')]
    public function testResponses(int $status, string $body, bool|string $expected): void
    {
        $requests = [];
        $client   = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests, $status, $body): MockResponse {
            $requests[] = [$method, $url, $options];

            return new MockResponse($body, ['http_code' => $status]);
        });

        $transport = $this->transport($client);
        $this->assertSame($expected, $transport->sendSms($this->lead('+98 912 000 0000'), 'Hello'));
        $this->assertCount(1, $requests);

        [$method, $url, $options] = $requests[0];
        $this->assertSame('POST', $method);
        $this->assertSame('https://api.farazsms.com/ws/v1/sms/simple', $url);
        $this->assertContains('Api-Key: test-key', $options['headers']);
        $this->assertSame(
            [
                'text'          => 'Hello',
                'recipients'    => ['09120000000'],
                'line_number'   => '3000505',
                'number_format' => 'english',
            ],
            json_decode($options['body'], true)
        );
    }

    /**
     * @return iterable<string, array{int, string, bool|string}>
     */
    public static function provideResponses(): iterable
    {
        yield 'success' => [200, '{"status":"success","data":{"id":1,"status":"in-queue"}}', true];
        yield 'unauthorized' => [401, '{"status":"error"}', 'mautic.sms.farazsms.failed'];
        yield 'API error' => [200, '{"status":"error"}', 'mautic.sms.farazsms.failed'];
        yield 'insufficient balance' => [200, '{"status":"success","data":{"status":"insufficient-balance"}}', 'mautic.sms.farazsms.failed'];
        yield 'invalid JSON' => [200, 'invalid', 'mautic.sms.farazsms.failed'];
    }

    public function testInvalidRecipient(): void
    {
        $client    = new MockHttpClient();
        $transport = $this->transport($client);

        $this->assertSame('mautic.sms.farazsms.invalid_number', $transport->sendSms($this->lead('+12025550101'), 'Hello'));
        $this->assertSame(0, $client->getRequestsCount());
    }

    public function testUnpublishedIntegration(): void
    {
        $client    = new MockHttpClient();
        $transport = $this->transport($client, false);

        $this->assertSame('mautic.sms.farazsms.not_configured', $transport->sendSms($this->lead('09120000000'), 'Hello'));
        $this->assertSame(0, $client->getRequestsCount());
    }

    private function transport(MockHttpClient $client, bool $published = true): FarazSmsTransport
    {
        $settings = new Integration();
        $settings->setIsPublished($published);

        /** @phpstan-ignore classConstant.deprecatedClass */
        $integration = $this->createStub(AbstractIntegration::class);
        $integration->method('getIntegrationSettings')->willReturn($settings);
        $integration->method('getDecryptedApiKeys')->willReturn(['username' => '3000505', 'password' => 'test-key']);

        $helper = $this->createStub(IntegrationHelper::class);
        $helper->method('getIntegrationObject')->willReturn($integration);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => $id);

        return new FarazSmsTransport($helper, $client, new NullLogger(), $translator);
    }

    private function lead(string $phone): Lead
    {
        $lead = new Lead();
        $lead->setMobile($phone);

        return $lead;
    }
}
