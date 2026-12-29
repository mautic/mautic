<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Controller;

use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Entity\IpAddressRepository;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\PageBundle\Entity\HitRepository;
use Mautic\PageBundle\Entity\Page;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * The tracking pixel and the /mtc endpoint still answer a visitor Mautic doesn't track, but don't recognise them,
 * set no tracking cookie and store nothing that identifies them.
 */
final class UntrackedVisitorPixelFunctionalTest extends MauticMysqlTestCase
{
    private const string TRACKING_ID = 'untrackedpixeldevice000';

    private const string EXCLUDED_IP = '203.0.113.64';

    protected function setUp(): void
    {
        $this->configParams['do_not_track_ips'] = [self::EXCLUDED_IP];

        parent::setUp();
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function privacySignalProvider(): iterable
    {
        yield 'Do Not Track' => [['HTTP_DNT' => '1']];
        yield 'Global Privacy Control' => [['HTTP_SEC_GPC' => '1']];
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function endpointAndPrivacySignalProvider(): iterable
    {
        foreach (self::privacySignalProvider() as $signal => [$server]) {
            yield '/mtc, '.$signal => [Request::METHOD_GET, '/mtc', $server];
            yield '/mtc/event, '.$signal => [Request::METHOD_POST, '/mtc/event', $server];
        }
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('endpointAndPrivacySignalProvider')]
    public function testMtcDoesNotRecogniseAPreviouslyTrackedVisitor(string $method, string $uri, array $server): void
    {
        $contact = $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));
        $this->client->getCookieJar()->set(new Cookie('mtc_id', (string) $contact->getId()));

        $this->client->request($method, $uri, ['page_url' => 'https://example.com/'], [], $server + ['REMOTE_ADDR' => '203.0.113.60']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertNull($response['id'] ?? null, 'the contact is not recognised');
        $this->assertNull($response['sid'] ?? null, 'the device is not recognised');
        $this->assertNull($response['device_id'] ?? null, 'the device is not recognised');
        $this->assertNoTrackingCookieSet();
        $this->assertIpAddressNotStored('203.0.113.60');
        $this->assertCount(0, $this->getContainer()->get(HitRepository::class)->findAll());
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('endpointAndPrivacySignalProvider')]
    public function testMtcDoesNotCreateAContactForANewVisitor(string $method, string $uri, array $server): void
    {
        $this->logoutUser();
        $contacts = $this->getContainer()->get(LeadRepository::class)->count([]);

        $this->client->request($method, $uri, ['page_url' => 'https://example.com/'], [], $server + ['REMOTE_ADDR' => '203.0.113.61']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertNull($response['id'] ?? null);
        $this->assertNoTrackingCookieSet();
        $this->assertIpAddressNotStored('203.0.113.61');
        $this->assertSame($contacts, $this->getContainer()->get(LeadRepository::class)->count([]));
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('privacySignalProvider')]
    public function testPixelDoesNotRecogniseAPreviouslyTrackedVisitor(array $server): void
    {
        $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request(Request::METHOD_GET, '/mtracking.gif', ['page_url' => 'https://example.com/'], [], $server + ['REMOTE_ADDR' => '203.0.113.62']);
        $this->assertResponseIsSuccessful();

        $this->assertNoTrackingCookieSet();
        $this->assertIpAddressNotStored('203.0.113.62');
        $this->assertCount(0, $this->getContainer()->get(HitRepository::class)->findAll());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function endpointAndScriptSignalProvider(): iterable
    {
        foreach (['do_not_track', 'global_privacy_control'] as $parameter) {
            yield '/mtc/event, '.$parameter => [Request::METHOD_POST, '/mtc/event', $parameter];
            yield '/mtracking.gif, '.$parameter => [Request::METHOD_GET, '/mtracking.gif', $parameter];
        }
    }

    /**
     * The tracking script reports both signals as parameters, which count the same as the headers.
     */
    #[DataProvider('endpointAndScriptSignalProvider')]
    public function testSignalReportedByTheScriptStopsTracking(string $method, string $uri, string $parameter): void
    {
        $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));
        $contacts = $this->getContainer()->get(LeadRepository::class)->count([]);

        $this->client->request($method, $uri, ['page_url' => 'https://example.com/', $parameter => 'true'], [], ['REMOTE_ADDR' => '203.0.113.66']);
        $this->assertResponseIsSuccessful();

        $this->assertNoTrackingCookieSet();
        $this->assertIpAddressNotStored('203.0.113.66');
        $this->assertCount(0, $this->getContainer()->get(HitRepository::class)->findAll());
        $this->assertSame($contacts, $this->getContainer()->get(LeadRepository::class)->count([]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function reportedSignalProvider(): iterable
    {
        foreach (['do_not_track', 'global_privacy_control'] as $parameter) {
            yield $parameter.' as true' => [$parameter, 'true'];
            yield $parameter.' as 1' => [$parameter, '1'];
            yield $parameter.' with spaces and capitals' => [$parameter, ' TRUE '];
        }
    }

    /**
     * After a pixel the script asks who the visitor is, and sends the signals of that page view along.
     */
    #[DataProvider('reportedSignalProvider')]
    public function testContactLookupWithASignalFromTheScriptDoesNotRecogniseTheVisitor(string $parameter, string $value): void
    {
        $contact = $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));
        $this->client->getCookieJar()->set(new Cookie('mtc_id', (string) $contact->getId()));

        $this->client->request(Request::METHOD_GET, '/mtc', [$parameter => $value], [], ['REMOTE_ADDR' => '203.0.113.68']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertNull($response['id'] ?? null, 'the contact is not recognised');
        $this->assertNull($response['device_id'] ?? null, 'the device is not recognised');
        $this->assertNoTrackingCookieSet();
        $this->assertIpAddressNotStored('203.0.113.68');
    }

    /**
     * The query of a tracking pixel the way a site can have written it, and whether the server reads a signal in it.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function rawSignalQueryProvider(): iterable
    {
        yield 'a space before the name' => ['%20do_not_track=1', true];
        yield 'a plus before the name' => ['+global_privacy_control=true', true];
        yield 'dots in the name' => ['do.not.track=1', true];
        yield 'spaces around the value' => ['do_not_track=%20true%20', true];
        yield 'null bytes around the value' => ['do_not_track=%00true%00', true];
        yield 'the last value is true' => ['do_not_track=false&do_not_track=true', true];
        yield 'the last value is false' => ['do_not_track=true&do_not_track=false', false];
        yield 'an array after the value' => ['do_not_track=true&do_not_track[]=false', false];
        yield 'non-breaking spaces around the value' => ['do_not_track=%C2%A0true%C2%A0', false];
        yield 'another name that starts the same' => ['do_not_tracking=true', false];
    }

    /**
     * The script passes the signal parameters of a pixel on to the contact lookup untouched, so both requests have to
     * read the same query the same way: a visitor the pixel left untracked must not be recognised right after.
     */
    #[DataProvider('rawSignalQueryProvider')]
    public function testContactLookupReadsTheSignalParametersTheWayThePixelDoes(string $query, bool $signalReported): void
    {
        $contact = $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request(Request::METHOD_GET, '/mtracking.gif?page_url=https%3A%2F%2Fexample.com%2F&'.$query, [], [], ['REMOTE_ADDR' => '203.0.113.73']);
        $this->assertResponseIsSuccessful();
        $hits = $this->getContainer()->get(\Mautic\PageBundle\Entity\HitRepository::class)->count([]);
        $this->assertSame($signalReported ? 0 : 1, $hits, 'the pixel');

        $this->client->request(Request::METHOD_GET, '/mtc?'.$query, [], [], ['REMOTE_ADDR' => '203.0.113.73']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($signalReported ? null : $contact->getId(), $response['id'] ?? null, 'the lookup');
    }

    #[DataProvider('scriptSignalProvider')]
    public function testContactLookupWithASignalReportedAsFalseStillRecognisesTheVisitor(string $parameter): void
    {
        $contact = $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request(Request::METHOD_GET, '/mtc', [$parameter => 'false'], [], ['REMOTE_ADDR' => '203.0.113.69']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($contact->getId(), $response['id']);
    }

    /**
     * The script only takes the events of a page view that was tracked, which it tells by the success key.
     */
    #[DataProvider('scriptSignalProvider')]
    public function testOnlyATrackedPageViewAnswersWithSuccess(string $parameter): void
    {
        $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request(Request::METHOD_POST, '/mtc/event', ['page_url' => 'https://example.com/', $parameter => 'true'], [], ['REMOTE_ADDR' => '203.0.113.72']);
        $untracked = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertArrayNotHasKey('success', $untracked);
        $this->assertSame([], $untracked['events']);

        $this->client->request(Request::METHOD_POST, '/mtc/event', ['page_url' => 'https://example.com/', $parameter => 'false'], [], ['REMOTE_ADDR' => '203.0.113.72']);
        $tracked = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(1, $tracked['success']);
        $this->assertArrayHasKey('events', $tracked);
    }

    #[DataProvider('endpointAndScriptSignalProvider')]
    public function testSignalReportedAsFalseByTheScriptKeepsTracking(string $method, string $uri, string $parameter): void
    {
        $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request($method, $uri, ['page_url' => 'https://example.com/', $parameter => 'false'], [], ['REMOTE_ADDR' => '203.0.113.67']);
        $this->assertResponseIsSuccessful();

        $this->assertCount(1, $this->getContainer()->get(HitRepository::class)->findAll());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function scriptSignalProvider(): iterable
    {
        yield 'do_not_track' => ['do_not_track'];
        yield 'global_privacy_control' => ['global_privacy_control'];
    }

    /**
     * On a landing page the parameter is part of the link, so it's whoever wrote the link speaking, not the visitor.
     */
    #[DataProvider('scriptSignalProvider')]
    public function testSignalInALandingPageLinkKeepsTracking(string $parameter): void
    {
        $page = new Page();
        $page->setIsPublished(true);
        $page->setTitle('Script signal in the link');
        $page->setAlias('script-signal-in-the-link');
        $page->setTemplate('Blank');
        $page->setCustomHtml('Landing page content');
        $page->setLanguage('en');
        $this->em->persist($page);

        $contact = $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request(Request::METHOD_GET, '/script-signal-in-the-link', [$parameter => '1'], [], ['REMOTE_ADDR' => '203.0.113.68']);
        $this->assertResponseIsSuccessful();

        $hits = $this->getContainer()->get(HitRepository::class)->findBy(['page' => $page->getId()]);
        $this->assertCount(1, $hits);
        $this->assertSame($contact->getId(), $hits[0]->getLead()->getId());
        $this->assertSame($hits[0]->getTrackingId(), $this->client->getCookieJar()->get('mautic_device_id')?->getValue());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function endpointProvider(): iterable
    {
        yield '/mtc' => [Request::METHOD_GET, '/mtc'];
        yield '/mtc/event' => [Request::METHOD_POST, '/mtc/event'];
    }

    #[DataProvider('endpointProvider')]
    public function testMtcStillRecognisesATrackedVisitor(string $method, string $uri): void
    {
        $contact = $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request($method, $uri, ['page_url' => 'https://example.com/'], [], ['REMOTE_ADDR' => '203.0.113.63']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($contact->getId(), $response['id']);
        $this->assertNotEmpty($response['device_id']);
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function excludedVisitorProvider(): iterable
    {
        $bot = ['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'REMOTE_ADDR' => '203.0.113.65'];

        yield '/mtc, excluded IP address' => [Request::METHOD_GET, '/mtc', ['REMOTE_ADDR' => self::EXCLUDED_IP]];
        yield '/mtc/event, excluded IP address' => [Request::METHOD_POST, '/mtc/event', ['REMOTE_ADDR' => self::EXCLUDED_IP]];
        yield '/mtc, bot' => [Request::METHOD_GET, '/mtc', $bot];
        yield '/mtc/event, bot' => [Request::METHOD_POST, '/mtc/event', $bot];
    }

    /**
     * Excluded addresses and bots aren't tracked either, so they aren't recognised from an earlier cookie.
     *
     * @param array<string, string> $server
     */
    #[DataProvider('excludedVisitorProvider')]
    public function testMtcDoesNotRecogniseAnExcludedVisitor(string $method, string $uri, array $server): void
    {
        $this->createTrackedContact();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request($method, $uri, ['page_url' => 'https://example.com/'], [], $server);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertNull($response['id'] ?? null);
        $this->assertNull($response['device_id'] ?? null);
        $this->assertNoTrackingCookieSet();
    }

    private function createTrackedContact(): Lead
    {
        $contact = new Lead();
        $contact->setEmail('pixel@example.com');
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

    private function assertNoTrackingCookieSet(): void
    {
        $set = [];
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            // Deleting a cookie is fine, writing one is not. A deleted cookie comes with an empty value.
            if ('' !== (string) $cookie->getValue()) {
                $set[] = $cookie->getName();
            }
        }

        $this->assertSame([], array_values(array_intersect(['mautic_device_id', 'mtc_id', 'mautic_referer_id', 'mautic_session_id'], $set)));
    }

    private function assertIpAddressNotStored(string $address): void
    {
        $this->assertNotInstanceOf(IpAddress::class, $this->getContainer()->get(IpAddressRepository::class)->findOneBy(['ipAddress' => $address]), "the visitor's IP address is not stored");
    }
}
