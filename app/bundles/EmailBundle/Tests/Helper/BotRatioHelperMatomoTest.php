<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Helper;

use DeviceDetector\DeviceDetector;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Entity\IpAddressRepository;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Helper\BotRatioHelper;
use Mautic\LeadBundle\Tracker\Factory\DeviceDetectorFactory\DeviceDetectorFactoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Test Matomo Device Detector integration with BotRatioHelper.
 */
final class BotRatioHelperMatomoTest extends TestCase
{
    #[DataProvider('provideCoreAndRatioAgentPolicies')]
    public function testRealDetectorAndRatioOnlyFixturesHaveDifferentPolicies(string $userAgent, bool $coreAllows): void
    {
        $factory = $this->createStub(DeviceDetectorFactoryInterface::class);
        $factory->method('create')->willReturnCallback(static fn (string $agent): DeviceDetector => new DeviceDetector($agent));
        $repository = $this->createMock(IpAddressRepository::class);
        $repository->expects($this->never())->method('saveEntity');
        $request = new Request([], [], [], [], [], [
            'REMOTE_ADDR'     => '81.2.69.142',
            'HTTP_USER_AGENT' => $userAgent,
        ]);
        $ipHelper = new IpLookupHelper(new RequestStack([$request]), $repository, $this->createStub(CoreParametersHelper::class), $factory);
        $ipHelper->reset();
        $this->assertSame($coreAllows, $ipHelper->isRequestTrackableForRequest($request));

        $stat = new Stat();
        $stat->setDateSent(new \DateTime('2026-01-01T12:00:00Z'));
        $hit   = new \DateTime('2026-01-01T12:01:20Z');
        $ratio = new BotRatioHelper($factory, blockedUserAgents: [$userAgent]);
        $this->assertFalse($ratio->isHitByBot($stat, $hit, new IpAddress('81.2.69.142'), $userAgent));

        $stat->setDateSent(new \DateTime('2026-01-01T12:02:40Z'));
        $this->assertTrue($ratio->isHitByBot($stat, $hit, new IpAddress('81.2.69.142'), $userAgent));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideCoreAndRatioAgentPolicies(): iterable
    {
        yield 'Matomo bot is refused before the ratio' => ['Mozilla/5.0 (compatible; Codewisebot/2.0; +http://www.nosite.com/somebot.htm)', false];
        yield 'configured ratio signal is not a Matomo bot' => ['MauticRatioOnlyTest/1.0', true];
    }

    #[DataProvider('knownBotUserAgentsProvider')]
    public function testMatomoDetectorIdentifiesKnownBots(string $userAgent, string $expectedBotName): void
    {
        $deviceDetectorMock = $this->createMock(DeviceDetector::class);
        $deviceDetectorMock->expects($this->once())
            ->method('parse');
        $deviceDetectorMock->expects($this->once())
            ->method('isBot')
            ->willReturn(true);

        $deviceDetectorFactoryMock = $this->createMock(DeviceDetectorFactoryInterface::class);
        $deviceDetectorFactoryMock->expects($this->once())
            ->method('create')
            ->with($userAgent)
            ->willReturn($deviceDetectorMock);

        $botRatioHelper = new BotRatioHelper($deviceDetectorFactoryMock);

        $emailStatMock    = $this->createMock(Stat::class);
        $emailSent        = new \DateTime('-1 second');
        $emailStatMock->method('getDateSent')->willReturn($emailSent);
        $emailHitDateTime = new \DateTime();
        $ipAddress        = new IpAddress('1.2.3.4');

        $result = $botRatioHelper->isHitByBot($emailStatMock, $emailHitDateTime, $ipAddress, $userAgent);
        $this->assertTrue($result, "Expected bot to be detected for user agent: {$userAgent}");
    }

    public function testFallbackToRatioBasedWhenMatomoReturnsNegative(): void
    {
        $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36';

        $deviceDetectorMock = $this->createMock(DeviceDetector::class);
        $deviceDetectorMock->method('parse');
        $deviceDetectorMock->method('isBot')->willReturn(false);

        $deviceDetectorFactoryMock = $this->createMock(DeviceDetectorFactoryInterface::class);
        $deviceDetectorFactoryMock->method('create')->willReturn($deviceDetectorMock);

        $botRatioHelper = new BotRatioHelper($deviceDetectorFactoryMock, 0.6, 2, [], ['1.2.3.*']);
        $emailStatMock  = $this->createMock(Stat::class);
        $emailSent      = new \DateTime('-1 second');
        $emailStatMock->method('getDateSent')->willReturn($emailSent);

        $emailHitDateTime = new \DateTime();
        $ipAddress        = new IpAddress('1.2.3.4');

        $result = $botRatioHelper->isHitByBot($emailStatMock, $emailHitDateTime, $ipAddress, $userAgent);
        $this->assertTrue($result, 'Expected bot to be detected via ratio-based logic when Matomo returns false');
    }

    public function testGgphtDomainAloneDoesNotMatchMailProviderProxy(): void
    {
        $deviceDetectorFactoryMock = $this->createStub(DeviceDetectorFactoryInterface::class);
        $botRatioHelper            = new BotRatioHelper($deviceDetectorFactoryMock);

        $this->assertFalse($botRatioHelper->isMailProviderProxy('Googlebot/2.1 (ggpht.com)'));
    }

    #[DataProvider('mailProviderProxyUserAgentsProvider')]
    public function testMailProviderProxiesAreNotClassifiedAsBots(string $userAgent): void
    {
        $deviceDetectorFactoryMock = $this->createMock(DeviceDetectorFactoryInterface::class);
        $deviceDetectorFactoryMock->expects($this->never())->method('create');

        $botRatioHelper = new BotRatioHelper($deviceDetectorFactoryMock);
        $emailStatMock  = $this->createMock(Stat::class);
        $emailStatMock->method('getDateSent')->willReturn(new \DateTime('-1 second'));

        $result = $botRatioHelper->isEmailOpenHitByBot(
            $emailStatMock,
            new \DateTime(),
            new IpAddress('1.2.3.4'),
            $userAgent,
        );

        $this->assertFalse($result);
    }

    #[DataProvider('mailProviderProxyUserAgentsProvider')]
    public function testMailProxyExceptionDoesNotAffectOrdinaryBotChecks(string $userAgent): void
    {
        $detector = $this->createStub(DeviceDetector::class);
        $detector->method('isBot')->willReturn(true);
        $factory = $this->createStub(DeviceDetectorFactoryInterface::class);
        $factory->method('create')->willReturn($detector);
        $helper = new BotRatioHelper($factory);
        $stat = new Stat();
        $stat->setDateSent(new \DateTime('2026-01-01T12:00:00Z'));
        $hit = new \DateTime('2026-01-01T12:00:01Z');
        $address = new IpAddress('81.2.69.142');

        $this->assertTrue($helper->isHitByBot($stat, $hit, $address, $userAgent));
        $this->assertFalse($helper->isEmailOpenHitByBot($stat, $hit, $address, $userAgent));
        $this->assertTrue($helper->isHitByBot($stat, $hit, $address, $userAgent));
    }

    public function testEmailMethodRetainsFourArgumentPluginOverride(): void
    {
        $helper = new class($this->createStub(DeviceDetectorFactoryInterface::class)) extends BotRatioHelper {
            public int $calls = 0;

            public function isHitByBot(Stat $emailStat, \DateTimeInterface $emailHitDateTime, IpAddress $ipAddress, string $userAgent): bool
            {
                ++$this->calls;

                return true;
            }
        };
        $stat = new Stat();
        $hit = new \DateTimeImmutable('2026-01-01T12:00:01Z');
        $address = new IpAddress('81.2.69.142');
        $this->assertTrue($helper->isEmailOpenHitByBot($stat, $hit, $address, 'GoogleImageProxy'));
        $this->assertSame(1, $helper->calls);
        $this->assertTrue($helper->isHitByBot($stat, $hit, $address, 'GoogleImageProxy'));
        $this->assertSame(2, $helper->calls);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mailProviderProxyUserAgentsProvider(): iterable
    {
        yield 'Gmail image proxy' => [
            'Mozilla/5.0 (Windows NT 5.1; rv:11.0) Gecko Firefox/11.0 (via ggpht.com GoogleImageProxy)',
        ];
        yield 'Gmail image proxy legacy signature' => [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) GmailImageProxy',
        ];
        yield 'Yahoo mail proxy' => [
            'Yahoo! Mail Proxy',
        ];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function knownBotUserAgentsProvider(): iterable
    {
        yield 'Googlebot' => [
            'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
            'Googlebot',
        ];

        yield 'Bingbot' => [
            'Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)',
            'BingBot',
        ];

        yield 'AhrefsBot' => [
            'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)',
            'aHrefs Bot',
        ];

        yield 'Facebookbot' => [
            'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)',
            'Facebookbot',
        ];

        yield 'Twitterbot' => [
            'Twitterbot/1.0',
            'Twitterbot',
        ];

        yield 'LinkedInBot' => [
            'LinkedInBot/1.0 (compatible; Mozilla/5.0; Apache-HttpClient +http://www.linkedin.com)',
            'LinkedInBot',
        ];
    }
}
