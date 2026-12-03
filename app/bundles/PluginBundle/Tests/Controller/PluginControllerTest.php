<?php

declare(strict_types=1);

namespace Mautic\PluginBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PluginBundle\Entity\Integration;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

final class PluginControllerTest extends MauticMysqlTestCase
{
    public function testManagePluginsRendersCardsWithModalActions(): void
    {
        $this->testSymfonyCommand('mautic:plugins:install');
        $crawler = $this->client->request(Request::METHOD_GET, '/s/plugins');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#integrationCards .card-group a.card--logo[data-integration-name="Twilio"] h3', 'Twilio');
        self::assertSelectorExists('#integrationCards .card-group a[data-integration-name="Twilio"][data-toggle="ajaxmodal"] [data-integration-status="disabled"]:not(.d-none)');
        self::assertSelectorExists('#integrationCards .card-group a[data-integration-name="MauticFocusBundle"][data-footer="false"]');
        $this->assertStringContainsString('/wordmarks/generic.png', (string) $crawler->filter('#integrationCards [data-integration-name="TagManager"] img')->attr('src'));
        self::assertSelectorTextContains('#integrationCards [data-integration-name="MauticZapierBundle"] h3', 'Zapier');
        self::assertSelectorExists('#integrationCards [data-integration-name="MauticFocusBundle"] h3');
        self::assertSelectorNotExists('#integrationCards .card .card__copy');
    }

    public function testManagePluginsRendersEnabledIntegrationsInTheirOwnSection(): void
    {
        $this->testSymfonyCommand('mautic:plugins:install');
        $cardSelector = '#integrationCards [data-integration-name]';
        $cardName     = static fn (Crawler $card): ?string => $card->attr('data-integration-name');
        $crawler      = $this->client->request(Request::METHOD_GET, '/s/plugins');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#integrationCards section[data-integration-group="enabled"].d-none');
        $originalOrder = $crawler->filter($cardSelector)->each($cardName);

        $repository = $this->em->getRepository(Integration::class);
        foreach (['Twilio', 'Gmail'] as $name) {
            $integration = $repository->findOneBy(['name' => $name]);
            $this->assertInstanceOf(Integration::class, $integration);
            $integration->setIsPublished(true);
        }
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/plugins');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#integrationCards section[data-integration-group="enabled"]:not(.d-none) > h2');
        self::assertSelectorExists('#integrationCards section[data-integration-group="other"]:not(.d-none) > h2');
        $this->assertSame(['enabled', 'other'], $crawler->filter('#integrationCards section')->each(static fn (Crawler $section): ?string => $section->attr('data-integration-group')));
        $this->assertSame(['Gmail', 'Twilio'], $crawler->filter('section[data-integration-group="enabled"] [data-integration-name]')->each($cardName));
        $this->assertSame(array_values(array_diff($originalOrder, ['Gmail', 'Twilio'])), $crawler->filter('section[data-integration-group="other"] [data-integration-name]')->each($cardName));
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

    public function testReturnPluginVersion(): void
    {
        $this->testSymfonyCommand('mautic:plugins:install');
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/plugins/info/MauticFocusBundle');

        $response = $this->client->getResponse();
        self::assertResponseIsSuccessful();

        $content = $response->getContent();
        $this->assertJson($content);

        $data = json_decode($content, true);
        $this->assertArrayHasKey('pluginVersion', $data);
        $this->assertSame('1.0', $data['pluginVersion']);
    }
}
