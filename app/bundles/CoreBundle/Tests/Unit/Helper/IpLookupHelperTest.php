<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use DeviceDetector\DeviceDetector;
use Mautic\CoreBundle\Entity\IpAddressRepository;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\LeadBundle\Tracker\Factory\DeviceDetectorFactory\DeviceDetectorFactoryInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

#[CoversClass(IpLookupHelper::class)]
#[AllowMockObjectsWithoutExpectations]
final class IpLookupHelperTest extends TestCase
{
    /**
     * @var MockObject&DeviceDetector
     */
    private MockObject $deviceDetector;

    /**
     * @var MockObject&DeviceDetectorFactoryInterface
     */
    private MockObject $deviceDetectorFactory;

    protected function setUp(): void
    {
        $this->deviceDetectorFactory = $this->createMock(DeviceDetectorFactoryInterface::class);
        $this->deviceDetector        = $this->createMock(DeviceDetector::class);

        if (!defined('MAUTIC_ENV')) {
            define('MAUTIC_ENV', 'test');
        }
    }

    public function testDeviceDetectorBotsDetectionTrue(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.52']);

        $this->deviceDetector->expects($this->once())
            ->method('isBot')
            ->willReturn(true);

        $ip = $this->getIpHelper($request);
        $this->assertFalse($ip->getIpAddress()->isTrackable());
    }

    public function testDeviceDetectorBotsDetectionFalse(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.53']);

        $this->deviceDetector->expects($this->once())
            ->method('isBot')
            ->willReturn(false);

        $ip = $this->getIpHelper($request);
        $this->assertTrue($ip->getIpAddress()->isTrackable());
    }

    #[TestDox('Check if IP outside a request that local IP is returned')]
    public function testLocalIpIsReturnedWhenNotInRequestScope(): void
    {
        $ip = $this->getIpHelper()->getIpAddress();

        $this->assertSame('127.0.0.1', $ip->getIpAddress());
    }

    #[TestDox('Check that a non-string IP falls back to the local IP')]
    public function testLocalIpIsReturnedForNonStringIp(): void
    {
        $ip = $this->getIpHelper()->getIpAddress(['8.8.8.8']);

        $this->assertSame('127.0.0.1', $ip->getIpAddress());
    }

    #[TestDox('Check that the first IP is returned when the request is a proxy')]
    public function testClientIpIsReturnedFromProxy(): void
    {
        $request = new Request([], [], [], [], [], ['HTTP_X_FORWARDED_FOR' => '73.77.245.52,10.8.0.2,192.168.0.1']);
        $ip      = $this->getIpHelper($request)->getIpAddress();

        $this->assertSame('73.77.245.52', $ip->getIpAddress());
    }

    #[TestDox('Check that the first IP is returned with a web proxy')]
    public function testClientIpIsReturnedFromRequest(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '73.77.245.53']);
        $ip      = $this->getIpHelper($request)->getIpAddress();

        $this->assertSame('73.77.245.53', $ip->getIpAddress());
    }

    #[TestDox('Check that a local IP is returned for internal IPs')]
    public function testLocalIpIsReturnedForInternalNetworkIp(): void
    {
        $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '192.168.0.1']);
        $ip      = $this->getIpHelper($request)->getIpAddress();

        $this->assertSame('127.0.0.1', $ip->getIpAddress());
    }

    #[TestDox('Check that internal IP is returned if track_private_ip_ranges is set to true')]
    public function testInternalNetworkIpIsReturnedIfSetToTrack(): void
    {
        $request                  = new Request([], [], [], [], [], ['REMOTE_ADDR' => '192.168.0.1']);
        $mockCoreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $mockCoreParametersHelper
            ->method('get')
            ->willReturnCallback(
                fn (string $param, $defaultValue) => 'track_private_ip_ranges' === $param ? true : $defaultValue
            );
        $ip = $this->getIpHelper($request, $mockCoreParametersHelper)->getIpAddress();

        $this->assertSame('192.168.0.1', $ip->getIpAddress());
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
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function scriptReportedSignalProvider(): iterable
    {
        foreach (['global_privacy_control', 'do_not_track'] as $parameter) {
            yield $parameter.' true' => [[$parameter => 'true'], false];
            yield $parameter.' 1' => [[$parameter => '1'], false];
            yield $parameter.' with whitespace and capitals' => [[$parameter => ' TRUE '], false];
            yield $parameter.' false' => [[$parameter => 'false'], true];
            yield $parameter.' 0' => [[$parameter => '0'], true];
            yield $parameter.' empty' => [[$parameter => ''], true];
            yield $parameter.' undefined' => [[$parameter => 'undefined'], true];
            yield $parameter.' as an array' => [[$parameter => ['true']], true];
        }

        yield 'neither signal' => [['page_url' => 'https://example.com/'], true];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('scriptReportedSignalProvider')]
    public function testIsRequestTrackableWithSignalReportedInTheQuery(array $parameters, bool $trackable): void
    {
        $request = new Request($parameters, [], ['_route' => 'mautic_page_tracker'], [], [], ['REMOTE_ADDR' => '73.77.245.52']);

        $this->assertSame($trackable, $this->getIpHelper($request)->isRequestTrackable());
    }

    /**
     * After a pixel the script looks the contact up and sends the signals of that page view along.
     *
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('scriptReportedSignalProvider')]
    public function testIsRequestTrackableWithSignalReportedToTheContactLookup(array $parameters, bool $trackable): void
    {
        $request = new Request($parameters, [], ['_route' => 'mautic_page_tracker_getcontact'], [], [], ['REMOTE_ADDR' => '73.77.245.52']);

        $this->assertSame($trackable, $this->getIpHelper($request)->isRequestTrackable());
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('scriptReportedSignalProvider')]
    public function testIsRequestTrackableWithSignalReportedInTheBody(array $parameters, bool $trackable): void
    {
        $request = new Request([], $parameters, ['_route' => 'mautic_page_tracker_cors'], [], [], ['REMOTE_ADDR' => '73.77.245.52', 'REQUEST_METHOD' => 'POST']);

        $this->assertSame($trackable, $this->getIpHelper($request)->isRequestTrackable());
    }

    /**
     * @return iterable<string, array{string, array<string, string>, array<string, string>, bool}>
     */
    public static function signalTurnedOffProvider(): iterable
    {
        $gpcHeader = ['Sec-GPC' => '1'];
        $dntHeader = ['DNT' => '1'];
        $gpcScript = ['global_privacy_control' => 'true'];
        $dntScript = ['do_not_track' => 'true'];

        yield 'Global Privacy Control off, its header' => ['respect_global_privacy_control', $gpcHeader, [], true];
        yield 'Global Privacy Control off, its parameter' => ['respect_global_privacy_control', [], $gpcScript, true];
        yield 'Global Privacy Control off, the Do Not Track header' => ['respect_global_privacy_control', $dntHeader, [], false];
        yield 'Global Privacy Control off, the Do Not Track parameter' => ['respect_global_privacy_control', [], $dntScript, false];
        yield 'Do Not Track off, its header' => ['respect_do_not_track', $dntHeader, [], true];
        yield 'Do Not Track off, its parameter' => ['respect_do_not_track', [], $dntScript, true];
        yield 'Do Not Track off, the Global Privacy Control header' => ['respect_do_not_track', $gpcHeader, [], false];
        yield 'Do Not Track off, the Global Privacy Control parameter' => ['respect_do_not_track', [], $gpcScript, false];
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $parameters
     */
    #[DataProvider('signalTurnedOffProvider')]
    public function testIsRequestTrackableFollowsTheSettingOfEachSignal(string $settingTurnedOff, array $headers, array $parameters, bool $trackable): void
    {
        $request = new Request($parameters, [], ['_route' => 'mautic_page_tracker'], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $request->headers->add($headers);

        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->willReturnCallback(
            static fn (string $name): ?bool => $name === $settingTurnedOff ? false : null
        );

        $this->assertSame($trackable, $this->getIpHelper($request, $coreParametersHelper)->isRequestTrackable());
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function signalWithAnEmptySettingProvider(): iterable
    {
        yield 'Global Privacy Control' => ['respect_global_privacy_control', ['Sec-GPC' => '1']];
        yield 'Do Not Track' => ['respect_do_not_track', ['DNT' => '1']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('signalWithAnEmptySettingProvider')]
    public function testASignalIsRespectedWhenItsSettingWasSavedEmpty(string $emptySetting, array $headers): void
    {
        $request = new Request([], [], ['_route' => 'mautic_page_tracker'], [], [], ['REMOTE_ADDR' => '73.77.245.52']);
        $request->headers->add($headers);

        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->willReturnCallback(
            static fn (string $name): ?string => $name === $emptySetting ? '' : null
        );

        $this->assertFalse($this->getIpHelper($request, $coreParametersHelper)->isRequestTrackable());
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, string>}>
     */
    public static function signalInOnePlaceOnlyProvider(): iterable
    {
        foreach (['global_privacy_control', 'do_not_track'] as $parameter) {
            yield $parameter.' true in the query, false in the body' => [[$parameter => 'true'], [$parameter => 'false']];
            yield $parameter.' false in the query, true in the body' => [[$parameter => 'false'], [$parameter => 'true']];
        }
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $body
     */
    #[DataProvider('signalInOnePlaceOnlyProvider')]
    public function testIsRequestTrackableIsFalseWhenTheSignalIsTrueInEitherPlace(array $query, array $body): void
    {
        $request = new Request($query, $body, ['_route' => 'mautic_page_tracker_cors'], [], [], ['REMOTE_ADDR' => '73.77.245.52', 'REQUEST_METHOD' => 'POST']);

        $this->assertFalse($this->getIpHelper($request)->isRequestTrackable());
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function routeOutsideTheTrackingScriptProvider(): iterable
    {
        foreach (['global_privacy_control', 'do_not_track'] as $parameter) {
            yield 'landing page, '.$parameter => ['mautic_page_public', $parameter];
            yield 'redirect, '.$parameter => ['mautic_url_redirect', $parameter];
            yield 'asset download, '.$parameter => ['mautic_asset_download', $parameter];
            yield 'no route, '.$parameter => [null, $parameter];
        }
    }

    /**
     * Outside the tracking script's own routes the parameters come from whoever wrote the link, not from the visitor.
     */
    #[DataProvider('routeOutsideTheTrackingScriptProvider')]
    public function testIsRequestTrackableIgnoresTheParametersOutsideTheTrackingRoutes(?string $route, string $parameter): void
    {
        $attributes = null === $route ? [] : ['_route' => $route];
        $request    = new Request([$parameter => 'true'], [$parameter => 'true'], $attributes, [], [], ['REMOTE_ADDR' => '73.77.245.52']);

        $this->assertTrue($this->getIpHelper($request)->isRequestTrackable());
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
                fn (string $param): ?array => 'do_not_track_ips' === $param ? ['73.77.245.52'] : null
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
                fn (): MockObject => $this->deviceDetector
            );

        $helper = new IpLookupHelper($requestStack, $mockRepository, $mockCoreParametersHelper, $this->deviceDetectorFactory);
        $helper->reset();

        return $helper;
    }
}
