<?php

declare(strict_types=1);

namespace Mautic\SmsBundle\Tests\Integration\Twilio;

use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use Mautic\PluginBundle\Integration\AbstractIntegration;
use Mautic\SmsBundle\Integration\Twilio\Configuration;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Twilio\Exceptions\ConfigurationException;

#[AllowMockObjectsWithoutExpectations]
final class ConfigurationTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\PluginBundle\Helper\IntegrationHelper
     */
    private MockObject $integrationHelper;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\PluginBundle\Integration\AbstractIntegration
     */
    private MockObject $integrationObject;

    protected function setUp(): void
    {
        $this->integrationHelper = $this->createMock(IntegrationHelper::class);

        $integrationSettings = new Integration();
        $integrationSettings->setIsPublished(true);
        $integrationSettings->setFeatureSettings(['messaging_service_sid' => '123']);
        /** @phpstan-ignore classConstant.deprecatedClass */
        $this->integrationObject = $this->createMock(AbstractIntegration::class);
        $this->integrationObject->method('getIntegrationSettings')
            ->willReturn($integrationSettings);

        $this->integrationHelper->expects($this->once())->method('getIntegrationObject')
            ->with('Twilio')
            ->willReturn($this->integrationObject);
    }

    public function testGetMessagingServiceSid(): void
    {
        $this->integrationObject->method('getDecryptedApiKeys')
            ->willReturn(
                [
                    'username' => 'username',
                    'password' => 'password',
                ]
            );
        $this->assertEquals('123', $this->getConfiguration()->getMessagingServiceSid());
    }

    public function testGetAccountSid(): void
    {
        $this->integrationObject->method('getDecryptedApiKeys')
            ->willReturn(
                [
                    'username' => 'username',
                    'password' => 'password',
                ]
            );
        $this->assertEquals('username', $this->getConfiguration()->getAccountSid());
    }

    public function testGetAuthToken(): void
    {
        $this->integrationObject->method('getDecryptedApiKeys')
            ->willReturn(
                [
                    'username' => 'username',
                    'password' => 'password',
                ]
            );
        $this->assertEquals('password', $this->getConfiguration()->getAuthToken());
    }

    public function testConfigurationExceptionThrownIfNotPublished(): void
    {
        $this->expectException(ConfigurationException::class);

        $integrationSettings = new Integration();
        $integrationSettings->setIsPublished(false);
        $integrationSettings->setFeatureSettings(['messaging_service_sid' => '123']);

        $this->integrationObject->method('getIntegrationSettings')
            ->willReturn($integrationSettings);

        $this->getConfiguration()->getMessagingServiceSid();
    }

    public function testConfigurationExceptionThrownWithoutMessagingServiceSId(): void
    {
        $this->expectException(ConfigurationException::class);

        $this->integrationObject->getIntegrationSettings()->setFeatureSettings(['messaging_service_sid' => '']);

        $this->getConfiguration()->getMessagingServiceSid();
    }

    public function testConfigurationExceptionThrownWithoutUsername(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->integrationObject->method('getDecryptedApiKeys')
            ->willReturn(
                [
                    'username' => '',
                    'password' => 'password',
                ]
            );
        $this->getConfiguration()->getMessagingServiceSid();
    }

    public function testConfigurationExceptionThrownWithoutPassword(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->integrationObject->method('getDecryptedApiKeys')
            ->willReturn(
                [
                    'username' => 'username',
                    'password' => '',
                ]
            );
        $this->getConfiguration()->getMessagingServiceSid();
    }

    private function getConfiguration(): Configuration
    {
        return new Configuration($this->integrationHelper);
    }
}
