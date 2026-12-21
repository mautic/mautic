<?php

declare(strict_types=1);

namespace Mautic\SmsBundle\Tests\Integration\Twilio;

use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use Mautic\SmsBundle\Integration\Twilio\Configuration;
use Mautic\SmsBundle\Integration\Twilio\TwilioTransport;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Twilio\Http\Client as HttpClient;
use Twilio\Http\Response;
use Twilio\Rest\Client;

#[AllowMockObjectsWithoutExpectations]
final class TwilioTransportTest extends TestCase
{
    private TwilioTransport $twilioTransport;

    /**
     * @var MockObject&Logger
     */
    private MockObject $logger;

    protected function setUp(): void
    {
        $this->logger      = $this->createMock(Logger::class);
        $configuration     = new Configuration($this->createStub(IntegrationHelper::class));

        $this->twilioTransport = new TwilioTransport($configuration, $this->logger);
    }

    public function testSendSMS(): void
    {
        $lead = new Lead();
        $lead->setMobile('123456');
        $this->logger->expects($this->once())
            ->method('warning')
            ->with('mautic.sms.transport.twilio.not_configured');

        $this->twilioTransport->sendSms($lead, 'some_content');
    }

    #[DataProvider('provideRedirectResponseBody')]
    public function testSendSmsReturnsErrorOnRedirectResponse(string $body): void
    {
        $configuration = new Configuration($this->createStub(IntegrationHelper::class));
        ReflectionHelper::setValue($configuration, 'messagingServiceSid', 'MS1234');
        ReflectionHelper::setValue($configuration, 'accountSid', 'AC1234');

        $httpClient = $this->createStub(HttpClient::class);
        $httpClient->method('request')->willReturn(new Response(302, $body));

        $twilioTransport = new TwilioTransport($configuration, $this->logger);
        ReflectionHelper::setValue($twilioTransport, 'client', new Client('AC1234', 'token', httpClient: $httpClient));

        $lead = new Lead();
        $lead->setMobile('+12025550123');

        $this->logger->expects($this->once())->method('warning');

        $this->assertSame('mautic.sms.transport.twilio.unexpected_response', $twilioTransport->sendSms($lead, 'some_content'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRedirectResponseBody(): iterable
    {
        yield 'empty body' => [''];
        yield 'empty JSON object' => ['{}'];
        yield 'empty JSON array' => ['[]'];
    }

    public function testCreatePayload(): void
    {
        $reflection = new \ReflectionClass($this->twilioTransport::class);
        $method     = $reflection->getMethod('createPayload');

        $payload = ['messagingServiceSid' => 'MS1234', 'body' => 'some_content'];

        $result = $method->invokeArgs($this->twilioTransport, [...array_values($payload), []]);
        $this->assertSame($payload, $result);
    }
}
