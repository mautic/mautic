<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\PageBundle\Entity\HitRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Global Privacy Control and Do Not Track each stop tracking unless their own setting is turned off.
 */
final class PrivacySignalSettingsFunctionalTest extends MauticMysqlTestCase
{
    private const string TRACKING_ID = 'privacysignaldevice0000';

    private const string GLOBAL_PRIVACY_CONTROL = 'respect_global_privacy_control';

    private const string DO_NOT_TRACK = 'respect_do_not_track';

    private const array HEADERS = [
        self::GLOBAL_PRIVACY_CONTROL => ['HTTP_SEC_GPC' => '1'],
        self::DO_NOT_TRACK           => ['HTTP_DNT' => '1'],
    ];

    private const array SCRIPT_PARAMETERS = [
        self::GLOBAL_PRIVACY_CONTROL => 'global_privacy_control',
        self::DO_NOT_TRACK           => 'do_not_track',
    ];

    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        // Every data set starts with the setting that is turned off
        $turnedOff = $this->providedData()[0] ?? null;

        foreach (array_keys(self::HEADERS) as $setting) {
            $this->configParams[$setting] = $setting !== $turnedOff;
        }

        parent::setUp();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function settingTurnedOffProvider(): iterable
    {
        yield self::GLOBAL_PRIVACY_CONTROL.' off' => [self::GLOBAL_PRIVACY_CONTROL, self::DO_NOT_TRACK];
        yield self::DO_NOT_TRACK.' off' => [self::DO_NOT_TRACK, self::GLOBAL_PRIVACY_CONTROL];
    }

    #[DataProvider('settingTurnedOffProvider')]
    public function testVisitorIsTrackedWhenTheSettingOfTheirSignalIsOff(string $turnedOff, string $stillOn): void
    {
        $contact = $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request(Request::METHOD_GET, '/mtc', ['page_url' => 'https://example.com/'], [], self::HEADERS[$turnedOff] + ['REMOTE_ADDR' => '203.0.113.70']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($contact->getId(), $response['id'], 'the contact is recognised');
        $this->assertNotEmpty($response['device_id']);

        $this->client->request(Request::METHOD_POST, '/mtc/event', ['page_url' => 'https://example.com/', self::SCRIPT_PARAMETERS[$turnedOff] => 'true'], [], ['REMOTE_ADDR' => '203.0.113.70']);
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $this->getContainer()->get(HitRepository::class)->findAll(), 'the signal reported by the tracking script follows the same setting');
    }

    #[DataProvider('settingTurnedOffProvider')]
    public function testTheOtherSignalStillStopsTracking(string $turnedOff, string $stillOn): void
    {
        $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request(Request::METHOD_GET, '/mtc', ['page_url' => 'https://example.com/'], [], self::HEADERS[$stillOn] + ['REMOTE_ADDR' => '203.0.113.71']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertNull($response['id'] ?? null, 'the contact is not recognised');
        $this->assertNull($response['device_id'] ?? null, 'the device is not recognised');

        $this->client->request(Request::METHOD_POST, '/mtc/event', ['page_url' => 'https://example.com/', self::SCRIPT_PARAMETERS[$stillOn] => 'true'], [], ['REMOTE_ADDR' => '203.0.113.71']);
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $this->getContainer()->get(HitRepository::class)->findAll());
    }

    /**
     * After a pixel the tracking script sends the signals with the contact lookup, so the setting decides there too.
     */
    #[DataProvider('settingTurnedOffProvider')]
    public function testContactLookupFromTheScriptFollowsTheSettingOfEachSignal(string $turnedOff, string $stillOn): void
    {
        $contact = $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request(Request::METHOD_GET, '/mtc', [self::SCRIPT_PARAMETERS[$stillOn] => 'true'], [], ['REMOTE_ADDR' => '203.0.113.72']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertNull($response['id'] ?? null, 'the signal whose setting is on still stops the lookup');

        $this->client->request(Request::METHOD_GET, '/mtc', [self::SCRIPT_PARAMETERS[$turnedOff] => 'true'], [], ['REMOTE_ADDR' => '203.0.113.72']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($contact->getId(), $response['id'], 'the contact is recognised when the setting of the signal is off');
        $this->assertNotEmpty($response['device_id']);
    }

    private function createTrackedContact(): Lead
    {
        $contact = new Lead();
        $contact->setEmail('signal@example.com');
        $this->em->persist($contact);

        $device = new LeadDevice();
        $device->setLead($contact);
        $device->setTrackingId(self::TRACKING_ID);
        $device->setDateAdded(new \DateTime());
        $device->setDevice('desktop');
        $this->em->persist($device);
        $this->em->flush();

        $this->logoutUser();

        return $contact;
    }
}
