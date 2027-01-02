<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Controller;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Entity\Download;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Helper\ClickthroughHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Event\LeadChangeEvent;
use Mautic\LeadBundle\Helper\ContactTrackingPreferenceHelper;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Entity\Redirect;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A contact who turned tracking off gets no identifier back that would let Mautic or the tracking script recognise
 * them again, even when a cookie or an email link identifies them.
 */
final class OptedOutContactIdentifiersFunctionalTest extends MauticMysqlTestCase
{
    private const string TRACKING_ID = 'optedoutcontactdevice00';

    private const array TRACKING_COOKIES = ['mautic_device_id', 'mautic_referer_id', 'mtc_id'];

    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        $this->configParams['track_contact_by_ip'] = str_contains($this->name(), 'ByIpAddress');

        parent::setUp();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function endpointProvider(): iterable
    {
        yield '/mtc' => [Request::METHOD_GET, '/mtc'];
        yield '/mtc/event' => [Request::METHOD_POST, '/mtc/event'];
    }

    /**
     * A device ID that is still stored after the contact turned tracking off, like one given out while the choice was being saved.
     */
    #[DataProvider('endpointProvider')]
    public function testADeviceIdLeftAfterTrackingWasTurnedOffIsForgottenWhenUsed(string $method, string $uri): void
    {
        $contact = $this->createContactWithTrackedDevice(false);
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request($method, $uri, ['page_url' => 'https://example.com/']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertNotSame($contact->getId(), $response['id'], 'the visitor is not recognised as the contact');
        $this->assertNotSame(self::TRACKING_ID, $response['device_id'], 'the device ID is not handed back to the script');
        $this->assertNotInstanceOf(
            LeadDevice::class,
            $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadDeviceRepository::class)->findOneBy(['trackingId' => self::TRACKING_ID]),
            'the device ID no longer leads back to the contact'
        );
        $this->assertSame(0, $this->getContainer()->get(\Mautic\PageBundle\Entity\HitRepository::class)->count(['lead' => $contact]), 'the page view is not recorded for the contact');
    }

    /**
     * Otherwise the new anonymous contact would be merged back into their profile once a form or an email link identifies it.
     */
    #[DataProvider('endpointProvider')]
    public function testABrowserThatTurnedTrackingOffGetsNoNewContactOrCookie(string $method, string $uri): void
    {
        $this->createContactWithTrackedDevice(false);
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));
        $contacts = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadRepository::class)->count([]);

        $this->client->request($method, $uri, ['page_url' => 'https://example.com/'], [], ['REMOTE_ADDR' => '203.0.113.70']);
        $this->assertResponseIsSuccessful();

        $this->assertSame([], $this->getTrackingCookiesWritten(), 'no new tracking cookie is written in the same response');
        $this->assertSame($contacts, $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadRepository::class)->count([]), 'no new contact is created');
        $this->assertSame(0, $this->getContainer()->get(\Mautic\PageBundle\Entity\HitRepository::class)->count([]), 'and no page view is recorded');
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function requestThatWritesToTheContactProvider(): iterable
    {
        $endpoints = [
            '/mtracking.gif' => Request::METHOD_GET,
            '/mtc/event'     => Request::METHOD_POST,
        ];

        foreach ($endpoints as $uri => $method) {
            // Sent by mt('send', 'pageview', {tags: ...}), which saves the contact of the request
            yield $uri.' with tags' => [$method, $uri, ['tags' => 'newsletter,-webinar']];
            // The company is linked to the contact of the request
            yield $uri.' with a company' => [$method, $uri, ['company' => 'Example Ltd']];
            yield $uri.' with a publicly updatable field' => [$method, $uri, ['firstname' => 'Somebody']];
            yield $uri.' with all of them' => [$method, $uri, ['tags' => 'newsletter', 'company' => 'Example Ltd', 'firstname' => 'Somebody']];
        }
    }

    /**
     * Tags, a company or a field value in the request must not turn the visitor into a saved contact either.
     *
     * @param array<string, string> $parameters
     */
    #[DataProvider('requestThatWritesToTheContactProvider')]
    public function testABrowserThatTurnedTrackingOffGetsNoNewContactFromARequestThatWritesToIt(string $method, string $uri, array $parameters): void
    {
        $contact = $this->createContactWithTrackedDevice(false);
        $this->makeFirstnamePubliclyUpdatable();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));
        $contacts = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadRepository::class)->count([]);

        $this->client->request($method, $uri, ['page_url' => 'https://example.com/'] + $parameters, [], ['REMOTE_ADDR' => '203.0.113.71']);
        $this->assertResponseIsSuccessful();

        $this->assertSame([], $this->getTrackingCookiesWritten(), 'no new tracking cookie is written');
        $this->assertSame($contacts, $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadRepository::class)->count([]), 'no new contact is created');
        $this->assertSame(0, $this->getContainer()->get(\Mautic\PageBundle\Entity\HitRepository::class)->count([]), 'no page view is recorded');
        $this->assertSame(0, $this->getContainer()->get(\Mautic\LeadBundle\Entity\CompanyRepository::class)->count([]), 'no company is created for a visitor that is not saved');

        $this->em->clear();
        $contact = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadRepository::class)->getEntity($contact->getId());
        $this->assertInstanceOf(Lead::class, $contact);
        $this->assertCount(0, $contact->getTags(), 'and the contact who turned tracking off gets none of it');
        $this->assertNull($contact->getFirstname());
    }

    /**
     * A visitor Mautic does track still gets what the request sends, so only the opted-out browser is left alone.
     *
     * @param array<string, string> $parameters
     */
    #[DataProvider('requestThatWritesToTheContactProvider')]
    public function testARequestThatWritesToTheContactStillWorksForATrackedVisitor(string $method, string $uri, array $parameters): void
    {
        $contact = $this->createContactWithTrackedDevice(true);
        $this->makeFirstnamePubliclyUpdatable();
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request($method, $uri, ['page_url' => 'https://example.com/'] + $parameters, [], ['REMOTE_ADDR' => '203.0.113.72']);
        $this->assertResponseIsSuccessful();

        $this->assertSame(1, $this->getContainer()->get(\Mautic\PageBundle\Entity\HitRepository::class)->count(['lead' => $contact]), 'the page view is recorded for the contact');

        $this->em->clear();
        $contact = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadRepository::class)->getEntity($contact->getId());
        $this->assertInstanceOf(Lead::class, $contact);

        if (isset($parameters['tags'])) {
            $this->assertSame(['newsletter'], array_values(array_map(static fn (Tag $tag): string => $tag->getTag(), $contact->getTags()->toArray())));
        }

        if (isset($parameters['company'])) {
            $this->assertSame('Example Ltd', $contact->getCompany());
        }

        if (isset($parameters['firstname'])) {
            $this->assertSame('Somebody', $contact->getFirstname());
        }
    }

    /**
     * With "Identify visitors by IP" on, a request without a cookie finds a contact by the IP address alone.
     */
    #[DataProvider('trackingChoiceProvider')]
    public function testAContactWhoTurnedTrackingOffIsNotFoundByIpAddress(bool $allowsTracking): void
    {
        $contact   = $this->createContact($allowsTracking);
        $ipAddress = new IpAddress('203.0.113.71');
        $contact->addIpAddress($ipAddress);
        $this->em->persist($ipAddress);
        $this->em->persist($contact);
        $this->em->flush();

        $this->client->request(Request::METHOD_POST, '/mtc/event', ['page_url' => 'https://example.com/'], [], ['REMOTE_ADDR' => '203.0.113.71']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $hits     = $this->getContainer()->get(\Mautic\PageBundle\Entity\HitRepository::class)->count(['lead' => $contact]);

        if ($allowsTracking) {
            $this->assertSame($contact->getId(), $response['id']);
            $this->assertSame(1, $hits);

            return;
        }

        $this->assertNotSame($contact->getId(), $response['id'], 'sharing the IP address does not bring the contact back');
        $this->assertSame(0, $hits, 'the page view does not land on their profile');
    }

    /**
     * Before device tracking, a session cookie named the cookie that held the contact ID, and a request can still send the ID itself.
     */
    #[DataProvider('trackingChoiceProvider')]
    public function testAContactWhoTurnedTrackingOffIsNotFoundByTheLegacySessionCookie(bool $allowsTracking): void
    {
        $contact = $this->createContact($allowsTracking);
        $this->makeFirstnamePubliclyUpdatable();
        $this->client->getCookieJar()->set(new Cookie('mautic_session_id', 'legacysession0001'));
        $contacts = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadRepository::class)->count([]);

        $this->client->request(
            Request::METHOD_POST,
            '/mtc/event',
            ['page_url' => 'https://example.com/', 'mtc_id' => (string) $contact->getId(), 'tags' => 'newsletter', 'firstname' => 'Somebody'],
            [],
            ['REMOTE_ADDR' => '203.0.113.73']
        );
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $hits     = $this->getContainer()->get(\Mautic\PageBundle\Entity\HitRepository::class)->count(['lead' => $contact]);

        $this->em->clear();
        $contact = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadRepository::class)->getEntity($contact->getId());
        $this->assertInstanceOf(Lead::class, $contact);
        $tags = array_values(array_map(static fn (Tag $tag): string => $tag->getTag(), $contact->getTags()->toArray()));

        if ($allowsTracking) {
            $this->assertSame($contact->getId(), $response['id']);
            $this->assertSame(1, $hits);
            $this->assertSame(['newsletter'], $tags);
            $this->assertSame('Somebody', $contact->getFirstname());

            return;
        }

        $this->assertNotSame($contact->getId(), $response['id'], 'the old cookie does not bring the contact back');
        $this->assertSame(0, $hits, 'the page view does not land on their profile');
        $this->assertSame([], $tags, 'and neither does a tag');
        $this->assertNull($contact->getFirstname(), 'or a field value');
        $this->assertSame([], $this->getTrackingCookiesWritten(), 'no new tracking cookie is written');
        $this->assertSame($contacts, $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadRepository::class)->count([]), 'and no new contact is created');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function trackingChoiceProvider(): iterable
    {
        yield 'tracking allowed' => [true];
        yield 'tracking turned off' => [false];
    }

    /**
     * Unique clicks and hits are counted by distinct tracking ID, so two clicks of the same contact need the same value.
     */
    public function testHitsOfAContactWhoTurnedTrackingOffShareOneValueThatLeadsToNoDevice(): void
    {
        $contact = $this->createContactWithTrackedDevice(false);

        $this->clickEmailLink($contact);
        $this->client->request(Request::METHOD_GET, $this->client->getRequest()->getRequestUri());

        $trackingIds = array_map(
            static fn (Hit $hit): string => (string) $hit->getTrackingId(),
            $this->getContainer()->get(\Mautic\PageBundle\Entity\HitRepository::class)->findBy(['lead' => $contact])
        );
        $this->assertCount(2, $trackingIds, 'both clicks are still recorded');
        $this->assertCount(1, array_unique($trackingIds), 'and count as one unique click');
        $this->assertNotSame(self::TRACKING_ID, $trackingIds[0]);
        $this->assertNotInstanceOf(LeadDevice::class, $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadDeviceRepository::class)->findOneBy(['trackingId' => $trackingIds[0]]));
        $this->assertSame([], $this->getTrackingCookiesWritten(), 'the value is never sent to the browser');
    }

    #[DataProvider('endpointProvider')]
    public function testMtcStillRecognisesAContactWhoAllowsTracking(string $method, string $uri): void
    {
        $contact = $this->createContactWithTrackedDevice(true);
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', self::TRACKING_ID));

        $this->client->request($method, $uri, ['page_url' => 'https://example.com/']);
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($contact->getId(), $response['id']);
        $this->assertNotEmpty($response['device_id']);
    }

    public function testEmailLinkWritesNoTrackingCookieForAContactWhoTurnedTrackingOff(): void
    {
        $this->clickEmailLink($this->createContact(false));

        $this->assertResponseStatusCodeSame(302);
        $this->assertSame([], $this->getTrackingCookiesWritten());
    }

    public function testEmailLinkStoresNoTrackingIdForAContactWhoTurnedTrackingOff(): void
    {
        $contact = $this->createContact(false);

        $this->clickEmailLink($contact);

        $this->assertResponseStatusCodeSame(302);
        $this->assertSame(1, $this->getContainer()->get(\Mautic\PageBundle\Entity\HitRepository::class)->count(['lead' => $contact]), 'the click is still recorded');

        $this->assertNoDeviceHasATrackingId($contact);
    }

    public function testAssetLinkStoresNoTrackingIdForAContactWhoTurnedTrackingOff(): void
    {
        $contact = $this->createContact(false);

        $asset = new Asset();
        $asset->setTitle('Remote asset');
        $asset->setAlias('opted-out-asset');
        $asset->setStorageLocation('remote');
        $asset->setRemotePath('https://example.com/asset.pdf');
        $this->em->persist($asset);
        $this->em->flush();

        $this->client->followRedirects(false);
        $this->client->request(
            Request::METHOD_GET,
            sprintf('/asset/%s?ct=%s', $asset->getSlug(), ClickthroughHelper::encodeArrayForUrl(['lead' => $contact->getId()]))
        );

        $this->assertResponseStatusCodeSame(302);
        $this->assertSame([], $this->getTrackingCookiesWritten());
        $this->assertSame(1, $this->getContainer()->get(\Mautic\AssetBundle\Entity\DownloadRepository::class)->count(['lead' => $contact]), 'the download is still recorded');

        $this->em->clear();
        $asset = $this->getContainer()->get(\Mautic\AssetBundle\Entity\AssetRepository::class)->find($asset->getId());
        $this->assertInstanceOf(Asset::class, $asset);
        $this->assertSame(1, $asset->getDownloadCount());
        $this->assertSame(0, $asset->getUniqueDownloadCount(), 'without an identifier the download does not count as unique');
        $this->assertNoDeviceHasATrackingId($contact);
    }

    public function testAnEarlierVisitorsActivityIsNotMovedToAContactWhoTurnedTrackingOff(): void
    {
        $visitor = $this->createContactWithTrackedDevice(true);
        $contact = new Lead();
        $this->em->persist($contact);

        $hit = new Hit();
        $hit->setDateHit(new \DateTime());
        $hit->setCode(200);
        $hit->setTrackingId(self::TRACKING_ID);
        $hit->setLead($visitor);
        $this->em->persist($hit);

        $download = new Download();
        $download->setDateDownload(new \DateTime());
        $download->setCode(200);
        $download->setTrackingId(self::TRACKING_ID);
        $download->setLead($visitor);
        $this->em->persist($download);
        $this->em->flush();

        // What the contact tracker announces when the browser of the visitor turns out to belong to a contact without a tracking ID
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(
            new LeadChangeEvent($visitor, self::TRACKING_ID, $contact, null),
        );

        $this->em->clear();
        $hit = $this->getContainer()->get(\Mautic\PageBundle\Entity\HitRepository::class)->find($hit->getId());
        $this->assertInstanceOf(Hit::class, $hit);
        $this->assertSame($visitor->getId(), $hit->getLead()->getId(), 'the page hit stays with the visitor');
        $this->assertSame(self::TRACKING_ID, $hit->getTrackingId());
        $download = $this->getContainer()->get(\Mautic\AssetBundle\Entity\DownloadRepository::class)->find($download->getId());
        $this->assertInstanceOf(Download::class, $download);
        $this->assertSame($visitor->getId(), $download->getLead()->getId(), 'the download stays with the visitor');
        $this->assertSame(self::TRACKING_ID, $download->getTrackingId());
    }

    public function testEmailLinkStillWritesTrackingCookiesForAContactWhoAllowsTracking(): void
    {
        $contact = $this->createContact(true);

        $this->clickEmailLink($contact);

        $this->assertResponseStatusCodeSame(302);
        $this->assertSame(self::TRACKING_COOKIES, $this->getTrackingCookiesWritten());

        $device = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadDeviceRepository::class)->findOneBy(['lead' => $contact]);
        $this->assertInstanceOf(LeadDevice::class, $device);
        $this->assertNotNull($device->getTrackingId());
    }

    public function testAVisitorWithoutASavedContactAllowsTracking(): void
    {
        $this->assertTrue(self::getContainer()->get(ContactTrackingPreferenceHelper::class)->allowsActivityTracking(new Lead()));
    }

    private function makeFirstnamePubliclyUpdatable(): void
    {
        $field = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadFieldRepository::class)->findOneBy(['alias' => 'firstname']);
        $this->assertInstanceOf(\Mautic\LeadBundle\Entity\LeadField::class, $field);
        $field->setIsPubliclyUpdatable(true);
        $this->em->persist($field);
        $this->em->flush();
    }

    private function createContact(bool $allowsTracking): Lead
    {
        $contact = new Lead();
        $contact->setEmail('opted-out@example.com');
        $this->em->persist($contact);
        $this->em->flush();

        self::getContainer()->get(ContactTrackingPreferenceHelper::class)->setActivityTracking($contact, $allowsTracking, 'test');

        $this->logoutUser();

        return $contact;
    }

    private function createContactWithTrackedDevice(bool $allowsTracking): Lead
    {
        $contact = $this->createContact($allowsTracking);

        $device = new LeadDevice();
        $device->setLead($contact);
        $device->setTrackingId(self::TRACKING_ID);
        $device->setDateAdded(new \DateTime());
        $device->setDevice('desktop');
        $this->em->persist($device);
        $this->em->flush();

        return $contact;
    }

    private function clickEmailLink(Lead $contact): void
    {
        $stat = new Stat();
        $stat->setTrackingHash('optedoutcontactstat0001');
        $stat->setDateSent(new \DateTime());
        $stat->setEmailAddress((string) $contact->getEmail());
        $stat->setLead($contact);
        $this->em->persist($stat);

        $redirect = new Redirect();
        $redirect->setUrl('https://example.com/');
        $redirect->setRedirectId('optedoutcontactredirect');
        $this->em->persist($redirect);
        $this->em->flush();

        $ct = ClickthroughHelper::encodeArrayForUrl([
            'source' => [],
            'email'  => null,
            'stat'   => $stat->getTrackingHash(),
            'lead'   => $contact->getId(),
        ]);

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), $ct));
    }

    private function assertNoDeviceHasATrackingId(Lead $contact): void
    {
        $devices = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadDeviceRepository::class)->findBy(['lead' => $contact]);
        $this->assertNotEmpty($devices);
        foreach ($devices as $device) {
            $this->assertNull($device->getTrackingId(), 'the device gets no new tracking ID');
        }
    }

    /**
     * @return string[]
     */
    private function getTrackingCookiesWritten(): array
    {
        $written = [];
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            // A deleted cookie comes with an empty value, only a written one counts
            if ('' !== (string) $cookie->getValue() && in_array($cookie->getName(), self::TRACKING_COOKIES, true)) {
                $written[] = $cookie->getName();
            }
        }
        sort($written);

        return $written;
    }
}
