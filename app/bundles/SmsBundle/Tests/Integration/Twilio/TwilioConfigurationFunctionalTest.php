<?php

declare(strict_types=1);

namespace Mautic\SmsBundle\Tests\Integration\Twilio;

use Doctrine\Migrations\Exception\SkipMigration;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\IntegrationsBundle\Event\ConfigBeforeSaveEvent;
use Mautic\IntegrationsBundle\Event\KeysSaveEvent;
use Mautic\IntegrationsBundle\Facade\EncryptionService;
use Mautic\Migrations\Version20261109130000;
use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Entity\IntegrationRepository;
use Mautic\SmsBundle\Integration\TwilioIntegration;
use Mautic\SmsBundle\Tests\SmsTestHelperTrait;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\RoleModel;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Log\NullLogger;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

final class TwilioConfigurationFunctionalTest extends MauticMysqlTestCase
{
    use SmsTestHelperTrait;

    public function testSaveTwilioConfig(): void
    {
        $this->configureTwilioWithArrayTransport();

        $integration = $this->getService(TwilioIntegration::class);

        $integrationRepository = $this->getService(IntegrationRepository::class);

        // the saved entity keeps decrypted keys in memory; read the stored row
        $this->em->clear();
        $integrationConfig = $integrationRepository->findOneBy(['name' => $integration->getName()]);
        $this->assertInstanceOf(Integration::class, $integrationConfig);
        $this->assertSame('messaging_sid', $integrationConfig->getFeatureSettings()['integration']['messaging_service_sid']);
        $this->assertSame(
            ['username' => 'test_username', 'password' => 'test_password'],
            self::getContainer()->get(EncryptionService::class)->decrypt($integrationConfig->getApiKeys())
        );
    }

    // MenuBuilder keeps built menus in a static for the whole PHP process, so each left panel test needs its own process.
    #[RunInSeparateProcess]
    public function testPublishingAddsSmsToTheLeftPanel(): void
    {
        $this->configureTwilioWithArrayTransport();

        $this->assertStringContainsString('/s/sms', $this->getRefreshedLeftPanel());
    }

    #[RunInSeparateProcess]
    public function testApplyingAPublishedConfigurationAddsSmsToTheLeftPanel(): void
    {
        $crawler = $this->client->request('GET', '/s/plugins/config/Twilio');
        $this->assertResponseIsSuccessful();
        $form = $crawler->selectButton('integration_config[buttons][apply]')->form();
        $form->setValues([
            'integration_config' => [
                'isPublished' => 1,
                'apiKeys'     => ['username' => 'test_username', 'password' => 'test_password'],
            ],
        ]);

        $this->client->request($form->getMethod(), $form->getUri(), $form->getPhpValues(), [], $this->createAjaxHeaders());
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($response);
        $this->assertArrayNotHasKey('closeModal', $response);
        $this->assertIsString($response['sidebar'] ?? null);
        $this->assertStringContainsString('/s/sms', $response['sidebar']);
    }

    #[RunInSeparateProcess]
    public function testUnpublishingRemovesSmsFromTheLeftPanel(): void
    {
        // published without rendering the menu, which would then be reused for the response below
        $settings = new Integration();
        $settings->setName(TwilioIntegration::NAME);
        $settings->setIsPublished(true);
        $this->em->persist($settings);
        $this->em->flush();

        $crawler     = $this->client->request('GET', '/s/plugins/config/Twilio');
        $this->assertResponseIsSuccessful();
        $form        = $crawler->selectButton('integration_config[buttons][save]')->form();
        $isPublished = $form['integration_config[isPublished]'];
        $this->assertInstanceOf(ChoiceFormField::class, $isPublished);
        $isPublished->select('0');
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $this->assertStringNotContainsString('/s/sms', $this->getRefreshedLeftPanel());
    }

    public function testBlankAuthTokenKeepsTheSavedOne(): void
    {
        $this->configureTwilioWithArrayTransport();

        $crawler = $this->client->request('GET', '/s/plugins/config/Twilio');
        $this->assertResponseIsSuccessful();
        $this->assertSame('', $crawler->filter('#integration_config_apiKeys_password')->attr('value') ?? '');
        // the help tells whoever changes the Account SID that the old token is kept unless they enter a new one
        $this->assertStringContainsString('Leave blank to keep the saved token.', $crawler->filter('#integration_config_apiKeys_password_help')->text());

        $form = $crawler->selectButton('integration_config[buttons][save]')->form();
        $form['integration_config[apiKeys][username]']->setValue('new_username');
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $integrationConfig = self::getContainer()->get(IntegrationRepository::class)->findOneBy(['name' => TwilioIntegration::NAME]);
        $this->assertInstanceOf(Integration::class, $integrationConfig);
        $this->assertSame(
            ['username' => 'new_username', 'password' => 'test_password'],
            self::getContainer()->get(EncryptionService::class)->decrypt($integrationConfig->getApiKeys())
        );
    }

    // An earlier API test defines MAUTIC_API_REQUEST for the whole PHP process, which turns CSRF off for every form.
    #[RunInSeparateProcess]
    public function testInvalidCsrfTokenDoesNotSaveAnUnpublishedConfiguration(): void
    {
        $this->configureTwilioWithArrayTransport();

        $crawler     = $this->client->request('GET', '/s/plugins/config/Twilio');
        $this->assertResponseIsSuccessful();
        $form        = $crawler->selectButton('integration_config[buttons][save]')->form();
        $isPublished = $form['integration_config[isPublished]'];
        $this->assertInstanceOf(ChoiceFormField::class, $isPublished);
        $isPublished->select('0');
        $form['integration_config[apiKeys][username]']->setValue('new_username');
        $form['integration_config[_token]']->setValue('invalid');

        $crawler = $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $integrationConfig = self::getContainer()->get(IntegrationRepository::class)->findOneBy(['name' => TwilioIntegration::NAME]);
        $this->assertInstanceOf(Integration::class, $integrationConfig);
        $this->assertTrue($integrationConfig->getIsPublished());
        $this->assertSame(
            ['username' => 'test_username', 'password' => 'test_password'],
            self::getContainer()->get(EncryptionService::class)->decrypt($integrationConfig->getApiKeys())
        );

        // the form is shown again instead of the modal closing
        $this->assertCount(1, $crawler->filter('#integration_config_apiKeys_username'));
    }

    // An earlier API test defines MAUTIC_API_REQUEST for the whole PHP process, which turns CSRF off for every form.
    #[RunInSeparateProcess]
    public function testInvalidCsrfTokenDispatchesNoSaveEvents(): void
    {
        $this->configureTwilioWithArrayTransport();

        /** @var \ArrayObject<int, class-string> $dispatched */
        $dispatched = new \ArrayObject();
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        foreach ([KeysSaveEvent::class, ConfigBeforeSaveEvent::class] as $eventName) {
            $dispatcher->addListener($eventName, static function (object $event) use ($dispatched): void {
                $dispatched[] = $event::class;
            });
        }

        $crawler = $this->client->request('GET', '/s/plugins/config/Twilio');
        $this->assertResponseIsSuccessful();
        $form = $crawler->selectButton('integration_config[buttons][save]')->form();
        $form['integration_config[_token]']->setValue('invalid');

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->assertSame([], $dispatched->getArrayCopy());

        // the same form with a valid token does reach the listeners
        $crawler = $this->client->request('GET', '/s/plugins/config/Twilio');
        $this->client->submit($crawler->selectButton('integration_config[buttons][save]')->form());
        $this->assertResponseIsSuccessful();
        $this->assertSame([KeysSaveEvent::class, ConfigBeforeSaveEvent::class], $dispatched->getArrayCopy());
    }

    public function testUserWithoutPluginPermissionDoesNotCreateTheSettingsRow(): void
    {
        $role = new Role();
        $role->setName('No plugin access');
        self::getContainer()->get(RoleModel::class)->setRolePermissions($role, []);
        $this->em->persist($role);

        $user = new User();
        $user->setFirstName('No');
        $user->setLastName('Plugins');
        $user->setUsername('no-plugins');
        $user->setEmail('no-plugins@example.com');
        $user->setRole($role);
        $user->setPassword(self::getContainer()->get(PasswordHasherFactoryInterface::class)->getPasswordHasher($user)->hash('Maut1cR0cks!'));
        $this->em->persist($user);
        $this->em->flush();

        $this->loginUser($user);
        $this->client->request('GET', '/s/plugins/config/Twilio');
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->assertNull(self::getContainer()->get(IntegrationRepository::class)->findOneBy(['name' => TwilioIntegration::NAME]));
    }

    public function testKeysAreRequiredOnlyWhilePublished(): void
    {
        // opens the config page directly: no settings row exists until the page creates it
        $this->assertNull(self::getContainer()->get(IntegrationRepository::class)->findOneBy(['name' => TwilioIntegration::NAME]));

        $crawler     = $this->client->request('GET', '/s/plugins/config/Twilio');
        $this->assertResponseIsSuccessful();
        $form        = $crawler->selectButton('integration_config[buttons][save]')->form();
        $isPublished = $form['integration_config[isPublished]'];
        $this->assertInstanceOf(ChoiceFormField::class, $isPublished);
        $isPublished->select('1');

        $crawler = $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->assertCount(2, $crawler->filter('.has-error #integration_config_apiKeys_username, .has-error #integration_config_apiKeys_password'));

        $this->em->clear();
        $integrationConfig = self::getContainer()->get(IntegrationRepository::class)->findOneBy(['name' => TwilioIntegration::NAME]);
        $this->assertInstanceOf(Integration::class, $integrationConfig);
        $this->assertFalse($integrationConfig->getIsPublished());
    }

    public function testMigrationMovesLegacyFlatFeatureSettings(): void
    {
        $settings = new Integration();
        $settings->setName(TwilioIntegration::NAME);
        $settings->setFeatureSettings([
            'messaging_service_sid' => 'MG123',
            'frequency_number'      => 5,
            'frequency_time'        => 'WEEK',
            'disable_trackable_urls' => true,
            // emptied with the new form before the migration ran
            'integration' => ['frequency_number' => null],
        ]);
        $this->em->persist($settings);
        $this->em->flush();

        $schema    = $this->connection->createSchemaManager()->introspectSchema();
        $migration = $this->createMigration();
        // flat legacy keys present: the migration must run
        $migration->preUp($schema);
        $migration->up($schema);

        // up() only queues the update, so a dry run changes nothing
        $this->em->clear();
        $this->assertSame(5, self::getContainer()->get(IntegrationRepository::class)->find($settings->getId())?->getFeatureSettings()['frequency_number'] ?? null);

        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }

        $this->em->clear();
        $settings = self::getContainer()->get(IntegrationRepository::class)->find($settings->getId());
        $this->assertInstanceOf(Integration::class, $settings);
        $this->assertSame(
            [
                'disable_trackable_urls' => true,
                'integration'            => ['frequency_number' => null, 'messaging_service_sid' => 'MG123', 'frequency_time' => 'WEEK'],
            ],
            $settings->getFeatureSettings()
        );

        // nothing left to move: the migration is skipped
        $this->expectException(SkipMigration::class);
        $this->createMigration()->preUp($schema);
    }

    public function testMigrationSkipsUndecodableFeatureSettingsWithAWarning(): void
    {
        $corrupt = 'a:1:{s:21:"messaging_service_sid";s:5:"MG123";'; // truncated
        $this->connection->insert(MAUTIC_TABLE_PREFIX.'plugin_integration_settings', [
            'name'             => TwilioIntegration::NAME,
            'is_published'     => 0,
            'supported_features' => serialize([]),
            'api_keys'         => serialize([]),
            'feature_settings' => $corrupt,
        ]);

        $logs      = new TestHandler();
        $migration = new Version20261109130000($this->connection, new Logger('migrations', [$logs]));
        $migration->setPrefix(MAUTIC_TABLE_PREFIX);

        try {
            $migration->preUp($this->connection->createSchemaManager()->introspectSchema());
            $this->fail('The migration should be skipped');
        } catch (SkipMigration) {
        }

        $this->assertTrue($logs->hasWarningThatContains('Twilio feature settings could not be decoded'));
        foreach ($logs->getRecords() as $record) {
            $this->assertStringNotContainsString('MG123', $record->message);
        }
        $this->assertSame(
            $corrupt,
            $this->connection->fetchOne('SELECT feature_settings FROM '.MAUTIC_TABLE_PREFIX.'plugin_integration_settings WHERE name = ?', [TwilioIntegration::NAME])
        );
    }

    private function getRefreshedLeftPanel(): string
    {
        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($response);
        $this->assertSame(1, $response['closeModal'] ?? null);
        $this->assertIsString($response['sidebar'] ?? null);
        $this->assertStringContainsString('<div class="sidebar-content">', $response['sidebar']);

        return $response['sidebar'];
    }

    private function createMigration(): Version20261109130000
    {
        $migration = new Version20261109130000($this->connection, new NullLogger());
        $migration->setPrefix(MAUTIC_TABLE_PREFIX);

        return $migration;
    }
}
