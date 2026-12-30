<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Controller;

use Mautic\CoreBundle\Helper\ClickthroughHelper;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\CompanyLeadRepository;
use Mautic\LeadBundle\Entity\CompanyRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Entity\LeadDeviceRepository;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Helper\ContactTrackingPreferenceHelper;
use Mautic\PageBundle\Entity\HitRepository;
use Mautic\PageBundle\Entity\Page;
use Mautic\PageBundle\Entity\PageRepository;
use Mautic\PageBundle\Entity\Redirect;
use Mautic\PageBundle\Entity\RedirectRepository;
use Mautic\PageBundle\Event\PageHitEvent;
use Mautic\PageBundle\Model\PageModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A link in an email still tells Mautic who the contact is. When they turned tracking off, what they do after it is
 * counted for the link, but nothing of it is recorded on their profile.
 */
final class OptedOutContactActivityFunctionalTest extends MauticMysqlTestCase
{
    private const string EMAIL = 'no-activity@example.com';

    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        if (str_contains($this->name(), 'MailScanner')) {
            $this->configParams['bot_helper_blocked_ip_addresses'] = ['203.0.113.99'];
            // The blocked address alone is enough, so the test doesn't depend on how fast the clicks follow the email
            $this->configParams['bot_helper_bot_ratio_threshold']  = 0.3;
            // An address that is stored anonymised is still the one a scanner is recognised by
            $this->configParams['anonymize_ip']                    = str_contains((string) $this->dataName(), 'anonymised');
        }

        $this->configParams['aggregate_analytics'] = !str_contains($this->name(), 'AggregateAnalyticsOff');

        parent::setUp();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function trackingChoiceProvider(): iterable
    {
        yield 'tracking allowed' => [true];
        yield 'tracking turned off' => [false];
    }

    #[DataProvider('trackingChoiceProvider')]
    public function testClickOnAnEmailLink(bool $allowsTracking): void
    {
        $contact  = $this->createContact($allowsTracking);
        $redirect = $this->createRedirect('https://example.com/?who={contactfield=email}');
        $pageHits = $this->countPageHitEvents();

        $this->client->followRedirects(false);
        $this->client->request(
            Request::METHOD_GET,
            sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), $this->createClickthrough($contact)),
            [],
            [],
            ['REMOTE_ADDR' => '203.0.113.80']
        );

        $this->assertResponseStatusCodeSame(302, 'the link works either way');
        $target = (string) $this->client->getResponse()->headers->get('Location');
        $hits   = $this->getContainer()->get(HitRepository::class)->count(['lead' => $contact]);

        $this->em->clear();
        $redirect = $this->getContainer()->get(RedirectRepository::class)->find($redirect->getId());
        $this->assertInstanceOf(Redirect::class, $redirect);
        $contact = $this->getContainer()->get(LeadRepository::class)->getEntity($contact->getId());
        $this->assertInstanceOf(Lead::class, $contact);

        $this->assertSame(1, $redirect->getHits(), 'the click is counted for the link');

        if ($allowsTracking) {
            $this->assertSame(1, $hits);
            $this->assertSame(1, $pageHits());
            $this->assertSame(1, $redirect->getUniqueHits());
            $this->assertStringContainsString(rawurlencode(self::EMAIL), $target);
            $this->assertCount(1, $contact->getIpAddresses());

            return;
        }

        $this->assertSame(0, $this->getContainer()->get(HitRepository::class)->count([]), 'the click is not recorded as a hit');
        $this->assertSame(0, $pageHits(), 'so no points, campaign decision or webhook follows from it');
        $this->assertSame(0, $redirect->getUniqueHits(), 'without an identifier the click does not count as unique');
        $this->assertStringNotContainsString('no-activity', $target, 'their data is not passed on to the other site');

        // A second click right away comes with the cookie of the first one, and nobody is looked up for it
        $this->client->request(Request::METHOD_GET, $this->client->getRequest()->getRequestUri());
        $this->assertResponseStatusCodeSame(302);
        $this->assertSame('https://example.com/?who=', (string) $this->client->getResponse()->headers->get('Location'), 'the token is not left in the address');
        $this->assertCount(0, $contact->getIpAddresses(), 'their IP address is not stored');
        $this->assertNull($contact->getLastActive());
        $this->assertSame(0, $this->getContainer()->get(LeadDeviceRepository::class)->count(['lead' => $contact]), 'and their browser is not stored as a device');
    }

    #[DataProvider('trackingChoiceProvider')]
    public function testVisitOfALandingPageFromAnEmailLink(bool $allowsTracking): void
    {
        $contact = $this->createContact($allowsTracking);

        $page = new Page();
        $page->setIsPublished(true);
        $page->setTitle('No activity');
        $page->setAlias('no-activity-page');
        $page->setTemplate('blank');
        $page->setCustomHtml('The page still opens');
        $page->setLanguage('en');
        $this->em->persist($page);
        $this->em->flush();

        $pageHits = $this->countPageHitEvents();

        $crawler = $this->client->request(
            Request::METHOD_GET,
            '/no-activity-page',
            ['ct' => $this->createClickthrough($contact), 'tags' => 'newsletter'],
            [],
            ['REMOTE_ADDR' => '203.0.113.81']
        );

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('The page still opens', $crawler->text());

        $hits = $this->getContainer()->get(HitRepository::class)->count(['lead' => $contact]);

        $this->em->clear();
        $contact = $this->getContainer()->get(LeadRepository::class)->getEntity($contact->getId());
        $this->assertInstanceOf(Lead::class, $contact);
        $page = $this->getContainer()->get(PageRepository::class)->find($page->getId());
        $this->assertInstanceOf(Page::class, $page);
        $tags = array_values(array_map(static fn (Tag $tag): string => $tag->getTag(), $contact->getTags()->toArray()));

        if ($allowsTracking) {
            $this->assertSame(1, $hits);
            $this->assertSame(1, $pageHits());
            $this->assertSame(['newsletter'], $tags);
            $this->assertSame(1, $page->getHits());
            $this->assertSame(1, $page->getUniqueHits());

            return;
        }

        $this->assertSame(0, $this->getContainer()->get(HitRepository::class)->count([]), 'the visit is not recorded as a hit');
        $this->assertSame(0, $pageHits());
        $this->assertSame(1, $page->getHits(), 'the visit still adds to the total of the page');
        $this->assertSame(0, $page->getUniqueHits(), 'but not to the unique count');
        $this->assertSame([], $tags, 'a tag in the address is not added');
        $this->assertCount(0, $contact->getIpAddresses());
        $this->assertSame(0, $this->getContainer()->get(LeadDeviceRepository::class)->count(['lead' => $contact]));
    }

    public function testVisitOfALandingPageATrackedLinkLeadsToIsCounted(): void
    {
        $contact  = $this->createContact(false);
        $page     = $this->createPage('no-activity-after-click', 'en', 'The page still opens');
        $redirect = $this->createRedirect('http://localhost/no-activity-after-click');

        $this->client->followRedirects(false);
        $this->client->request(
            Request::METHOD_GET,
            sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), $this->createClickthrough($contact))
        );
        $this->assertResponseStatusCodeSame(302);

        // A second click right after the first keeps what the first one left for the page
        $this->client->request(
            Request::METHOD_GET,
            sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), $this->createClickthrough($contact))
        );
        $this->assertResponseStatusCodeSame(302);

        // The browser brings the cookie of the click along
        $this->client->request(Request::METHOD_GET, '/no-activity-after-click');
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $page = $this->getContainer()->get(PageRepository::class)->find($page->getId());
        $this->assertInstanceOf(Page::class, $page);
        $this->assertSame(1, $page->getHits(), 'the visit adds to the total of the page');
        $this->assertSame(0, $page->getUniqueHits(), 'but not to the unique count');
        $this->assertSame(0, $this->getContainer()->get(HitRepository::class)->count([]), 'and no hit is recorded');
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('mailScannerProvider')]
    public function testVisitOfALandingPageThatFollowsTheClickOfAMailScannerIsNotCounted(array $server): void
    {
        $contact  = $this->createContact(false);
        $page     = $this->createPage('no-activity-after-scanner', 'en', 'The page still opens');
        $redirect = $this->createRedirect('http://localhost/no-activity-after-scanner');

        $this->client->followRedirects(false);
        $this->client->request(
            Request::METHOD_GET,
            sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), $this->createClickthrough($contact, 1, new \DateTime('-1 hour'))),
            [],
            [],
            $server
        );
        $this->assertResponseStatusCodeSame(302);

        $this->client->request(Request::METHOD_GET, '/no-activity-after-scanner', [], [], $server);
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $page = $this->getContainer()->get(PageRepository::class)->find($page->getId());
        $this->assertInstanceOf(Page::class, $page);
        $this->assertSame(0, $page->getHits());
    }

    /**
     * The contact clicks first. The next click comes with the cookie of the first one, but is a mail scanner's.
     *
     * @param array<string, string> $server
     */
    #[DataProvider('mailScannerProvider')]
    public function testVisitOfALandingPageIsNotCountedWhenAMailScannerClicksAfterTheContact(array $server): void
    {
        $contact  = $this->createContact(false);
        $page     = $this->createPage('no-activity-scanner-second', 'en', 'The page still opens');
        $redirect = $this->createRedirect('http://localhost/no-activity-scanner-second');
        $uri      = sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), $this->createClickthrough($contact, 1, new \DateTime('-1 hour')));

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, $uri, [], [], ['REMOTE_ADDR' => '203.0.113.80']);
        $this->assertResponseStatusCodeSame(302);
        $this->assertSame(PageModel::BLOCKED_TRACKING_COUNT_VISIT, $this->client->getCookieJar()->get('Blocked-Tracking')?->getValue());

        $this->client->request(Request::METHOD_GET, $uri, [], [], $server);
        $this->assertResponseStatusCodeSame(302);
        $this->assertSame('1', $this->client->getCookieJar()->get('Blocked-Tracking')?->getValue());

        $this->client->request(Request::METHOD_GET, '/no-activity-scanner-second', [], [], $server);
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $page = $this->getContainer()->get(PageRepository::class)->find($page->getId());
        $this->assertInstanceOf(Page::class, $page);
        $this->assertSame(0, $page->getHits());
    }

    public function testVisitOfALandingPageIsNotCountedWithAggregateAnalyticsOff(): void
    {
        $contact = $this->createContact(false);
        $page    = $this->createPage('no-activity-no-totals', 'en', 'The page still opens');

        $this->client->request(Request::METHOD_GET, '/no-activity-no-totals', ['ct' => $this->createClickthrough($contact)]);

        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $page = $this->getContainer()->get(PageRepository::class)->find($page->getId());
        $this->assertInstanceOf(Page::class, $page);
        $this->assertSame(0, $page->getHits());
        $this->assertSame(0, $page->getUniqueHits());
        $this->assertSame(0, $this->getContainer()->get(HitRepository::class)->count([]));
    }

    #[DataProvider('trackingChoiceProvider')]
    public function testCompanyInTheAddressOfTheTrackingPixel(bool $allowsTracking): void
    {
        $contact = $this->createContact($allowsTracking);

        $this->client->request(
            Request::METHOD_GET,
            '/mtracking.gif',
            ['ct' => $this->createClickthrough($contact), 'company' => 'No Activity Ltd']
        );
        $this->assertResponseIsSuccessful();

        $companies = $this->getContainer()->get(CompanyRepository::class)->count([]);
        $members   = $this->getContainer()->get(CompanyLeadRepository::class)->count(['lead' => $contact]);

        if ($allowsTracking) {
            $this->assertSame(1, $companies);
            $this->assertSame(1, $members);

            return;
        }

        $this->assertSame(0, $companies, 'no company is created from their request');
        $this->assertSame(0, $members, 'and they are put into none');
    }

    /**
     * The browser was tracked as an anonymous visitor before the link told Mautic which contact it belongs to.
     */
    public function testTrackingScriptGetsNoIdentifierBackForAContactWhoTurnedTrackingOff(): void
    {
        $contact = $this->createContact(false);
        $this->createDevice(new Lead(), 'noactivityanondevice01');
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', 'noactivityanondevice01'));

        $this->client->request(
            Request::METHOD_POST,
            '/mtc/event',
            ['page_url' => 'https://example.com/', 'ct' => $this->createClickthrough($contact)]
        );
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertNull($response['id']);
        $this->assertNull($response['sid']);
        $this->assertNull($response['device_id'], 'the earlier device ID is not handed back to the script');
    }

    /**
     * A device ID that is still stored after the contact turned tracking off, and a link that names no contact.
     */
    public function testClickIsCountedWhenOnlyTheBrowserIsKnownToBelongToAContactWhoTurnedTrackingOff(): void
    {
        $contact = $this->createContact(false);
        $this->createDevice($contact, 'noactivityleftdevice01');
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', 'noactivityleftdevice01'));
        $redirect = $this->createRedirect('https://example.com/');

        $this->client->followRedirects(false);
        $this->client->request(
            Request::METHOD_GET,
            sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), ClickthroughHelper::encodeArrayForUrl(['source' => ['email', 1]]))
        );
        $this->assertResponseStatusCodeSame(302);

        $this->em->clear();
        $redirect = $this->getContainer()->get(RedirectRepository::class)->find($redirect->getId());
        $this->assertInstanceOf(Redirect::class, $redirect);
        $this->assertSame(1, $redirect->getHits(), 'the click is counted for the link');
        $this->assertSame(0, $redirect->getUniqueHits());
        $this->assertSame(0, $this->getContainer()->get(HitRepository::class)->count([]), 'and not recorded as a hit');
    }

    public function testLandingPageStillShowsInTheLanguageOfAContactWhoTurnedTrackingOff(): void
    {
        $contact = $this->createContact(false);
        $contact->addUpdatedField('preferred_locale', 'fr');
        $this->getContainer()->get(LeadRepository::class)->saveEntity($contact);

        $english = $this->createPage('no-activity-english', 'en', 'The page in English');
        $this->createPage('no-activity-french', 'fr', 'La page en français', $english);
        $clickthrough = $this->createClickthrough($contact);
        $this->em->clear();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/no-activity-english', ['ct' => $clickthrough]);

        $this->assertResponseStatusCodeSame(302);
        $this->assertStringContainsString('no-activity-french', (string) $this->client->getResponse()->headers->get('Location'));
        $this->assertSame(0, $this->getContainer()->get(HitRepository::class)->count([]), 'and the visit is still not recorded');
    }

    #[DataProvider('trackingChoiceProvider')]
    public function testLandingPageShowsDatesInTheTimezoneOfTheContact(bool $allowsTracking): void
    {
        $contact = $this->createContact($allowsTracking);
        $contact->addUpdatedField('timezone', 'Asia/Tokyo');
        $this->getContainer()->get(LeadRepository::class)->saveEntity($contact);

        $this->createPage('no-activity-timezone', 'en', 'Shown in {today|e}');
        $clickthrough = $this->createClickthrough($contact);
        $this->em->clear();

        $this->client->request(Request::METHOD_GET, '/no-activity-timezone', ['ct' => $clickthrough]);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Shown in Asia/Tokyo', (string) $this->client->getResponse()->getContent());
        $this->assertSame($allowsTracking ? 1 : 0, $this->getContainer()->get(HitRepository::class)->count([]));
    }

    #[DataProvider('trackingChoiceProvider')]
    public function testLandingPageShowsDatesInTheTimezoneOfTheSiteWhenTheSavedOneIsNotValid(bool $allowsTracking): void
    {
        $contact = $this->createContact($allowsTracking);
        $contact->addUpdatedField('timezone', 'Mars/Olympus_Mons');
        $this->getContainer()->get(LeadRepository::class)->saveEntity($contact);

        $this->createPage('no-activity-wrong-timezone', 'en', 'Shown in {today|e}');
        $clickthrough = $this->createClickthrough($contact);
        $this->em->clear();

        $this->client->request(Request::METHOD_GET, '/no-activity-wrong-timezone', ['ct' => $clickthrough]);

        $this->assertResponseIsSuccessful();
        $siteTimezone = (string) $this->getContainer()->get(CoreParametersHelper::class)->get('default_timezone', 'UTC');
        $this->assertStringContainsString('Shown in '.$siteTimezone, (string) $this->client->getResponse()->getContent());
    }

    /**
     * The browser still holds a device ID of a contact who turned tracking off, and the link names another contact.
     */
    public function testTrackingScriptStillAnswersAContactWhoAllowsTrackingOnABrowserAnotherContactUsed(): void
    {
        $optedOut = $this->createContact(false);
        $this->createDevice($optedOut, 'noactivitystaledevice1');
        $this->client->getCookieJar()->set(new Cookie('mautic_device_id', 'noactivitystaledevice1'));

        $tracked = new Lead();
        $tracked->setEmail('still-tracked@example.com');
        $this->em->persist($tracked);
        $this->em->flush();

        $this->client->request(
            Request::METHOD_POST,
            '/mtc/event',
            ['page_url' => 'https://example.com/', 'ct' => $this->createClickthrough($tracked)]
        );
        $this->assertResponseIsSuccessful();

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($tracked->getId(), $response['id']);
        $this->assertNotEmpty($response['device_id']);
        $this->assertNotSame('noactivitystaledevice1', $response['device_id']);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function mailScannerProvider(): iterable
    {
        yield 'reaches Mautic directly' => [['REMOTE_ADDR' => '203.0.113.99']];
        yield 'reaches Mautic through a proxy' => [['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '203.0.113.99']];
        yield 'reaches Mautic directly, addresses anonymised' => [['REMOTE_ADDR' => '203.0.113.99']];
        yield 'reaches Mautic through a proxy, addresses anonymised' => [['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '203.0.113.99']];
    }

    /**
     * The first click is taken for a mail scanner's. The next one comes with its cookie and must not be counted either.
     *
     * @param array<string, string> $server
     */
    #[DataProvider('mailScannerProvider')]
    public function testClickThatFollowsOneOfAMailScannerIsNotCounted(array $server): void
    {
        $contact  = $this->createContact(true);
        $redirect = $this->createRedirect('https://example.com/?email={contactfield=email}');
        // Sent long enough ago that only the address tells the scanner apart
        $uri      = sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), $this->createClickthrough($contact, 1, new \DateTime('-1 hour')));

        $this->client->followRedirects(false);
        foreach ([1, 2] as $click) {
            $this->client->request(Request::METHOD_GET, $uri, [], [], $server);
            $this->assertResponseStatusCodeSame(302);
            // A scanner isn't taken for the contact, so nothing of the contact goes into the address it is sent to
            $this->assertStringNotContainsString(rawurlencode(self::EMAIL), (string) $this->client->getResponse()->headers->get('Location'));
            $this->assertStringNotContainsString(self::EMAIL, (string) $this->client->getResponse()->headers->get('Location'));
        }

        $this->em->clear();
        $redirect = $this->getContainer()->get(RedirectRepository::class)->find($redirect->getId());
        $this->assertInstanceOf(Redirect::class, $redirect);
        $this->assertSame(0, $redirect->getHits());
        $this->assertSame(0, $this->getContainer()->get(HitRepository::class)->count([]));
    }

    /**
     * @return \Closure(): int how many page hits listeners were told about, which is what points, campaigns and webhooks act on
     */
    private function countPageHitEvents(): \Closure
    {
        $count = 0;
        $this->getContainer()->get(EventDispatcherInterface::class)->addListener(PageHitEvent::class, static function () use (&$count): void {
            ++$count;
        });

        return static function () use (&$count): int {
            return $count;
        };
    }

    private function createContact(bool $allowsTracking): Lead
    {
        $contact = new Lead();
        $contact->setEmail(self::EMAIL);
        $this->em->persist($contact);
        $this->em->flush();

        self::getContainer()->get(ContactTrackingPreferenceHelper::class)->setActivityTracking($contact, $allowsTracking, 'test');

        $this->logoutUser();

        return $contact;
    }

    private function createDevice(Lead $contact, string $trackingId): void
    {
        $device = new LeadDevice();
        $device->setLead($contact);
        $device->setTrackingId($trackingId);
        $device->setDateAdded(new \DateTime());
        $device->setDevice('desktop');
        $this->em->persist($contact);
        $this->em->persist($device);
        $this->em->flush();
    }

    private function createPage(string $alias, string $language, string $content, ?Page $translationOf = null): Page
    {
        $page = new Page();
        if ($translationOf instanceof Page) {
            $translationOf->addTranslationChild($page);
            $page->setTranslationParent($translationOf);
        }
        $page->setIsPublished(true);
        $page->setTitle($alias);
        $page->setAlias($alias);
        $page->setTemplate('blank');
        $page->setCustomHtml($content);
        $page->setLanguage($language);
        $this->em->persist($page);
        $this->em->flush();

        return $page;
    }

    private function createRedirect(string $url): Redirect
    {
        $redirect = new Redirect();
        $redirect->setUrl($url);
        $redirect->setRedirectId('noactivityredirect0001');
        $this->em->persist($redirect);
        $this->em->flush();

        return $redirect;
    }

    private function createClickthrough(Lead $contact, ?int $emailId = null, ?\DateTime $dateSent = null): string
    {
        $stat = new Stat();
        $stat->setTrackingHash('noactivitystat000000001');
        $stat->setDateSent($dateSent ?? new \DateTime());
        $stat->setEmailAddress((string) $contact->getEmail());
        $stat->setLead($contact);
        $this->em->persist($stat);
        $this->em->flush();

        return ClickthroughHelper::encodeArrayForUrl([
            'source' => [],
            'email'  => $emailId,
            'stat'   => $stat->getTrackingHash(),
            'lead'   => $contact->getId(),
        ]);
    }
}
