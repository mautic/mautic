<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use DeviceDetector\DeviceDetector;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Entity\IpAddressRepository;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\LeadBundle\Tracker\Factory\DeviceDetectorFactory\DeviceDetectorFactoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

#[CoversClass(IpLookupHelper::class)]
final class IpLookupHelperTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&DeviceDetector
     */
    private \PHPUnit\Framework\MockObject\MockObject $deviceDetector;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&DeviceDetectorFactoryInterface
     */
    private \PHPUnit\Framework\MockObject\MockObject $deviceDetectorFactory;

    protected function setUp(): void
    {
        $this->deviceDetectorFactory = $this->createMock(DeviceDetectorFactoryInterface::class);
        $this->deviceDetector        = $this->createMock(DeviceDetector::class);

        defined('MAUTIC_ENV') || define('MAUTIC_ENV', 'test');
    }

    public function testDeviceDetectorBotsDetectionTrue(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);

        $this->deviceDetector
            ->method('isBot')
            ->willReturn(true);

        $ip = $this->getIpHelper($request);
        $this->assertFalse($ip->getIpAddress()->isTrackable());
    }

    public function testDeviceDetectorBotsDetectionFalse(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.53']);

        $this->deviceDetector
            ->method('isBot')
            ->willReturn(false);

        $ip = $this->getIpHelper($request);
        $this->assertTrue($ip->getIpAddress()->isTrackable());
    }

    #[TestDox('Check if IP outside a request that local IP is returned')]
    public function testLocalIpIsReturnedWhenNotInRequestScope(): void
    {
        $ip = $this->getIpHelper()->getIpAddress();

        $this->assertEquals('127.0.0.1', $ip->getIpAddress());
    }

    #[TestDox('Check that the first IP is returned when the request is a proxy')]
    public function testClientIpIsReturnedFromProxy(): void
    {
        $request = new Request([], [], [], [], [], ['HTTP_X_FORWARDED_FOR' => '73.77.245.52,10.8.0.2,192.168.0.1']);
        $ip      = $this->getIpHelper($request)->getIpAddress();

        $this->assertEquals('73.77.245.52', $ip->getIpAddress());
    }

    #[TestDox('Check that the first IP is returned with a web proxy')]
    public function testClientIpIsReturnedFromRequest(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.53']);
        $ip      = $this->getIpHelper($request)->getIpAddress();

        $this->assertEquals('73.77.245.53', $ip->getIpAddress());
    }

    #[TestDox('Check that a local IP is returned for internal IPs')]
    public function testLocalIpIsReturnedForInternalNetworkIp(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '192.168.0.1']);
        $ip      = $this->getIpHelper($request)->getIpAddress();

        $this->assertEquals('127.0.0.1', $ip->getIpAddress());
    }

    #[TestDox('Check that internal IP is returned if track_private_ip_ranges is set to true')]
    public function testInternalNetworkIpIsReturnedIfSetToTrack(): void
    {
        $request                  = new Request([], [], [], [], [], ['REMOTE_ADDR' => '192.168.0.1']);
        $mockCoreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $mockCoreParametersHelper
            ->method('get')
            ->willReturnCallback(
                fn ($param, $defaultValue) => 'track_private_ip_ranges' === $param ? true : $defaultValue
            );
        $ip = $this->getIpHelper($request, $mockCoreParametersHelper)->getIpAddress();

        $this->assertEquals('192.168.0.1', $ip->getIpAddress());
    }

    #[TestDox('Check that prefetch requests are not trackable')]
    public function testIsRequestTrackableWithPrefetchHeader(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $request->headers->set('Purpose', 'prefetch');

        $result = $this->getIpHelper($request)->isRequestTrackable();

        $this->assertFalse($result);
    }

    #[TestDox('Check that prerender requests are not trackable')]
    public function testIsRequestTrackableWithSecPurposePrerenderHeader(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $request->headers->set('Sec-Purpose', 'prerender');

        $result = $this->getIpHelper($request)->isRequestTrackable();

        $this->assertFalse($result);
    }

    public function testIsRequestTrackableWithCombinedSecPurposeHeader(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $request->headers->set('Sec-Purpose', 'prefetch;prerender');

        $this->assertFalse($this->getIpHelper($request)->isRequestTrackable());
    }

    public function testIsRequestTrackableWithSecPurposeNextToAnotherPurpose(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $request->headers->set('Purpose', 'something-else');
        $request->headers->set('Sec-Purpose', 'prefetch');

        $this->assertFalse($this->getIpHelper($request)->isRequestTrackable());
    }

    #[TestDox('Check that GPC requests are not trackable')]
    public function testIsRequestTrackableWithGpcHeader(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $request->headers->set('Sec-GPC', '1');

        $result = $this->getIpHelper($request)->isRequestTrackable();

        $this->assertFalse($result);
    }

    #[TestDox('Check that DNT requests are not trackable')]
    public function testIsRequestTrackableWithDntHeader(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $request->headers->set('DNT', '1');

        $result = $this->getIpHelper($request)->isRequestTrackable();

        $this->assertFalse($result);
    }

    #[TestDox('Check that HEAD requests are not trackable')]
    public function testIsRequestTrackableWithHeadMethod(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $request->setMethod('HEAD');

        $result = $this->getIpHelper($request)->isRequestTrackable();

        $this->assertFalse($result);
    }

    #[TestDox('Check that normal requests are trackable')]
    public function testIsRequestTrackableReturnsTrueForNormalRequest(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);

        $result = $this->getIpHelper($request)->isRequestTrackable();

        $this->assertTrue($result);
    }

    #[TestDox('Check that requests without request context fall back to IP trackability')]
    public function testIsRequestTrackableWithoutRequest(): void
    {
        $result = $this->getIpHelper()->isRequestTrackable();

        // Returns true since there's no request to check and the IP (127.0.0.1) is trackable
        $this->assertTrue($result);
    }

    /**
     * @return iterable<string, array{array<string, string>, string, bool}>
     */
    public static function countableRequestProvider(): iterable
    {
        yield 'normal request' => [[], 'GET', true];
        yield 'Do Not Track' => [['DNT' => '1'], 'GET', true];
        yield 'Global Privacy Control' => [['Sec-GPC' => '1'], 'GET', true];
        yield 'prefetch' => [['Purpose' => 'prefetch'], 'GET', false];
        yield 'prerender' => [['Sec-Purpose' => 'prerender'], 'GET', false];
        yield 'combined prefetch and prerender' => [['Sec-Purpose' => 'prefetch;prerender'], 'GET', false];
        yield 'prefetch with a parameter' => [['Sec-Purpose' => 'prefetch; anonymous-client-ip'], 'GET', false];
        yield 'prefetch next to another Purpose value' => [['Purpose' => 'something-else', 'Sec-Purpose' => 'prefetch'], 'GET', false];
        yield 'HEAD request' => [[], 'HEAD', false];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('countableRequestProvider')]
    public function testIsRequestCountable(array $headers, string $method, bool $countable): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52', 'REQUEST_METHOD' => $method]);
        $request->headers->add($headers);

        $this->assertSame($countable, $this->getIpHelper($request)->isRequestCountable());
    }

    public function testIsRequestCountableIsFalseForBots(): void
    {
        $this->deviceDetector->method('isBot')->willReturn(true);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $request->headers->set('DNT', '1');

        $this->assertFalse($this->getIpHelper($request)->isRequestCountable());
    }

    public function testIsRequestCountableIsFalseForExcludedIpAddresses(): void
    {
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')
            ->willReturnCallback(static fn (string $name): ?array => 'do_not_track_ips' === $name ? ['73.77.245.0/24'] : null);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $request->headers->set('Sec-GPC', '1');

        $this->assertFalse($this->getIpHelper($request, $coreParametersHelper)->isRequestCountable());
    }

    public function testIsRequestCountableIsFalseForAnExcludedPrivateAddress(): void
    {
        // Private ranges aren't tracked by default, so the address would otherwise be checked as 127.0.0.1
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')
            ->willReturnCallback(static fn (string $name): ?array => 'do_not_track_ips' === $name ? ['10.0.0.5'] : null);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '10.0.0.5']);
        $request->headers->set('DNT', '1');

        $this->assertFalse($this->getIpHelper($request, $coreParametersHelper)->isRequestCountable());
    }

    public function testIsRequestCountableIgnoresAForwardedAddressFromAnUntrustedSender(): void
    {
        // An excluded visitor can't get counted by sending a forwarded address of their own
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')
            ->willReturnCallback(static fn (string $name): ?array => 'do_not_track_ips' === $name ? ['203.0.113.9'] : null);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '73.77.245.52']);
        $request->headers->set('DNT', '1');

        $this->assertFalse($this->getIpHelper($request, $coreParametersHelper)->isRequestCountable());
    }

    public function testIsRequestCountableKeepsAnExcludedVisitorOutBehindAnUntrustedProxy(): void
    {
        // The proxy isn't in the trusted proxies, so only Mautic's own lookup sees the excluded visitor behind it
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')
            ->willReturnCallback(static fn (string $name): ?array => 'do_not_track_ips' === $name ? ['73.77.245.52'] : null);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '73.77.245.52']);
        $request->headers->set('DNT', '1');

        $this->assertFalse($this->getIpHelper($request, $coreParametersHelper)->isRequestCountable());
    }

    public function testIsRequestCountableChecksTheVisitorBehindATrustedProxy(): void
    {
        // The proxy is excluded, the visitor it forwards for isn't
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')
            ->willReturnCallback(static fn (string $name): ?array => 'do_not_track_internal_ips' === $name ? ['10.0.0.1'] : null);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '73.77.245.52']);
        $request->headers->set('DNT', '1');

        $trustedProxies   = Request::getTrustedProxies();
        $trustedHeaderSet = Request::getTrustedHeaderSet();
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR);

        try {
            $this->assertTrue($this->getIpHelper($request, $coreParametersHelper)->isRequestCountable());
        } finally {
            Request::setTrustedProxies($trustedProxies, $trustedHeaderSet);
        }
    }

    public function testIsRequestCountableIsFalseWhenATrustedProxySendsConflictingHeaders(): void
    {
        $request = new Request([], [], [], [], [], [
            'REMOTE_ADDR'          => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '73.77.245.52',
            'HTTP_FORWARDED'       => 'for=198.51.100.7',
        ]);
        $request->headers->set('DNT', '1');

        $trustedProxies   = Request::getTrustedProxies();
        $trustedHeaderSet = Request::getTrustedHeaderSet();
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_FORWARDED);

        try {
            $this->assertFalse($this->getIpHelper($request)->isRequestCountable());
        } finally {
            Request::setTrustedProxies($trustedProxies, $trustedHeaderSet);
        }
    }

    public function testIsRequestCountableIgnoresAnExcludedFallbackAddress(): void
    {
        // A private visitor isn't checked as 127.0.0.1, so excluding 127.0.0.1 doesn't stop their count
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')
            ->willReturnCallback(static fn (string $name): ?array => 'do_not_track_ips' === $name ? ['127.0.0.1'] : null);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '10.0.0.5']);
        $request->headers->set('DNT', '1');

        $this->assertTrue($this->getIpHelper($request, $coreParametersHelper)->isRequestCountable());
    }

    public function testIsRequestCountableDoesNotStoreTheIpAddress(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $request->headers->set('Sec-GPC', '1');
        $requestStack = new RequestStack([$request]);

        $repository = $this->createMock(IpAddressRepository::class);
        $repository->expects($this->never())->method('saveEntity');
        $repository->expects($this->never())->method('__call');
        $this->deviceDetectorFactory->method('create')->willReturn($this->deviceDetector);

        $helper = new IpLookupHelper($requestStack, $repository, $this->createStub(CoreParametersHelper::class), $this->deviceDetectorFactory);
        $helper->reset();

        $this->assertTrue($helper->isRequestCountable());
    }

    public function testIsRequestCountableWithoutRequest(): void
    {
        $this->assertFalse($this->getIpHelper()->isRequestCountable());
    }

    public function testIsRequestCountableIsFalseWithoutAVisitorAddress(): void
    {
        $this->assertFalse($this->getIpHelper(new Request())->isRequestCountable());
    }

    #[TestDox('Check that a bot request is not trackable and its IP address is not saved')]
    public function testIsRequestTrackableDoesNotSaveBotIpAddress(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);

        $this->deviceDetector
            ->method('isBot')
            ->willReturn(true);

        $repository = $this->createMock(IpAddressRepository::class);
        $repository->expects($this->never())->method('saveEntity');

        $this->assertFalse($this->getIpHelper($request, null, $repository)->isRequestTrackable());
    }

    #[TestDox('Check that a request from an IP on the do-not-track list is not trackable and the IP address is not saved')]
    public function testIsRequestTrackableDoesNotSaveDoNotTrackIpAddress(): void
    {
        $request                  = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $mockCoreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $mockCoreParametersHelper
            ->method('get')
            ->willReturnCallback(
                fn ($param): ?array => 'do_not_track_ips' === $param ? ['73.77.245.52'] : null
            );

        $repository = $this->createMock(IpAddressRepository::class);
        $repository->expects($this->never())->method('saveEntity');

        $this->assertFalse($this->getIpHelper($request, $mockCoreParametersHelper, $repository)->isRequestTrackable());
    }

    public function testVisitorIsUntrackedOnlyOnceMarked(): void
    {
        $helper = $this->getIpHelper(new Request());
        $this->assertFalse($helper->isVisitorUntracked());

        $helper->markVisitorAsUntracked();
        $this->assertTrue($helper->isVisitorUntracked());

        // Without a request there is no visitor to mark
        $helper = $this->getIpHelper();
        $helper->markVisitorAsUntracked();
        $this->assertFalse($helper->isVisitorUntracked());
    }

    public function testQueuedRequestChecksPrivacyWithoutPersistingAnAddress(): void
    {
        $repository = $this->createMock(IpAddressRepository::class);
        $repository->expects($this->never())->method('saveEntity');
        $this->deviceDetector->method('isBot')->willReturn(true);
        $helper = $this->getIpHelper(mockRepository: $repository);

        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '81.2.69.142']);
        $this->assertFalse($helper->isRequestTrackableForRequest($request));
        $this->assertTrue($helper->isRequestTrackableForRequest($request, false));

        $request->headers->set('Sec-Purpose', 'anonymous-client-ip; prefetch');
        $this->assertFalse($helper->isRequestTrackableForRequest($request, false));
        $request->headers->remove('Sec-Purpose');
        $request->headers->set('Sec-GPC', '1');
        $this->assertFalse($helper->isRequestTrackableForRequest($request, false));
        $request->headers->remove('Sec-GPC');
        $request->headers->set('DNT', '1');
        $this->assertFalse($helper->isRequestTrackableForRequest($request, false));
        $request->headers->remove('DNT');
        $request->setMethod('HEAD');
        $this->assertFalse($helper->isRequestTrackableForRequest($request, false));
    }

    #[DataProvider('provideRequestScopes')]
    public function testRequestChecksBlockedIpAndAgentBeforeAnonymizing(bool $liveRequest): void
    {
        $repository = $this->createMock(IpAddressRepository::class);
        $repository->expects($this->never())->method('saveEntity');
        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturnMap([
            ['anonymize_ip', null, true],
            ['do_not_track_ips', null, ['81.2.69.142']],
            ['do_not_track_bots', null, ['ConfiguredBot']],
        ]);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '81.2.69.142']);
        $helper  = $this->getIpHelper($liveRequest ? $request : null, $parameters, $repository);
        $this->assertFalse($helper->isRequestTrackableForRequest($request, false));

        $request->server->set('REMOTE_ADDR', '81.2.69.143');
        $request->headers->set('User-Agent', 'ConfiguredBot');
        $this->assertFalse($helper->isRequestTrackableForRequest($request, false));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testAcceptedQueuedHitReusesRealAddressAcrossWorkerResets(): void
    {
        $repository = $this->createMock(IpAddressRepository::class);
        $request    = new Request([], [], [], [], [], ['REMOTE_ADDR' => '81.2.69.142']);
        $stored     = null;
        $repository->expects($this->exactly(2))->method('__call')->with('findOneByIpAddress', ['81.2.69.142'])
            ->willReturnCallback(static function () use (&$stored): ?IpAddress {
                return $stored;
            });
        $repository->expects($this->once())->method('saveEntity')
            ->willReturnCallback(static function (IpAddress $address) use (&$stored): void {
                $stored = $address;
            });
        $helper = $this->getIpHelper(mockRepository: $repository);

        $this->assertTrue($helper->isRequestTrackableForRequest($request));
        $first = $helper->getIpAddressForRequest($request);
        $this->assertSame('81.2.69.142', $first->getIpAddress());

        $helper->reset();
        $this->assertTrue($helper->isRequestTrackableForRequest($request));
        $this->assertSame($first, $helper->getIpAddressForRequest($request));
    }

    #[DataProvider('provideAnonymization')]
    public function testUnstoredQueuedAddressNeverQueriesOrSavesTheRepository(bool $anonymize): void
    {
        $repository = $this->createMock(IpAddressRepository::class);
        $repository->expects($this->never())->method('__call');
        $repository->expects($this->never())->method('saveEntity');
        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturnMap([['anonymize_ip', null, $anonymize]]);
        $helper  = $this->getIpHelper(mockCoreParametersHelper: $parameters, mockRepository: $repository);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '81.2.69.142']);

        $address = $helper->getUnstoredIpAddressForRequest($request);
        $this->assertSame($anonymize ? '*.*.*.*' : '81.2.69.142', $address->getIpAddress());
        $this->assertNull($address->getId());
    }

    #[DataProvider('provideDeviceDetectorChecks')]
    public function testLiveRequestUsesExistingTrackabilityOverride(bool $checkDeviceDetector): void
    {
        $this->deviceDetectorFactory->method('create')->willReturn($this->deviceDetector);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '81.2.69.142']);
        $stack   = new RequestStack([$request]);
        $helper = $this->getMockBuilder(IpLookupHelper::class)
            ->setConstructorArgs([$stack, $this->createStub(IpAddressRepository::class), $this->createStub(CoreParametersHelper::class), $this->deviceDetectorFactory])
            ->onlyMethods(['isRequestTrackable'])
            ->getMock();
        $helper->method('isRequestTrackable')->willReturn(false);
        $helper->reset();

        $this->assertFalse($helper->isRequestTrackableForRequest($request, $checkDeviceDetector));
    }

    #[DataProvider('provideDeviceDetectorChecks')]
    public function testLiveRequestUsesExistingAddressOverride(bool $checkDeviceDetector): void
    {
        $this->deviceDetectorFactory->method('create')->willReturn($this->deviceDetector);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '81.2.69.142']);
        $stack   = new RequestStack([$request]);
        $address = new IpAddress('81.2.69.143');
        $helper  = $this->getMockBuilder(IpLookupHelper::class)
            ->setConstructorArgs([$stack, $this->createStub(IpAddressRepository::class), $this->createStub(CoreParametersHelper::class), $this->deviceDetectorFactory])
            ->onlyMethods(['getIpAddress'])
            ->getMock();
        $helper->method('getIpAddress')->willReturn($address);
        $helper->reset();

        $this->assertSame($address, $helper->getIpAddressForRequest($request, $checkDeviceDetector));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testLiveMailProxyPolicyDoesNotLeakIntoTheNextCheck(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '81.2.69.142']);
        $this->deviceDetector->method('isBot')->willReturn(true);
        $helper = $this->getIpHelper($request);

        $this->assertTrue($helper->isRequestTrackableForRequest($request, false));
        $this->assertFalse($helper->isRequestTrackable());
        $this->assertFalse($helper->getIpAddressForRequest($request, false)->isTrackable());
        $this->assertFalse($helper->getIpAddressForRequest($request)->isTrackable());
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testRelaxedEmailAddressLookupDoesNotChangeNormalTrackability(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '81.2.69.142']);
        $this->deviceDetector->method('isBot')->willReturn(true);
        $helper = $this->getIpHelper($request);

        $this->assertTrue($helper->isRequestTrackableForRequest($request, false));
        $helper->getIpAddressForRequest($request, false);
        $this->assertFalse($helper->isRequestTrackable());
    }

    public function testQueuedPrivateAddressExclusionIsCheckedBeforeStorageFallback(): void
    {
        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturnMap([
            ['do_not_track_ips', null, ['192.168.10.25']],
            ['track_private_ip_ranges', null, false],
        ]);
        $repository = $this->createMock(IpAddressRepository::class);
        $repository->expects($this->never())->method('saveEntity');
        $helper  = $this->getIpHelper(mockCoreParametersHelper: $parameters, mockRepository: $repository);
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '192.168.10.25']);

        $this->assertFalse($helper->isRequestTrackableForRequest($request, false));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testLiveAddressOverrideExceptionRestoresTheDetectorPolicy(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '81.2.69.142']);
        $stack   = new RequestStack([$request]);
        $this->deviceDetector->method('isBot')->willReturn(true);
        $this->deviceDetectorFactory->method('create')->willReturn($this->deviceDetector);
        $helper = $this->getMockBuilder(IpLookupHelper::class)
            ->setConstructorArgs([$stack, $this->createStub(IpAddressRepository::class), $this->createStub(CoreParametersHelper::class), $this->deviceDetectorFactory])
            ->onlyMethods(['getIpAddress'])
            ->getMock();
        $helper->method('getIpAddress')->willThrowException(new \RuntimeException('plugin lookup failed'));
        $helper->reset();

        try {
            $helper->getIpAddressForRequest($request, false);
            $this->fail('The plugin exception must reach the caller.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('plugin lookup failed', $exception->getMessage());
        }

        $this->assertFalse($helper->isRequestTrackable());
    }

    #[DataProvider('provideProxyTrust')]
    public function testQueuedRequestOnlyAcceptsForwardedIdentityFromATrustedProxy(bool $trusted): void
    {
        $request = new Request([], [], [], [], [], [
            'REMOTE_ADDR'          => '81.2.69.142',
            'HTTP_X_FORWARDED_FOR' => '73.77.245.52',
        ]);
        $repository = $this->createMock(IpAddressRepository::class);
        $repository->expects($this->never())->method('__call');
        $repository->expects($this->never())->method('saveEntity');
        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturnMap([
            ['do_not_track_ips', null, ['81.2.69.142']],
            ['trusted_proxies', [], $trusted ? ['81.2.69.142'] : []],
        ]);
        $helper           = $this->getIpHelper(mockCoreParametersHelper: $parameters, mockRepository: $repository);
        $trustedProxies   = Request::getTrustedProxies();
        $trustedHeaderSet = Request::getTrustedHeaderSet();

        try {
            // A console worker does not run the HTTP TrustMiddleware.
            Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
            $this->assertSame($trusted, $helper->isRequestTrackableForRequest($request, false));
            $this->assertSame($trusted ? '73.77.245.52' : '81.2.69.142', $helper->getUnstoredIpAddressForRequest($request)->getIpAddress());
            $this->assertSame([], Request::getTrustedProxies());
            $this->assertSame(Request::HEADER_X_FORWARDED_FOR, Request::getTrustedHeaderSet());
        } finally {
            Request::setTrustedProxies($trustedProxies, $trustedHeaderSet);
        }
    }

    public function testQueuedRequestWithConflictingTrustedHeadersIsNotStored(): void
    {
        $request = new Request([], [], [], [], [], [
            'REMOTE_ADDR'          => '81.2.69.142',
            'HTTP_X_FORWARDED_FOR' => '73.77.245.52',
            'HTTP_FORWARDED'       => 'for=81.2.69.143',
        ]);
        $repository = $this->createMock(IpAddressRepository::class);
        $repository->expects($this->never())->method('saveEntity');
        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturnMap([['trusted_proxies', [], ['81.2.69.142']]]);
        $helper           = $this->getIpHelper(mockCoreParametersHelper: $parameters, mockRepository: $repository);
        $trustedProxies   = Request::getTrustedProxies();
        $trustedHeaderSet = Request::getTrustedHeaderSet();

        try {
            Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_FORWARDED);
            $this->assertFalse($helper->isRequestTrackableForRequest($request, false));
            $this->assertSame([], Request::getTrustedProxies());
            $this->assertSame(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_FORWARDED, Request::getTrustedHeaderSet());
        } finally {
            Request::setTrustedProxies($trustedProxies, $trustedHeaderSet);
        }
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideDeviceDetectorChecks(): iterable
    {
        yield 'normal request' => [true];
        yield 'mail proxy' => [false];
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideRequestScopes(): iterable
    {
        yield 'queued request' => [false];
        yield 'live request' => [true];
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideAnonymization(): iterable
    {
        yield 'anonymized' => [true];
        yield 'real address' => [false];
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideProxyTrust(): iterable
    {
        yield 'untrusted peer' => [false];
        yield 'configured proxy' => [true];
    }

    private function getIpHelper(?Request $request = null, ?CoreParametersHelper $mockCoreParametersHelper = null, ?IpAddressRepository $mockRepository = null): IpLookupHelper
    {
        $requestStack = new RequestStack();

        if ($request) {
            $requestStack->push($request);
        }

        if (null === $mockRepository) {
            $mockRepository = $this->createMock(IpAddressRepository::class);
            $mockRepository
                ->method('__call')
                ->with('findOneByIpAddress')
                ->willReturn(null);
        }

        if (null === $mockCoreParametersHelper) {
            $mockCoreParametersHelper = $this->createMock(CoreParametersHelper::class);
            $mockCoreParametersHelper
                ->method('get')
                ->willReturn(null);
        }

        $this->deviceDetectorFactory
            ->method('create')
            ->willReturnCallback(
                fn (): \PHPUnit\Framework\MockObject\MockObject => $this->deviceDetector
            );

        $helper = new IpLookupHelper($requestStack, $mockRepository, $mockCoreParametersHelper, $this->deviceDetectorFactory);
        $helper->reset();

        return $helper;
    }
}
