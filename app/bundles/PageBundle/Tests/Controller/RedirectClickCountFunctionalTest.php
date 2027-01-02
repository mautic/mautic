<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Controller;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Entity\Download;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Helper\ClickthroughHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Entity\Redirect;
use Mautic\PageBundle\Entity\Trackable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie as BrowserKitCookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A click from a visitor Mautic doesn't track still redirects and counts, but nothing links it to the visitor.
 */
final class RedirectClickCountFunctionalTest extends MauticMysqlTestCase
{
    private const EMAIL_ID     = 5;
    private const CONTACT_MAIL = 'clicker@example.com';

    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        $this->configParams['aggregate_analytics'] = !str_contains($this->name(), 'AggregateAnalyticsOff');
        $this->configParams['track_link_clicks']   = !str_contains($this->name(), 'LinkTrackingOff');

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
     * @param array<string, string> $server
     */
    #[DataProvider('privacySignalProvider')]
    public function testUntrackedClickIsCountedWithoutLinkingItToTheVisitor(array $server): void
    {
        [$redirect, $contact] = $this->createLink();

        $target = $this->click($redirect, $contact, $server + ['REMOTE_ADDR' => '203.0.113.40']);

        // No contact data is put into a URL that goes to another site, tokens fall back to their default or to nothing
        $this->assertSame('https://example.com/offer?who=&name=there', urldecode($target));
        $this->assertSame([1, 0], $this->getRedirectCounts($redirect));
        $this->assertSame([1, 0], $this->getTrackableCounts($redirect));
        $this->assertCount(0, $this->em->getRepository(Hit::class)->findBy(['redirect' => $redirect->getId()]));
        $this->assertNotInstanceOf(IpAddress::class, $this->em->getRepository(IpAddress::class)->findOneBy(['ipAddress' => '203.0.113.40']), 'the visitor\'s IP address is not stored');
        $cookies = array_map(static fn (\Symfony\Component\HttpFoundation\Cookie $cookie): string => $cookie->getName(), $this->client->getResponse()->headers->getCookies());
        $this->assertSame([], array_intersect(['mautic_device_id', 'mtc_id', 'mautic_referer_id'], $cookies));
    }

    public function testTrackedClickIsStillLinkedToTheContact(): void
    {
        [$redirect, $contact] = $this->createLink();

        $target = $this->click($redirect, $contact, []);

        // Contact tokens in the URL are still replaced for a tracked contact
        $this->assertStringNotContainsStringIgnoringCase('contactfield', urldecode($target));
        $this->assertCount(1, $this->em->getRepository(Hit::class)->findBy(['redirect' => $redirect->getId()]));
    }

    public function testClickIsCountedWithoutLinkingItToTheContactWhileLinkTrackingOff(): void
    {
        [$redirect, $contact] = $this->createLink();

        $target = $this->click($redirect, $contact, ['REMOTE_ADDR' => '203.0.113.42']);

        // No contact data is put into the link, tokens fall back to their default or to nothing
        $this->assertSame('https://example.com/offer?who=&name=there', urldecode($target));
        $this->assertSame([1, 0], $this->getRedirectCounts($redirect));
        $this->assertSame([1, 0], $this->getTrackableCounts($redirect));
        $this->assertCount(0, $this->em->getRepository(Hit::class)->findBy(['redirect' => $redirect->getId()]));
        $this->assertNotInstanceOf(IpAddress::class, $this->em->getRepository(IpAddress::class)->findOneBy(['ipAddress' => '203.0.113.42']), 'the visitor\'s IP address is not stored');
        $cookies = array_map(static fn (\Symfony\Component\HttpFoundation\Cookie $cookie): string => $cookie->getName(), $this->client->getResponse()->headers->getCookies());
        $this->assertSame([], array_intersect(['mautic_device_id', 'mtc_id', 'mautic_referer_id'], $cookies));
    }

    public function testTheLinkedPageMayStillTrackTheVisitorWhileLinkTrackingOff(): void
    {
        [$redirect, $contact] = $this->createLink();

        $this->click($redirect, $contact, ['REMOTE_ADDR' => '203.0.113.42']);

        $this->assertSame('', $this->getBlockedTrackingCookieValue(), 'only the click goes untracked, not the visitor');
    }

    public function testTheLinkedPageIsToldNotToTrackAnUntrackableVisitorWhileLinkTrackingOff(): void
    {
        [$redirect, $contact] = $this->createLink();

        $this->click($redirect, $contact, ['REMOTE_ADDR' => '203.0.113.42', 'HTTP_DNT' => '1']);

        $this->assertSame('1', $this->getBlockedTrackingCookieValue());
    }

    public function testTrackedClickIsCounted(): void
    {
        [$redirect, $contact] = $this->createLink();

        $this->click($redirect, $contact, []);

        $this->assertSame([1, 1], $this->getRedirectCounts($redirect));
    }

    public function testTrackedClickIsNotCountedWhileAggregateAnalyticsOff(): void
    {
        [$redirect, $contact] = $this->createLink();

        $this->click($redirect, $contact, []);

        $this->assertSame([0, 0], $this->getRedirectCounts($redirect));
        $this->assertSame([0, 0], $this->getTrackableCounts($redirect));
        $this->assertCount(1, $this->em->getRepository(Hit::class)->findBy(['redirect' => $redirect->getId()]), 'the click is still recorded on the contact');
    }

    public function testClickFromABotIsNotCounted(): void
    {
        [$redirect, $contact] = $this->createLink();

        $this->click($redirect, $contact, [
            'HTTP_DNT'        => '1',
            'REMOTE_ADDR'     => '203.0.113.41',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
        ]);

        $this->assertSame([0, 0], $this->getRedirectCounts($redirect));
    }

    public function testUntrackedClickIsNotCountedWhileAggregateAnalyticsOff(): void
    {
        [$redirect, $contact] = $this->createLink();

        $this->click($redirect, $contact, ['HTTP_DNT' => '1']);

        $this->assertSame([0, 0], $this->getRedirectCounts($redirect));
        $this->assertSame([0, 0], $this->getTrackableCounts($redirect));
    }

    public function testUntrackedClickWithoutClickthroughIsNotCounted(): void
    {
        [$redirect] = $this->createLink();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/r/'.$redirect->getRedirectId(), [], [], ['HTTP_DNT' => '1']);
        $this->assertResponseStatusCodeSame(Response::HTTP_FOUND);

        $this->assertSame([0, 0], $this->getRedirectCounts($redirect));
    }

    public function testUntrackedClickWithABrokenClickthroughIsNotCounted(): void
    {
        [$redirect] = $this->createLink();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/r/'.$redirect->getRedirectId(), ['ct' => 'not-a-clickthrough'], [], ['HTTP_DNT' => '1']);
        $this->assertResponseStatusCodeSame(Response::HTTP_FOUND);

        $this->assertSame([0, 0], $this->getRedirectCounts($redirect));
    }

    /**
     * @return iterable<string, array{string|string[]}>
     */
    public static function brokenClickthroughProvider(): iterable
    {
        $clickthrough = ClickthroughHelper::encodeArrayForUrl(['source' => ['email', self::EMAIL_ID], 'email' => self::EMAIL_ID, 'lead' => 1]);

        yield 'cut by a mail client' => [substr($clickthrough, 0, 75)];
        yield 'not a clickthrough' => ['not-a-clickthrough'];
        yield 'decodes to nothing' => ['='];
        yield 'zero' => ['0'];
        yield 'ampersand' => ['&'];
        yield 'decodes to an empty array' => [ClickthroughHelper::encodeArrayForUrl([])];
        yield 'list instead of a string' => [['email' => (string) self::EMAIL_ID]];
    }

    /**
     * @param string|string[] $clickthrough
     */
    #[DataProvider('brokenClickthroughProvider')]
    public function testClickWithABrokenClickthroughDoesNotCreateAContact(string|array $clickthrough): void
    {
        [$redirect] = $this->createLink();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/r/'.$redirect->getRedirectId(), ['ct' => $clickthrough]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FOUND);
        $this->assertSame('https://example.com/offer?who=&name=there', urldecode((string) $this->client->getResponse()->headers->get('Location')));
        $this->assertSame(1, $this->em->getRepository(Lead::class)->count([]), 'only the contact of the link exists');
        $this->assertSame(0, $this->em->getRepository(Hit::class)->count([]));
        $this->assertSame('', $this->getBlockedTrackingCookieValue(), 'only the click goes untracked, not the visitor');
    }

    public function testClickWithABrokenClickthroughKeepsTheTrackingBlockOfTheVisitor(): void
    {
        [$redirect] = $this->createLink();

        $this->client->getCookieJar()->set(new BrowserKitCookie('Blocked-Tracking', '1'));
        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/r/'.$redirect->getRedirectId(), ['ct' => 'not-a-clickthrough']);

        $this->assertResponseStatusCodeSame(Response::HTTP_FOUND);
        $this->assertSame('1', $this->getBlockedTrackingCookieValue());
    }

    /**
     * @param string|string[] $clickthrough
     */
    #[DataProvider('brokenClickthroughProvider')]
    public function testDownloadAfterAClickWithABrokenClickthroughDoesNotCreateAContact(string|array $clickthrough): void
    {
        [$redirect] = $this->createLink();
        $asset      = $this->createTrackedAsset();
        $redirect->setUrl('https://localhost/asset/'.$asset->getSlug());
        $this->em->persist($redirect);
        $this->em->flush();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/r/'.$redirect->getRedirectId(), ['ct' => $clickthrough]);
        $this->assertResponseStatusCodeSame(Response::HTTP_FOUND);
        $this->assertStringStartsWith('https://localhost/asset/', (string) $this->client->getResponse()->headers->get('Location'));

        $this->client->followRedirect();

        $this->assertResponseRedirects('https://example.com/guide.pdf');
        $this->assertSame(1, $this->em->getRepository(Lead::class)->count([]), 'only the contact of the link exists');
        $this->assertSame(0, $this->em->getRepository(Download::class)->count([]));
        $this->assertNotInstanceOf(BrowserKitCookie::class, $this->client->getCookieJar()->get('mautic_device_id'));
        $this->assertEquals(
            [1, 0],
            $this->connection->fetchNumeric('SELECT download_count, unique_download_count FROM '.MAUTIC_TABLE_PREFIX.'assets WHERE id = ?', [$asset->getId()]),
            'the download is still counted'
        );
    }

    /**
     * @param string|string[] $clickthrough
     */
    #[DataProvider('brokenClickthroughProvider')]
    public function testDownloadOfAKnownVisitorAfterAClickWithABrokenClickthroughIsNotLinked(string|array $clickthrough): void
    {
        [$redirect, $contact] = $this->createLink();
        $redirect->setUrl('https://localhost/asset/'.$this->createTrackedAsset()->getSlug());
        $this->em->persist($redirect);
        $this->em->flush();
        $this->click($redirect, $contact, []);
        $this->assertInstanceOf(BrowserKitCookie::class, $this->client->getCookieJar()->get('mautic_device_id'), 'the visitor is known now');

        $this->client->request(Request::METHOD_GET, '/r/'.$redirect->getRedirectId(), ['ct' => $clickthrough]);
        $this->client->followRedirect();

        $this->assertResponseRedirects('https://example.com/guide.pdf');
        $this->assertSame(0, $this->em->getRepository(Download::class)->count([]));
    }

    public function testDownloadAfterAClickIsLinkedToTheContact(): void
    {
        [$redirect, $contact] = $this->createLink();
        $redirect->setUrl('https://localhost/asset/'.$this->createTrackedAsset()->getSlug());
        $this->em->persist($redirect);
        $this->em->flush();
        $clickthrough = ClickthroughHelper::encodeArrayForUrl(['channel' => ['email' => self::EMAIL_ID], 'lead' => $contact->getId()]);

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), $clickthrough));
        $this->client->followRedirect();

        $this->assertResponseRedirects('https://example.com/guide.pdf');
        $this->assertSame(1, $this->em->getRepository(Download::class)->count(['lead' => $contact->getId(), 'source' => 'email', 'sourceId' => self::EMAIL_ID]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function assetUrlEndProvider(): iterable
    {
        yield 'fragment' => ['#chapter', '?ct=not-a-clickthrough#chapter'];
        yield 'query and fragment' => ['?lang=en#chapter', '?lang=en&ct=not-a-clickthrough#chapter'];
        yield 'query that ends with question marks' => ['?label=what??', '?label=what%3F%3F&ct=not-a-clickthrough'];
    }

    #[DataProvider('assetUrlEndProvider')]
    public function testClickthroughGoesBeforeTheFragmentOfAnAssetUrl(string $urlEnd, string $expectedUrlEnd): void
    {
        [$redirect] = $this->createLink();
        $assetUrl   = 'https://localhost/asset/'.$this->createTrackedAsset()->getSlug();
        $redirect->setUrl($assetUrl.$urlEnd);
        $this->em->persist($redirect);
        $this->em->flush();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/r/'.$redirect->getRedirectId(), ['ct' => 'not-a-clickthrough']);
        $this->assertResponseRedirects($assetUrl.$expectedUrlEnd);

        $this->client->followRedirect();

        $this->assertResponseRedirects('https://example.com/guide.pdf');
        $this->assertSame(0, $this->em->getRepository(Download::class)->count([]));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function visitorProvider(): iterable
    {
        yield 'tracked visitor' => [[]];
        yield 'Do Not Track' => [['HTTP_DNT' => '1']];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('visitorProvider')]
    public function testClickthroughWithAStringChannelStillRedirects(array $server): void
    {
        [$redirect, $contact] = $this->createLink();
        $ct                   = ClickthroughHelper::encodeArrayForUrl(['channel' => 'email', 'lead' => $contact->getId()]);

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/r/'.$redirect->getRedirectId(), ['ct' => $ct], [], $server);

        $this->assertResponseStatusCodeSame(Response::HTTP_FOUND);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function nestedClickthroughProvider(): iterable
    {
        yield 'nested channel id' => [['channel' => ['email', [self::EMAIL_ID]]]];
        yield 'nested single channel' => [['channel' => ['email' => [self::EMAIL_ID]]]];
        yield 'nested source id' => [['source' => ['email', [self::EMAIL_ID]]]];
        yield 'nested source name' => [['source' => [['email'], self::EMAIL_ID]]];
    }

    /**
     * @param array<string, mixed> $clickthrough
     */
    #[DataProvider('nestedClickthroughProvider')]
    public function testUntrackedClickWithANestedClickthroughStillRedirects(array $clickthrough): void
    {
        [$redirect] = $this->createLink();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/r/'.$redirect->getRedirectId(), ['ct' => ClickthroughHelper::encodeArrayForUrl($clickthrough)], [], ['HTTP_DNT' => '1']);

        $this->assertResponseStatusCodeSame(Response::HTTP_FOUND);
        $this->assertSame([0, 0], $this->getTrackableCounts($redirect));
    }

    /**
     * @param array<string, string> $server
     */
    private function click(Redirect $redirect, Lead $contact, array $server): string
    {
        $ct = ClickthroughHelper::encodeArrayForUrl([
            'source' => ['email', self::EMAIL_ID],
            'email'  => self::EMAIL_ID,
            'lead'   => $contact->getId(),
        ]);

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/r/'.$redirect->getRedirectId(), ['ct' => $ct], [], $server);
        $this->assertResponseStatusCodeSame(Response::HTTP_FOUND, 'the link works either way');

        return (string) $this->client->getResponse()->headers->get('Location');
    }

    private function getBlockedTrackingCookieValue(): string
    {
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            if ('Blocked-Tracking' === $cookie->getName()) {
                return (string) $cookie->getValue();
            }
        }

        $this->fail('every redirect sets the Blocked-Tracking cookie');
    }

    /**
     * @return array{int, int}
     */
    private function getRedirectCounts(Redirect $redirect): array
    {
        $this->em->clear();
        $redirect = $this->em->find(Redirect::class, $redirect->getId());
        $this->assertInstanceOf(Redirect::class, $redirect);

        return [(int) $redirect->getHits(), (int) $redirect->getUniqueHits()];
    }

    /**
     * @return array{int, int}
     */
    private function getTrackableCounts(Redirect $redirect): array
    {
        $this->em->clear();
        $trackable = $this->em->getRepository(Trackable::class)->findOneBy(['redirect' => $redirect->getId(), 'channel' => 'email', 'channelId' => self::EMAIL_ID]);
        $this->assertInstanceOf(Trackable::class, $trackable);

        return [(int) $trackable->getHits(), (int) $trackable->getUniqueHits()];
    }

    private function createTrackedAsset(): Asset
    {
        $asset = new Asset();
        $asset->setTitle('Guide');
        $asset->setAlias('guide');
        $asset->setStorageLocation('remote');
        $asset->setRemotePath('https://example.com/guide.pdf');
        $asset->setTrackDownloads(true);
        $this->em->persist($asset);
        $this->em->flush();

        return $asset;
    }

    /**
     * @return array{Redirect, Lead}
     */
    private function createLink(): array
    {
        $contact = new Lead();
        $contact->setEmail(self::CONTACT_MAIL);
        $this->em->persist($contact);

        $redirect = new Redirect();
        $redirect->setUrl('https://example.com/offer?who={contactfield=email}&name={contactfield=firstname|there}');
        $redirect->setRedirectId('untrackedclick000000000');
        $this->em->persist($redirect);

        $trackable = new Trackable();
        $trackable->setRedirect($redirect);
        $trackable->setChannel('email');
        $trackable->setChannelId(self::EMAIL_ID);
        $trackable->setHits(0);
        $trackable->setUniqueHits(0);
        $this->em->persist($trackable);
        $this->em->flush();

        $this->logoutUser();

        return [$redirect, $contact];
    }
}
