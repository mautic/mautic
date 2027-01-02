<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDevice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Cookie as ResponseCookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * A consent tool withdraws tracking consent through /mtc/withdraw: Mautic expires its tracking cookies and forgets
 * the device of that browser, and only that one.
 */
final class TrackingConsentWithdrawalFunctionalTest extends MauticMysqlTestCase
{
    private const string BROWSER_DEVICE = 'consentwithdrawal000001';

    private const string STORED_COPY    = 'consentwithdrawal000002';

    private const string OTHER_DEVICE   = 'consentwithdrawal000003';

    private const string DEVICE_COOKIE  = 'mautic_device_id';

    private const string CONTACT_COOKIE = 'mtc_id';

    private const string REFERER_COOKIE = 'mautic_referer_id';

    private const string SESSION_COOKIE = 'mautic_session_id';

    protected $useCleanupRollback = false;

    /**
     * @return iterable<string, array{string|null, string|null, string[]}>
     */
    public static function heldDeviceIdProvider(): iterable
    {
        yield 'in the cookie' => [self::BROWSER_DEVICE, null, [self::BROWSER_DEVICE]];
        yield 'in localStorage, sent by the tracking script' => [null, self::STORED_COPY, [self::STORED_COPY]];
        yield 'a different one in each' => [self::BROWSER_DEVICE, self::STORED_COPY, [self::BROWSER_DEVICE, self::STORED_COPY]];
        yield 'two different ones on the site, sent by the tracking script' => [null, self::BROWSER_DEVICE.','.self::STORED_COPY, [self::BROWSER_DEVICE, self::STORED_COPY]];
        yield 'more than the tracking script can hold' => [null, self::BROWSER_DEVICE.','.self::STORED_COPY.','.self::OTHER_DEVICE, [self::BROWSER_DEVICE, self::STORED_COPY]];
        yield 'nowhere' => [null, null, []];
    }

    /**
     * @param string[] $forgotten
     */
    #[DataProvider('heldDeviceIdProvider')]
    public function testWithdrawalForgetsTheDevicesOfThisBrowserOnly(?string $cookie, ?string $parameter, array $forgotten): void
    {
        $contact = $this->createContactWithDevices();
        if (null !== $cookie) {
            $this->client->getCookieJar()->set(new Cookie(self::DEVICE_COOKIE, $cookie));
        }
        $this->client->getCookieJar()->set(new Cookie(self::CONTACT_COOKIE, (string) $contact->getId()));
        $this->client->getCookieJar()->set(new Cookie(self::REFERER_COOKIE, '1'));
        $contacts = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadRepository::class)->count([]);

        $this->client->request(Request::METHOD_POST, '/mtc/withdraw', null === $parameter ? [] : [self::DEVICE_COOKIE => $parameter]);

        $this->assertResponseIsSuccessful();
        $this->assertSame(['success' => 1], json_decode((string) $this->client->getResponse()->getContent(), true));

        foreach ([self::DEVICE_COOKIE, self::CONTACT_COOKIE, self::REFERER_COOKIE, self::SESSION_COOKIE] as $name) {
            $expired = $this->findResponseCookie($name);
            $this->assertInstanceOf(ResponseCookie::class, $expired, $name.' is sent back');
            $this->assertTrue($expired->isCleared(), $name.' is expired');
            $this->assertSame(ResponseCookie::SAMESITE_NONE, $expired->getSameSite(), $name.' also expires for a request sent by another site');
        }

        $kept = array_values(array_diff([self::BROWSER_DEVICE, self::OTHER_DEVICE, self::STORED_COPY], $forgotten));
        sort($kept);
        $this->assertSame($kept, $this->getTrackingIds($contact));
        $this->assertSame($contacts, $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadRepository::class)->count([]), 'no contact is created for the request');
    }

    public function testAForgottenDeviceIdNoLongerLeadsBackToTheContact(): void
    {
        $contact = $this->createContactWithDevices();
        $this->client->getCookieJar()->set(new Cookie(self::DEVICE_COOKIE, self::BROWSER_DEVICE));
        $this->client->request(Request::METHOD_POST, '/mtc/withdraw');
        $this->assertResponseIsSuccessful();

        // A new browser, so nothing a service kept from the request before is used
        $this->client->enableReboot();
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set(new Cookie(self::DEVICE_COOKIE, self::BROWSER_DEVICE));
        $this->client->request(Request::METHOD_GET, '/mtc');
        $this->assertResponseIsSuccessful();

        $this->assertNotSame($contact->getId(), json_decode((string) $this->client->getResponse()->getContent(), true)['id']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function valueThatIsNoDeviceIdProvider(): iterable
    {
        // The database compares without the space at the end, so this one would find the device
        yield 'a device ID with a space at the end' => [self::BROWSER_DEVICE.' '];
        yield 'a device ID in a longer value' => [self::BROWSER_DEVICE.'%'];
        yield 'a value longer than a device ID can be' => [str_repeat('a', 5000)];
    }

    #[DataProvider('valueThatIsNoDeviceIdProvider')]
    public function testAValueThatCannotBeADeviceIdForgetsNothing(string $value): void
    {
        $contact = $this->createContactWithDevices();
        $this->client->getCookieJar()->set(new Cookie(self::DEVICE_COOKIE, $value));

        $this->client->request(Request::METHOD_POST, '/mtc/withdraw', [self::DEVICE_COOKIE => $value]);

        $this->assertResponseIsSuccessful();
        $this->assertSame([self::BROWSER_DEVICE, self::STORED_COPY, self::OTHER_DEVICE], $this->getTrackingIds($contact));
    }

    public function testAContactIdAloneForgetsNothing(): void
    {
        $contact = $this->createContactWithDevices();
        $this->client->getCookieJar()->set(new Cookie(self::CONTACT_COOKIE, (string) $contact->getId()));

        $this->client->request(Request::METHOD_POST, '/mtc/withdraw', [self::CONTACT_COOKIE => $contact->getId()]);

        $this->assertResponseIsSuccessful();
        $this->assertSame([self::BROWSER_DEVICE, self::STORED_COPY, self::OTHER_DEVICE], $this->getTrackingIds($contact));
    }

    public function testAGetRequestForgetsNothing(): void
    {
        $contact = $this->createContactWithDevices();
        $this->client->getCookieJar()->set(new Cookie(self::DEVICE_COOKIE, self::BROWSER_DEVICE));

        $this->client->request(Request::METHOD_GET, '/mtc/withdraw');

        $this->assertResponseStatusCodeSame(404);
        $this->assertContains(self::BROWSER_DEVICE, $this->getTrackingIds($contact));
    }

    /**
     * A user of Mautic isn't tracked as a contact, so there is nothing of theirs to forget in the browser they are logged in with.
     */
    public function testALoggedInUserIsToldThatNothingWasWithdrawn(): void
    {
        $contact = $this->createContactWithDevices();
        $this->loginUser($this->getContainer()->get(\Mautic\UserBundle\Entity\UserRepository::class)->findOneBy(['username' => 'admin']));
        $this->client->getCookieJar()->set(new Cookie(self::DEVICE_COOKIE, self::BROWSER_DEVICE));

        $this->client->request(Request::METHOD_POST, '/mtc/withdraw');

        $this->assertResponseIsSuccessful();
        $this->assertSame(['success' => 0], json_decode((string) $this->client->getResponse()->getContent(), true));
        $this->assertContains(self::BROWSER_DEVICE, $this->getTrackingIds($contact));
        $this->assertNull($this->findResponseCookie(self::DEVICE_COOKIE));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function sessionCookieValueProvider(): iterable
    {
        yield 'a session ID as Mautic made them' => ['3a8f0c1d9b7e4f6a2c5d8e1f0a9b7c6d5e4f3a2b', true];
        yield 'the name of a cookie that belongs to something else' => ['__Host-session', false];
        yield 'a value no cookie can be named after' => ['a;b', false];
    }

    /**
     * The value of the session cookie names one more cookie to expire, and the browser decides what that value is.
     */
    #[DataProvider('sessionCookieValueProvider')]
    public function testOnlyASessionIdNamesACookieToExpire(string $value, bool $expired): void
    {
        $this->logoutUser();
        $this->client->getCookieJar()->set(new Cookie(self::SESSION_COOKIE, $value));

        $this->client->request(Request::METHOD_POST, '/mtc/withdraw');

        $this->assertResponseIsSuccessful();
        $this->assertSame($expired, $this->findResponseCookie($value) instanceof ResponseCookie);
        $this->assertTrue($this->findResponseCookie(self::DEVICE_COOKIE)?->isCleared(), 'the tracking cookies expire all the same');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function trackingScriptScenarioProvider(): iterable
    {
        // A consent tool can withdraw consent in a callback that runs right before the first page event is sent
        yield 'before the first page event is sent' => ['consent-withdrawal-before-first-delivery.js'];
        // or while the answer to it, which sets Mautic's cookie again, is still on its way
        yield 'while the first page event is on its way' => ['consent-withdrawal-during-first-delivery.js'];
        // or on a site that Mautic's CORS settings let no answer through for
        yield 'when CORS lets no answer through' => ['consent-withdrawal-refused-by-cors.js'];
        // where page events travel as the tracking image, which sets Mautic's cookie again just the same
        yield 'while the tracking image is still loading' => ['consent-withdrawal-during-tracking-image.js'];
        // and the lookup of the contact that follows the image sets it once more
        yield 'while the contact lookup is on its way' => ['consent-withdrawal-during-contact-lookup.js'];
        yield 'when the visitor leaves the page before it was sent' => ['consent-withdrawal-leaving-the-page.js'];
        yield 'when nothing can be sent at all' => ['consent-withdrawal-not-sent.js'];
        yield 'when a page event stays on its way longer than the withdrawal waits' => ['consent-withdrawal-after-the-wait.js'];
    }

    /**
     * Runs the tracking script itself in a minimal browser.
     *
     * Loading the tracking script marks the whole process as not trackable, which would break the tests that follow.
     */
    #[DataProvider('trackingScriptScenarioProvider')]
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testTheTrackingScriptWithdrawsConsent(string $scenario): void
    {
        if (null === new ExecutableFinder()->find('node')) {
            $this->markTestSkipped('Node.js is needed to run the tracking script.');
        }

        $this->client->request(Request::METHOD_GET, '/mtc.js');
        $this->assertResponseIsSuccessful();

        $scriptPath = (string) tempnam(sys_get_temp_dir(), 'mautic-tracking-');
        file_put_contents($scriptPath, (string) $this->client->getResponse()->getContent());

        try {
            $process = new Process(['node', __DIR__.'/../Fixtures/'.$scenario, $scriptPath]);
            $process->mustRun();
            $this->assertSame('', $process->getErrorOutput());
        } finally {
            unlink($scriptPath);
        }
    }

    private function createContactWithDevices(): Lead
    {
        $contact = new Lead();
        $contact->setEmail('consent-withdrawal@example.com');
        $this->em->persist($contact);

        foreach ([self::BROWSER_DEVICE => 'desktop', self::STORED_COPY => 'tablet', self::OTHER_DEVICE => 'smartphone'] as $trackingId => $type) {
            $device = new LeadDevice();
            $device->setLead($contact);
            $device->setTrackingId($trackingId);
            $device->setDateAdded(new \DateTime());
            $device->setDevice($type);
            $this->em->persist($device);
        }

        $this->em->flush();
        $this->logoutUser();

        return $contact;
    }

    /**
     * @return string[] the tracking IDs the contact's devices still have
     */
    private function getTrackingIds(Lead $contact): array
    {
        $this->em->clear();

        $trackingIds = [];
        foreach ($this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadDeviceRepository::class)->findBy(['lead' => $contact->getId()]) as $device) {
            if (null !== $device->getTrackingId()) {
                $trackingIds[] = $device->getTrackingId();
            }
        }
        sort($trackingIds);

        return $trackingIds;
    }

    private function findResponseCookie(string $name): ?ResponseCookie
    {
        foreach ($this->client->getResponse()->headers->getCookies() as $cookie) {
            if ($name === $cookie->getName()) {
                return $cookie;
            }
        }

        return null;
    }
}
