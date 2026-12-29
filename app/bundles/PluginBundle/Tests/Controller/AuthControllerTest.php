<?php

declare(strict_types=1);

namespace Mautic\PluginBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use Mautic\PluginBundle\Integration\AbstractIntegration;
use Symfony\Component\HttpFoundation\Request;

final class AuthControllerTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->testSymfonyCommand('mautic:plugins:install');
    }

    public function testAuthCallbackWithMismatchedStateRedirectsWithError(): void
    {
        $this->setIntegrationKeys('Salesforce', [
            'client_id'     => 'client-id',
            'client_secret' => 'client-secret',
        ]);

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/plugins/integrations/authuser/Salesforce');
        $this->assertResponseRedirects();

        $this->client->followRedirects(true);
        $this->client->request(Request::METHOD_GET, '/s/plugins/integrations/authcallback/Salesforce?state=invalid-state');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Invalid session. Please try again.', (string) $this->client->getResponse()->getContent());
    }

    public function testAuthCallbackWithMalformedUrlRedirectsWithError(): void
    {
        $this->setIntegrationKeys('Sugarcrm', [
            'sugarcrm_url'  => 'https://crm.example.com:99999',
            'version'       => '7',
            'client_id'     => 'client-id',
            'client_secret' => 'client-secret',
            'username'      => 'username',
            'password'      => 'password',
        ]);

        $this->client->request(Request::METHOD_GET, '/s/plugins/integrations/authcallback/Sugarcrm');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Unable to parse URI', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, string> $keys
     */
    private function setIntegrationKeys(string $name, array $keys): void
    {
        $integrationObject = $this->getService(IntegrationHelper::class)->getIntegrationObject($name);
        $this->assertInstanceOf(AbstractIntegration::class, $integrationObject);

        $settings = $integrationObject->getIntegrationSettings();
        $this->assertInstanceOf(Integration::class, $settings);

        $integrationObject->encryptAndSetApiKeys($keys, $settings);
        $integrationObject->persistIntegrationSettings();
    }
}
