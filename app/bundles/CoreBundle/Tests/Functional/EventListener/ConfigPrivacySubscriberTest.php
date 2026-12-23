<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Functional\EventListener;

use Mautic\CoreBundle\Configurator\Configurator;
use Mautic\CoreBundle\Form\Type\ConfigPrivacyType;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

final class ConfigPrivacySubscriberTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        if ('testProfileImageUsesLocalAvatarWhenGravatarIsEnabled' === $this->name()) {
            $this->configParams['gravatar_enabled'] = true;
        }

        parent::setUp();
    }

    public function testPrivacyCentreIsListedWithGravatarOffByDefault(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit?tab=privacyconfig');
        $this->assertResponseIsSuccessful();

        $this->assertStringContainsString('Privacy Centre', $crawler->filter('.list-group-tabs')->text());
        $this->assertCount(1, $crawler->filter('#config_privacyconfig_gravatar_enabled_0[checked]'));
    }

    public function testGravatarCanBeEnabled(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit?tab=privacyconfig');
        $form    = $crawler->selectButton('config[buttons][apply]')->form();
        $form->setValues(['config[privacyconfig][gravatar_enabled]' => '1']);

        // Required fields of other settings, only present while all of them are rendered in one form
        if ($form->has('config[coreconfig][site_url]')) {
            $form->setValues([
                'config[coreconfig][site_url]'           => 'https://mautic-community.local',
                'config[leadconfig][contact_columns]'    => ['name', 'email', 'id'],
                'config[companyconfig][company_columns]' => ['companyname', 'companyemail', 'companywebsite', 'score', 'leadcount', 'id'],
            ]);
        }

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->assertTrue((bool) $this->getConfigParameters()['gravatar_enabled']);
    }

    public function testPrivacySignalSettingsStartOnYesAndWarnBeforeTheyAreTurnedOff(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit?tab=privacyconfig');
        $this->assertResponseIsSuccessful();

        foreach (ConfigPrivacyType::PRIVACY_SIGNAL_SETTINGS as $setting) {
            $field = sprintf('input[name="config[privacyconfig][%s]"]', $setting);
            $this->assertCount(2, $crawler->filter($field));
            $this->assertSame('1', $crawler->filter($field.':checked')->attr('value'), $setting.' starts on Yes');

            $warning = $crawler->filter('#'.$setting.'_warning');
            $this->assertCount(1, $warning);
            $this->assertCount(0, $warning->filter('input'), 'the warning is hidden with its whole column, so the setting must not be inside it');
            $this->assertSame(
                sprintf('{"config_privacyconfig_%s_0":"checked"}', $setting),
                $warning->attr('data-show-on'),
                'the warning shows as soon as No is chosen'
            );
        }

        $this->assertCount(0, $crawler->filter('input[name^="config[coreconfig][respect_"], input[name^="config[trackingconfig][respect_"]'), 'the settings are only in the Privacy Centre');
    }

    #[DataProvider('privacySignalSettingProvider')]
    public function testPrivacySignalSettingCanBeTurnedOffOnItsOwn(string $turnedOff, string $leftOn): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit?tab=privacyconfig');
        $form    = $crawler->selectButton('config[buttons][apply]')->form();
        $form->setValues([sprintf('config[privacyconfig][%s]', $turnedOff) => '0']);

        // Required fields of other settings, only present while all of them are rendered in one form
        if ($form->has('config[coreconfig][site_url]')) {
            $form->setValues([
                'config[coreconfig][site_url]'           => 'https://mautic-community.local',
                'config[leadconfig][contact_columns]'    => ['name', 'email', 'id'],
                'config[companyconfig][company_columns]' => ['companyname', 'companyemail', 'companywebsite', 'score', 'leadcount', 'id'],
            ]);
        }

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $saved = $this->getConfigParameters();
        $this->assertFalse((bool) $saved[$turnedOff]);
        $this->assertTrue((bool) ($saved[$leftOn] ?? true), 'the other signal is still respected');
    }

    public function testPrivacySignalsStayRespectedWhenTheFormIsPostedWithoutTheirFields(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/config/edit?tab=privacyconfig');
        $form    = $crawler->selectButton('config[buttons][apply]')->form();

        // Required fields of other settings, only present while all of them are rendered in one form
        if ($form->has('config[coreconfig][site_url]')) {
            $form->setValues([
                'config[coreconfig][site_url]'           => 'https://mautic-community.local',
                'config[leadconfig][contact_columns]'    => ['name', 'email', 'id'],
                'config[companyconfig][company_columns]' => ['companyname', 'companyemail', 'companywebsite', 'score', 'leadcount', 'id'],
            ]);
        }

        // The page always sends both fields, a script that posts the form may not
        foreach (ConfigPrivacyType::PRIVACY_SIGNAL_SETTINGS as $setting) {
            $form->remove(sprintf('config[privacyconfig][%s]', $setting));
        }

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $saved = $this->getConfigParameters();
        foreach (ConfigPrivacyType::PRIVACY_SIGNAL_SETTINGS as $setting) {
            $this->assertArrayHasKey($setting, $saved);
            $this->assertTrue((bool) $saved[$setting], $setting.' is still respected');
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function privacySignalSettingProvider(): iterable
    {
        yield 'Global Privacy Control' => ['respect_global_privacy_control', 'respect_do_not_track'];
        yield 'Do Not Track' => ['respect_do_not_track', 'respect_global_privacy_control'];
    }

    public function testProfileImageIsNotLoadedFromGravatarByDefault(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/account');
        $this->assertResponseIsSuccessful();

        $this->assertStringNotContainsString('gravatar.com', (string) $this->client->getResponse()->getContent());
    }

    public function testProfileImageUsesLocalAvatarWhenGravatarIsEnabled(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/account');
        $this->assertResponseIsSuccessful();

        $this->assertStringStartsWith('data:image/svg+xml;', (string) $crawler->filter('img.media-object')->attr('src'));
        $this->assertStringNotContainsString('gravatar.com', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return array<string, mixed>
     */
    private function getConfigParameters(): array
    {
        // A new instance reads the local config file again, so the saved values are returned
        return new Configurator(self::getContainer()->get(PathsHelper::class))->getParameters();
    }
}
