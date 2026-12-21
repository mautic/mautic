<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Controller;

use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Helper\ClickthroughHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Helper\MailHashHelper;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\EmailBundle\Model\TransportCallback;
use Mautic\EmailBundle\MonitoredEmail\Processor\Address;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\PageBundle\Entity\Redirect;
use Mautic\PageBundle\Entity\Trackable;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An email can turn tracking of its opens and clicks off, whatever the global tracking settings are.
 */
final class EmailTrackingToggleFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    private const string ANALYTICS_CODE = '<script>/* analytics-code */</script>';

    private const string API_EMAIL_NAME = 'API tracking';

    private const string API_EDIT_URL = '/api/emails/%d/edit';

    private const string LINK_URL = 'https://example.com/offer';

    private const string NOT_TRACKED = ' data-mautic-disable-tracking="true"';

    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        $this->configParams['google_analytics'] = self::ANALYTICS_CODE;

        parent::setUp();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function trackingProvider(): iterable
    {
        yield 'tracking on' => [true];
        yield 'tracking off' => [false];
    }

    /**
     * @return iterable<string, array{bool, array<string, string|null>, string|null}>
     */
    public static function sentLinkProvider(): iterable
    {
        // The email form saves every UTM field, empty ones included
        $emptyUtmTags = ['utmSource' => '', 'utmMedium' => null, 'utmCampaign' => '', 'utmContent' => ''];

        yield 'tracking on' => [true, $emptyUtmTags, null];
        yield 'tracking off' => [false, $emptyUtmTags, self::LINK_URL];
        yield 'tracking off with a UTM tag' => [false, ['utmSource' => 'newsletter'] + $emptyUtmTags, self::LINK_URL.'?utm_source=newsletter'];
    }

    /**
     * @param array<string, string|null> $utmTags
     */
    #[DataProvider('sentLinkProvider')]
    public function testSentEmailFollowsItsTrackingOption(bool $trackingEnabled, array $utmTags, ?string $expectedLink): void
    {
        $segment = $this->createSegment('tracking-toggle', []);
        $contact = $this->createLead('', '', 'toggle@example.com');
        $this->createListLead($segment, $contact);

        $email = $this->createEmail('Tracking toggle');
        $email->setSubject('Tracking toggle');
        $email->setEmailType('list');
        $email->setLists([$segment]);
        $email->setTemplate('blank');
        $email->setCustomHtml('<!DOCTYPE html><html><body><a href="'.self::LINK_URL.'">offer</a></body></html>');
        $email->setUtmTags($utmTags);
        $email->setTrackingEnabled($trackingEnabled);
        $this->em->persist($email);
        $this->em->flush();
        $this->em->clear();

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(Request::METHOD_POST, '/s/ajax?action=email:sendBatch', ['id' => $email->getId(), 'pending' => 1]);
        $this->assertResponseIsSuccessful();

        $message = self::getMailerMessagesByToAddress('toggle@example.com')[0] ?? null;
        $this->assertInstanceOf(MauticMessage::class, $message);
        $body = quoted_printable_decode($message->getBody()->bodyToString());

        preg_match('/<a href="([^"]*)">offer<\/a>/', $body, $link);
        $this->assertArrayHasKey(1, $link, $body);

        $this->em->clear();
        $trackables = $this->getContainer()->get(\Mautic\PageBundle\Entity\TrackableRepository::class)->findBy(['channel' => 'email', 'channelId' => $email->getId()]);
        $redirects  = $this->getContainer()->get(\Mautic\PageBundle\Entity\RedirectRepository::class)->findBy(['url' => self::LINK_URL]);

        // The sent copy keeps the email's choice, so turning tracking on later doesn't track it
        $stat = $this->getContainer()->get(\Mautic\EmailBundle\Entity\StatRepository::class)->findOneBy(['email' => $email->getId()]);
        $this->assertInstanceOf(Stat::class, $stat);
        $this->assertSame(!$trackingEnabled, Stat::isHashUntracked($stat->getTrackingHash()));

        if ($trackingEnabled) {
            $this->assertStringContainsString('/r/', $link[1], 'the link goes through a tracked link');
            $this->assertMatchesRegularExpression('#/email/[^"/]+\.gif#', $body, 'the open pixel is added');
            $this->assertCount(1, $trackables);
            $this->assertCount(1, $redirects);
        } else {
            $this->assertSame($expectedLink, $link[1], 'the link goes straight to its page, without a stray "?"');
            $this->assertDoesNotMatchRegularExpression('#/email/[^"/]+\.gif#', $body, 'no open pixel is added');
            $this->assertSame([], $trackables, 'no trackable row is created for an untracked link');
            $this->assertSame([], $redirects, 'no redirect row is created for an untracked link');
        }
    }

    /**
     * @return iterable<string, array{bool, string, string, string}>
     */
    public static function contactTokenInLinkProvider(): iterable
    {
        yield 'tracking off, token without a fallback' => [false, '', '?user={contactfield=email}', '?user=&utm_source=newsletter'];
        yield 'tracking off, token with a fallback' => [false, '', '?name={contactfield=firstname|friend}', '?name=friend&utm_source=newsletter'];
        yield 'tracking off, token with a fallback of two words' => [false, '', '?name={contactfield=firstname|dear friend}', '?name=dear friend&utm_source=newsletter'];
        yield 'tracking off, link kept out of click tracking' => [false, self::NOT_TRACKED, '?user={contactfield=email|unknown}', '?user=unknown'];
        yield 'tracking on, token without a fallback' => [true, '', '?user={contactfield=email}', '?user=token%40example.com&utm_source=newsletter'];
        yield 'tracking on, token with a fallback' => [true, '', '?name={contactfield=firstname|friend}', '?name=Tokena&utm_source=newsletter'];
        yield 'tracking on, token with a fallback of two words' => [true, '', '?name={contactfield=firstname|dear friend}', '?name=Tokena&utm_source=newsletter'];
        yield 'tracking on, link kept out of click tracking' => [true, self::NOT_TRACKED, '?user={contactfield=email|unknown}', '?user=token@example.com'];
    }

    #[DataProvider('contactTokenInLinkProvider')]
    public function testContactTokenInALinkFollowsTheTrackingOption(bool $trackingEnabled, string $attributes, string $query, string $expectedQuery): void
    {
        $segment = $this->createSegment('tracking-toggle-token', []);
        $contact = $this->createLead('Tokena', '', 'token@example.com');
        $this->createListLead($segment, $contact);

        $email = $this->createEmail('Tracking toggle token');
        $email->setSubject('Tracking toggle token');
        $email->setEmailType('list');
        $email->setLists([$segment]);
        $email->setTemplate('blank');
        $email->setCustomHtml('<!DOCTYPE html><html><body><a href="'.self::LINK_URL.$query.'"'.$attributes.'>offer</a></body></html>');
        $email->setUtmTags(['utmSource' => 'newsletter', 'utmMedium' => null, 'utmCampaign' => '', 'utmContent' => '']);
        $email->setTrackingEnabled($trackingEnabled);
        $this->em->persist($email);
        $this->em->flush();
        $this->em->clear();

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(Request::METHOD_POST, '/s/ajax?action=email:sendBatch', ['id' => $email->getId(), 'pending' => 1]);
        $this->assertResponseIsSuccessful();

        $message = self::getMailerMessages()[0] ?? null;
        $this->assertInstanceOf(MauticMessage::class, $message);
        $body = quoted_printable_decode($message->getBody()->bodyToString());

        preg_match('/<a href="([^"]*)"[^>]*>offer<\/a>/', $body, $link);
        $this->assertArrayHasKey(1, $link, $body);
        $sentLink = html_entity_decode($link[1]);

        if (!$trackingEnabled) {
            // No contact data goes into a link for another site, the same as for a click that isn't tracked
            $this->assertSame(self::LINK_URL.$expectedQuery, $sentLink);
            $this->assertStringNotContainsString('contactfield', $body);
            // The plain text version is written from the HTML, so its links follow the same rule
            $text = (string) $message->getTextBody();
            // The plain text writer leaves no space inside a link
            $this->assertStringContainsString(self::LINK_URL.str_replace(' ', '', $expectedQuery), $text);
            $this->assertStringNotContainsString('token@example.com', $text);
            $this->assertStringNotContainsString('contactfield', $text);

            return;
        }

        if ('' !== $attributes) {
            // The author kept this link out of click tracking, and the email itself is tracked
            $this->assertSame(self::LINK_URL.$expectedQuery, $sentLink);

            return;
        }

        // A tracked link gets the contact's value when it's clicked
        $this->assertStringContainsString('/r/', $sentLink);
        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, $sentLink);
        $this->assertResponseRedirects(self::LINK_URL.$expectedQuery);
    }

    public function testSendsInSeparateRunsShareOneStoredCopyWhileTrackingIsOff(): void
    {
        $segment = $this->createSegment('tracking-toggle-copies', []);
        $email   = $this->createEmail('Stored copy');
        $email->setSubject('Stored copy');
        $email->setEmailType('list');
        $email->setLists([$segment]);
        $email->setTemplate('blank');
        $email->setCustomHtml('<!DOCTYPE html><html><body><a href="'.self::LINK_URL.'">offer</a></body></html>');
        $email->setTrackingEnabled(false);
        $this->em->persist($email);
        $this->em->flush();
        $emailId = $email->getId();

        $copyIds = [];
        foreach (['alice@example.com', 'bob@example.com'] as $address) {
            // Each contact gets the email in a run of its own, as they would hours apart
            $this->setUpSymfony($this->configParams);
            $admin = $this->getContainer()->get(\Mautic\UserBundle\Entity\UserRepository::class)->findOneBy(['username' => 'admin']);
            $this->assertInstanceOf(User::class, $admin);
            $this->loginUser($admin);

            $segment = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadListRepository::class)->findOneBy(['alias' => 'tracking-toggle-copies']);
            $this->assertInstanceOf(LeadList::class, $segment);
            $contact = $this->createLead('', '', $address);
            $this->createListLead($segment, $contact);
            $this->em->flush();

            $this->setCsrfHeader();
            $this->client->xmlHttpRequest(Request::METHOD_POST, '/s/ajax?action=email:sendBatch', ['id' => $emailId, 'pending' => 1]);
            $this->assertResponseIsSuccessful();

            $copyId = $this->connection->fetchOne(
                'SELECT copy_id FROM '.MAUTIC_TABLE_PREFIX.'email_stats WHERE email_id = ? AND email_address = ?',
                [$emailId, $address]
            );
            $this->assertNotEmpty($copyId, $address.' got the email');
            $copyIds[] = $copyId;
        }

        $this->assertSame($copyIds[0], $copyIds[1], 'The same unchanged email is stored once.');
    }

    public function testLinksInACopySentWithTrackingOffWorkWithItsMarkedHash(): void
    {
        $segment = $this->createSegment('tracking-toggle-links', []);
        $contact = $this->createLead('', '', 'links@example.com');
        $this->createListLead($segment, $contact);

        $email = $this->createEmail('Marked hash');
        $email->setSubject('Marked hash');
        $email->setEmailType('list');
        $email->setLists([$segment]);
        $email->setTemplate('blank');
        $email->setCustomHtml('<!DOCTYPE html><html><body><a href="{webview_url}">web</a><a href="{unsubscribe_url}">unsub</a></body></html>');
        $email->setTrackingEnabled(false);
        $this->em->persist($email);
        $this->em->flush();
        $this->em->clear();

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(Request::METHOD_POST, '/s/ajax?action=email:sendBatch', ['id' => $email->getId(), 'pending' => 1]);
        $this->assertResponseIsSuccessful();

        $message = self::getMailerMessagesByToAddress('links@example.com')[0] ?? null;
        $this->assertInstanceOf(MauticMessage::class, $message);
        $body = quoted_printable_decode($message->getBody()->bodyToString());

        $stat = $this->getContainer()->get(\Mautic\EmailBundle\Entity\StatRepository::class)->findOneBy(['email' => $email->getId()]);
        $this->assertInstanceOf(Stat::class, $stat);
        $hash = (string) $stat->getTrackingHash();
        $this->assertTrue(Stat::isHashUntracked($hash), 'the copy is marked untracked on its hash');
        $this->assertSame($hash, $message->getLeadIdHash(), 'the message carries the same hash for send failures');

        preg_match('/<a href="([^"]*)">web<\/a><a href="([^"]*)">unsub<\/a>/', $body, $links);
        $this->assertCount(3, $links, $body);
        $this->assertStringContainsString('/email/view/'.$hash, $links[1]);
        $this->assertStringEndsWith('/'.$hash, $links[2], 'the unsubscribe link carries the marked hash');

        $this->logoutUser();

        $this->client->request(Request::METHOD_GET, (string) parse_url($links[1], PHP_URL_PATH));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('>unsub</a>', (string) $this->client->getResponse()->getContent(), 'the browser view shows the copy');

        $this->client->request(Request::METHOD_GET, (string) parse_url($links[2], PHP_URL_PATH));
        $this->assertResponseIsSuccessful();

        // Where the address check form sends the recipient
        $secretHash = self::getContainer()->get(MailHashHelper::class)->getEmailHash('links@example.com');
        $this->client->request(Request::METHOD_GET, sprintf('/email/unsubscribe/%s/%s/%s', $hash, 'links@example.com', $secretHash));
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $dnc = $this->getContainer()->get(\Mautic\LeadBundle\Entity\DoNotContactRepository::class)->findBy(['lead' => $contact->getId(), 'reason' => DoNotContact::UNSUBSCRIBED]);
        $this->assertCount(1, $dnc, 'the unsubscribe link finds the copy by its marked hash');

        $stat = $this->em->find(Stat::class, $stat->getId());
        $this->assertInstanceOf(Stat::class, $stat);
        $this->assertFalse($stat->getIsRead(), 'the browser view of an untracked copy is not an open');
    }

    public function testBounceFindsACopySentWithTrackingOffByItsMarkedHash(): void
    {
        $stat = $this->createSentStat(true, false);
        $hash = (string) $stat->getTrackingHash();

        // A bounce to the return path address carries the hash after the underscore
        $this->assertSame($hash, Address::parseAddressForStatHash('bounces+bounce_'.$hash.'@example.com'));

        self::getContainer()->get(TransportCallback::class)->addFailureByHashId($hash, 'Mailbox not found');

        $this->em->clear();
        $dnc = $this->getContainer()->get(\Mautic\LeadBundle\Entity\DoNotContactRepository::class)->findBy(['lead' => $stat->getLead()?->getId(), 'reason' => DoNotContact::BOUNCED]);
        $this->assertCount(1, $dnc, 'the bounce is recorded on the contact who got the copy');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function openProvider(): iterable
    {
        yield 'open pixel' => ['/email/%s.gif'];
        yield 'view in browser' => ['/email/view/%s'];
    }

    #[DataProvider('openProvider')]
    public function testOpenIsNotRecordedForAnEmailWithTrackingOff(string $uri): void
    {
        $stat = $this->createSentStat(false);

        $this->client->request(Request::METHOD_GET, sprintf($uri, $stat->getTrackingHash()), [], [], ['REMOTE_ADDR' => '203.0.113.90']);
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('analytics-code', (string) $this->client->getResponse()->getContent());

        $this->em->clear();
        $stat = $this->em->find(Stat::class, $stat->getId());
        $this->assertInstanceOf(Stat::class, $stat);
        $this->assertFalse($stat->getIsRead());
    }

    #[DataProvider('openProvider')]
    public function testCopySentWithTrackingOffStaysUntrackedAfterTheEmailTurnsTrackingOn(string $uri): void
    {
        $stat = $this->createSentStat(true, false);

        $this->client->request(Request::METHOD_GET, sprintf($uri, $stat->getTrackingHash()), [], [], ['REMOTE_ADDR' => '203.0.113.92']);
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('analytics-code', (string) $this->client->getResponse()->getContent());

        $this->em->clear();
        $stat = $this->em->find(Stat::class, $stat->getId());
        $this->assertInstanceOf(Stat::class, $stat);
        $this->assertFalse($stat->getIsRead());
    }

    public function testOpenIsRecordedForAnEmailWithTrackingOn(): void
    {
        $stat = $this->createSentStat(true);

        $this->client->request(Request::METHOD_GET, '/email/'.$stat->getTrackingHash().'.gif', [], [], ['REMOTE_ADDR' => '203.0.113.91']);
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $stat = $this->em->find(Stat::class, $stat->getId());
        $this->assertInstanceOf(Stat::class, $stat);
        $this->assertTrue($stat->getIsRead());
    }

    #[DataProvider('trackingProvider')]
    public function testPublicPreviewGetsTheAnalyticsCodeOnlyWithTrackingOn(bool $trackingEnabled): void
    {
        $email = $this->createEmail('Preview');
        $email->setSubject('Preview');
        $email->setEmailType('template');
        $email->setTemplate('blank');
        $email->setCustomHtml('<html><head></head><body>Hi</body></html>');
        $email->setPublicPreview(true);
        $email->setTrackingEnabled($trackingEnabled);
        $this->em->persist($email);
        $this->em->flush();
        $this->logoutUser();

        $this->client->request(Request::METHOD_GET, '/email/preview/'.$email->getId());
        $this->assertResponseIsSuccessful();

        $content = (string) $this->client->getResponse()->getContent();
        if ($trackingEnabled) {
            $this->assertStringContainsString('analytics-code', $content);
        } else {
            $this->assertStringNotContainsString('analytics-code', $content);
        }
    }

    public function testCloneKeepsTheTrackingOption(): void
    {
        $email = new Email();
        $email->setTrackingEnabled(false);

        $this->assertFalse((clone $email)->getTrackingEnabled());
    }

    public function testTrackingOptionThroughTheApi(): void
    {
        $this->client->request(Request::METHOD_POST, '/api/emails/new', $this->apiEmailPayload(['trackingEnabled' => 0]));
        $this->assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $emailId = $this->apiEmail()['id'];
        $this->assertFalse($this->apiEmail()['trackingEnabled']);

        $this->client->request(Request::METHOD_PUT, sprintf(self::API_EDIT_URL, $emailId), $this->apiEmailPayload(['language' => 'en']));
        $this->assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->assertFalse($this->apiEmail()['trackingEnabled'], 'a PUT without the option keeps tracking off');

        $this->client->request(Request::METHOD_PATCH, sprintf(self::API_EDIT_URL, $emailId), ['subject' => 'API tracking patched']);
        $this->assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->assertSame('API tracking patched', $this->apiEmail()['subject']);
        $this->assertFalse($this->apiEmail()['trackingEnabled'], 'a PATCH without the option keeps tracking off');

        $this->client->request(Request::METHOD_PUT, sprintf(self::API_EDIT_URL, $emailId), $this->apiEmailPayload(['language' => 'en', 'trackingEnabled' => 1]));
        $this->assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->assertTrue($this->apiEmail()['trackingEnabled'], 'a PUT with the option turns tracking on');

        $this->client->request(Request::METHOD_PATCH, sprintf(self::API_EDIT_URL, $emailId), ['subject' => self::API_EMAIL_NAME]);
        $this->assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->assertTrue($this->apiEmail()['trackingEnabled'], 'a PATCH without the option keeps tracking on');
    }

    /**
     * A copy that was sent while tracking was on still has tracked links, so the click follows the option the email has now.
     */
    #[DataProvider('trackingProvider')]
    public function testClickOnAnEarlierCopyFollowsTheOptionTheEmailHasNow(bool $trackingEnabledNow): void
    {
        $stat    = $this->createSentStat(true);
        $email   = $stat->getEmail();
        $contact = $stat->getLead();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertInstanceOf(Lead::class, $contact);

        $redirect = new Redirect();
        $redirect->setUrl(self::LINK_URL.'?who={contactfield=email}');
        $redirect->setRedirectId('trackingtoggleclick0000');
        $this->em->persist($redirect);

        $trackable = new Trackable();
        $trackable->setRedirect($redirect);
        $trackable->setChannel('email');
        $trackable->setChannelId($email->getId());
        $trackable->setHits(0);
        $trackable->setUniqueHits(0);
        $this->em->persist($trackable);

        $this->em->flush();
        // Turned off after the copy was sent
        $this->connection->update(MAUTIC_TABLE_PREFIX.'emails', ['tracking_enabled' => (int) $trackingEnabledNow], ['id' => $email->getId()]);

        $ct = ClickthroughHelper::encodeArrayForUrl([
            'source' => ['email', $email->getId()],
            'email'  => $email->getId(),
            'stat'   => $stat->getTrackingHash(),
            'lead'   => $contact->getId(),
        ]);
        $this->em->clear();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/r/'.$redirect->getRedirectId(), ['ct' => $ct], [], ['REMOTE_ADDR' => '203.0.113.93']);
        $this->assertResponseStatusCodeSame(Response::HTTP_FOUND, 'the link works either way');

        $target  = urldecode((string) $this->client->getResponse()->headers->get('Location'));
        $hits    = $this->getContainer()->get(\Mautic\PageBundle\Entity\HitRepository::class)->findBy(['redirect' => $redirect->getId()]);
        $cookies = [];
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        if ($trackingEnabledNow) {
            $this->assertCount(1, $hits, 'the click is recorded');
            $this->assertStringContainsString('opened@example.com', $target);

            return;
        }

        $this->assertSame([], $hits, 'no hit is recorded for the click');
        $this->assertStringNotContainsString('opened@example.com', $target, 'no contact data goes into the URL');
        $this->assertStringStartsWith(self::LINK_URL, $target);
        $this->assertNotInstanceOf(IpAddress::class, $this->getContainer()->get(\Mautic\CoreBundle\Entity\IpAddressRepository::class)->findOneBy(['ipAddress' => '203.0.113.93']), 'the IP address is not stored');
        $this->assertSame([], array_intersect(['mautic_device_id', 'mtc_id', 'mautic_referer_id'], array_keys($cookies)), 'no tracking cookie is set');
        $this->assertSame('1', $cookies['Blocked-Tracking'] ?? null, 'the page the link leads to is told not to track the visitor');

        $redirect = $this->em->find(Redirect::class, $redirect->getId());
        $this->assertInstanceOf(Redirect::class, $redirect);
        $this->assertSame(0, (int) $redirect->getHits(), 'the click is not counted either');
        $trackable = $this->getContainer()->get(\Mautic\PageBundle\Entity\TrackableRepository::class)->findOneBy(['redirect' => $redirect->getId()]);
        $this->assertInstanceOf(Trackable::class, $trackable);
        $this->assertSame(0, (int) $trackable->getHits());
    }

    /**
     * A translation is an email with its own option, and a new one starts with tracking on.
     */
    public function testTranslationOfAnEmailWithTrackingOffIsSentUntracked(): void
    {
        $segment = $this->createSegment('tracking-toggle-translation', []);
        $contact = $this->createLead('', '', 'french@example.com');
        $this->createListLead($segment, $contact);

        $email = $this->createEmail('Parent');
        $email->setSubject('Parent');
        $email->setEmailType('list');
        $email->setLists([$segment]);
        $email->setTemplate('blank');
        $email->setLanguage('en');
        $email->setCustomHtml('<!DOCTYPE html><html><body><a href="'.self::LINK_URL.'">offer</a></body></html>');
        $email->setTrackingEnabled(false);
        $this->em->persist($email);

        $translation = $this->createEmail('Translation');
        $translation->setSubject('Traduction');
        $translation->setEmailType('list');
        $translation->setTemplate('blank');
        $translation->setLanguage('fr');
        $translation->setCustomHtml('<!DOCTYPE html><html><body><a href="'.self::LINK_URL.'">offre</a></body></html>');
        $translation->setTranslationParent($email);
        $email->addTranslationChild($translation);
        $this->em->persist($translation);
        $this->em->flush();

        $this->connection->update(MAUTIC_TABLE_PREFIX.'leads', ['preferred_locale' => 'fr'], ['id' => $contact->getId()]);
        $this->em->clear();

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(Request::METHOD_POST, '/s/ajax?action=email:sendBatch', ['id' => $email->getId(), 'pending' => 1]);
        $this->assertResponseIsSuccessful();

        $message = self::getMailerMessagesByToAddress('french@example.com')[0] ?? null;
        $this->assertInstanceOf(MauticMessage::class, $message);
        $this->assertSame('Traduction', $message->getSubject(), 'the contact gets the translation');
        $body = quoted_printable_decode($message->getBody()->bodyToString());

        $this->assertStringContainsString('<a href="'.self::LINK_URL.'">offre</a>', $body, 'the link goes straight to its page');
        $this->assertDoesNotMatchRegularExpression('#/email/[^"/]+\.gif#', $body, 'no open pixel is added');
        $this->assertSame([], $this->getContainer()->get(\Mautic\PageBundle\Entity\RedirectRepository::class)->findBy(['url' => self::LINK_URL]));

        $stat = $this->getContainer()->get(\Mautic\EmailBundle\Entity\StatRepository::class)->findOneBy(['lead' => $contact->getId()]);
        $this->assertInstanceOf(Stat::class, $stat);
        $this->assertTrue(Stat::isHashUntracked($stat->getTrackingHash()), 'the copy stays untracked');
    }

    #[DataProvider('trackingProvider')]
    public function testResubscribePageGetsTheAnalyticsCodeOnlyWithTrackingOn(bool $trackingEnabled): void
    {
        $stat       = $this->createSentStat($trackingEnabled);
        $secretHash = self::getContainer()->get(MailHashHelper::class)->getEmailHash('opened@example.com');

        $this->client->request(Request::METHOD_GET, sprintf('/email/resubscribe/%s/%s/%s', $stat->getTrackingHash(), 'opened@example.com', $secretHash));
        $this->assertResponseIsSuccessful();

        $content = (string) $this->client->getResponse()->getContent();
        if ($trackingEnabled) {
            $this->assertStringContainsString('analytics-code', $content);
        } else {
            $this->assertStringNotContainsString('analytics-code', $content);
        }
    }

    public function testDetailsOfATranslationSayWhyTrackingIsOff(): void
    {
        $email = $this->createEmail('Parent details');
        $email->setSubject('Parent details');
        $email->setEmailType('template');
        $email->setTrackingEnabled(false);
        $this->em->persist($email);

        $translation = $this->createEmail('Translation details');
        $translation->setSubject('Translation details');
        $translation->setEmailType('template');
        $translation->setLanguage('fr');
        $translation->setTranslationParent($email);
        $email->addTranslationChild($translation);
        $this->em->persist($translation);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/view/'.$translation->getId());
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('#email-tracking-off'), 'the badge is shown');
        $this->assertStringContainsString('is a translation or an A/B test variant of', (string) $this->client->getResponse()->getContent());

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/edit/'.$translation->getId());
        $this->assertResponseIsSuccessful();
        $this->assertSame('1', $crawler->filter('input[name="emailform[trackingEnabled]"]:checked')->attr('value'), 'the translation keeps its own choice');
        $this->assertStringContainsString('is a translation or an A/B test variant of', $crawler->filter('#email-tracking-off-inherited')->text());

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/edit/'.$email->getId());
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('#email-tracking-off-inherited'), 'the parent has nothing to follow');
    }

    public function testEmailFormHasTheOptionAndDetailsShowItIsOff(): void
    {
        $email = $this->createEmail('Form tracking');
        $email->setSubject('Form tracking');
        $email->setEmailType('template');
        $email->setTemplate('blank');
        $email->setCustomHtml('<html><body>Hi</body></html>');
        $email->setTrackingEnabled(false);
        $this->em->persist($email);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/edit/'.$email->getId());
        $this->assertResponseIsSuccessful();
        $this->assertCount(2, $crawler->filter('input[name="emailform[trackingEnabled]"]'));
        $this->assertSame('0', $crawler->filter('input[name="emailform[trackingEnabled]"]:checked')->attr('value'));

        $this->client->request(Request::METHOD_GET, '/s/emails/view/'.$email->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Opens and clicks aren&#039;t recorded for this email.', (string) $this->client->getResponse()->getContent());
        $this->assertCount(1, $this->client->getCrawler()->filter('#email-tracking-off'), 'the badge next to the email type is shown');
        $this->assertStringContainsString('New opens aren&#039;t counted', (string) $this->client->getResponse()->getContent());

        $email->setTrackingEnabled(true);
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/s/emails/view/'.$email->getId());
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $this->client->getCrawler()->filter('#email-tracking-off'), 'no badge while tracking is on');
        $this->assertStringNotContainsString('New opens aren&#039;t counted', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function apiEmailPayload(array $overrides = []): array
    {
        return $overrides + [
            'name'       => self::API_EMAIL_NAME,
            'subject'    => self::API_EMAIL_NAME,
            'emailType'  => 'template',
            'customHtml' => '<html><body>Hi</body></html>',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function apiEmail(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true)['email'];
    }

    private function createSentStat(bool $trackingEnabled, bool $copyTrackingEnabled = true): Stat
    {
        $contact = new Lead();
        $contact->setEmail('opened@example.com');
        $this->em->persist($contact);

        $email = $this->createEmail('Opened');
        $email->setSubject('Opened');
        $email->setEmailType('template');
        $email->setTrackingEnabled($trackingEnabled);
        $this->em->persist($email);

        $stat = new Stat();
        $stat->setEmail($email);
        $stat->setLead($contact);
        $stat->setEmailAddress('opened@example.com');
        $trackingHash = 'trackingtoggle'.($trackingEnabled ? 'on' : 'off').($copyTrackingEnabled ? 'on' : 'off');
        $stat->setTrackingHash($copyTrackingEnabled ? $trackingHash : Stat::markHashUntracked($trackingHash));
        $stat->setDateSent(new \DateTime()->modify('-80 second'));
        $this->em->persist($stat);
        $this->em->flush();

        $this->logoutUser();

        return $stat;
    }
}
