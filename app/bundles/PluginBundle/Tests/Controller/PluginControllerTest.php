<?php

declare(strict_types=1);

namespace Mautic\PluginBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PluginBundle\Entity\Integration;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

final class PluginControllerTest extends MauticMysqlTestCase
{
    public function testManagePluginsRendersEnabledIntegrationsInTheirOwnSection(): void
    {
        $this->testSymfonyCommand('mautic:plugins:install');
        $cardSelector = '#integrationCards [data-integration-name]';
        $cardName     = static fn (Crawler $card): ?string => $card->attr('data-integration-name');
        $crawler      = $this->client->request(Request::METHOD_GET, '/s/plugins');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#integrationCards section[data-integration-group="enabled"].d-none');
        $originalOrder = $crawler->filter($cardSelector)->each($cardName);

        $repository = $this->em->getRepository(Integration::class);
        foreach (['Twilio', 'Gmail'] as $name) {
            $integration = $repository->findOneBy(['name' => $name]);
            $this->assertInstanceOf(Integration::class, $integration);
            $integration->setIsPublished(true);
        }
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/plugins');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#integrationCards section[data-integration-group="enabled"]:not(.d-none) > h2');
        $this->assertSelectorExists('#integrationCards section[data-integration-group="other"]:not(.d-none) > h2');
        $this->assertSame(['enabled', 'other'], $crawler->filter('#integrationCards section')->each(static fn (Crawler $section): ?string => $section->attr('data-integration-group')));
        $this->assertSame(['Gmail', 'Twilio'], $crawler->filter('section[data-integration-group="enabled"] [data-integration-name]')->each($cardName));
        $this->assertSame(array_values(array_diff($originalOrder, ['Gmail', 'Twilio'])), $crawler->filter('section[data-integration-group="other"] [data-integration-name]')->each($cardName));
    }

    public function testManagePluginsIgnoresUnknownPluginFilter(): void
    {
        $this->testSymfonyCommand('mautic:plugins:install');
        $this->client->request(Request::METHOD_GET, '/s/plugins?plugin=999999');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#integrationCards [data-integration-name]');
        $this->assertSelectorNotExists('#integrationFilter option[selected]');
    }

    public function testConfigurePluginSuccessValidation(): void
    {
        $crawler    = $this->client->request(Request::METHOD_GET, '/s/plugins/config/Twilio');
        $form       = $crawler->filter('form')->form();

        $form->setValues([
            'integration_details' => [
                'isPublished' => 0,
                'apiKeys'     => [
                    'username' => 'valid_username',
                    'password' => 'valid_password',
                ],
            ],
        ]);

        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        $this->assertFalse(json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['enabled']);
    }

    public function testConfigurePluginValidationError(): void
    {
        $crawler    = $this->client->request(Request::METHOD_GET, '/s/plugins/config/Twilio');
        $form       = $crawler->filter('form')->form();

        $form->setValues([
            'integration_details' => [
                'isPublished' => 1,
                'apiKeys'     => [
                    'username' => '',
                    'password' => 'bbb',
                ],
            ],
        ]);

        $crawler     = $this->client->submit($form);
        $this->assertStringContainsString('A value is required.', $crawler->filter('#integration_details_apiKeys div')->html());
    }

    public function testApplyingValidConfigReturnsSavedIntegrationState(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/plugins/config/Twilio');
        $form    = $crawler->selectButton('integration_details[buttons][apply]')->form();

        $form->setValues([
            'integration_details' => [
                'isPublished' => 1,
                'apiKeys'     => [
                    'username' => 'valid_username',
                    'password' => 'valid_password',
                ],
            ],
        ]);

        $this->client->request($form->getMethod(), $form->getUri(), $form->getPhpValues(), [], $this->createAjaxHeaders());

        $this->assertResponseIsSuccessful();
        $data = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Twilio', $data['name']);
        $this->assertTrue($data['enabled']);
        $this->assertArrayNotHasKey('closeModal', $data);

        $this->em->clear();
        $integration = $this->em->getRepository(Integration::class)->findOneBy(['name' => 'Twilio']);
        $this->assertInstanceOf(Integration::class, $integration);
        $this->assertTrue($integration->isPublished());
    }

    public function testApplyingInvalidConfigDoesNotReturnIntegrationState(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/plugins/config/Twilio');
        $form    = $crawler->selectButton('integration_details[buttons][apply]')->form();

        $form->setValues([
            'integration_details' => [
                'isPublished' => 1,
                'apiKeys'     => [
                    'username' => '',
                    'password' => 'bbb',
                ],
            ],
        ]);

        $this->client->request($form->getMethod(), $form->getUri(), $form->getPhpValues(), [], $this->createAjaxHeaders());

        $this->assertResponseIsSuccessful();
        $data = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('name', $data);
        $this->assertArrayNotHasKey('enabled', $data);
        $this->assertArrayNotHasKey('closeModal', $data);
        $this->assertStringContainsString('integration_details[apiKeys][username]', (string) $this->client->getResponse()->getContent());

        $this->em->clear();
        $integration = $this->em->getRepository(Integration::class)->findOneBy(['name' => 'Twilio']);
        $this->assertFalse($integration?->isPublished() ?? false);
    }

    public function testReturnPluginVersion(): void
    {
        $this->testSymfonyCommand('mautic:plugins:install');
        $crawler = $this->client->request(Request::METHOD_GET, '/s/plugins');
        $this->assertResponseIsSuccessful();
        $card = $crawler->filter('#integrationCards [data-integration-name="MauticFocusBundle"]');
        $this->assertCount(1, $card);
        $this->assertSame('ajaxmodal', $card->attr('data-toggle'));
        $this->assertSame('#IntegrationEditModal', $card->attr('data-target'));
        $this->client->xmlHttpRequest(Request::METHOD_GET, $card->attr('href'));

        $response = $this->client->getResponse();
        self::assertResponseIsSuccessful();

        $content = $response->getContent();
        $this->assertJson($content);

        $data = json_decode($content, true);
        $this->assertArrayHasKey('pluginVersion', $data);
        $this->assertSame('1.0', $data['pluginVersion']);
    }
}
