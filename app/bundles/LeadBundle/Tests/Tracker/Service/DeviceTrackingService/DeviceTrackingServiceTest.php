<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Tracker\Service\DeviceTrackingService;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\CookieHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Helper\RandomHelper\RandomHelperInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Entity\LeadDeviceRepository;
use Mautic\LeadBundle\Tests\Helper\ContactTrackingPreferenceHelperTrait;
use Mautic\LeadBundle\Tracker\Service\DeviceTrackingService\DeviceTrackingService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class DeviceTrackingServiceTest extends \PHPUnit\Framework\TestCase
{
    use ContactTrackingPreferenceHelperTrait;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&CookieHelper
     */
    private \PHPUnit\Framework\MockObject\MockObject $cookieHelperMock;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&EntityManagerInterface
     */
    private \PHPUnit\Framework\MockObject\MockObject $entityManagerMock;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&RandomHelperInterface
     */
    private \PHPUnit\Framework\MockObject\MockObject $randomHelperMock;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&LeadDeviceRepository
     */
    private \PHPUnit\Framework\MockObject\MockObject $leadDeviceRepositoryMock;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&RequestStack
     */
    private \PHPUnit\Framework\MockObject\MockObject $requestStackMock;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&CorePermissions
     */
    private \PHPUnit\Framework\MockObject\MockObject $security;

    protected function setUp(): void
    {
        $this->cookieHelperMock            = $this->createMock(CookieHelper::class);
        $this->entityManagerMock           = $this->createMock(EntityManagerInterface::class);
        $this->randomHelperMock            = $this->createMock(RandomHelperInterface::class);
        $this->leadDeviceRepositoryMock    = $this->createMock(LeadDeviceRepository::class);
        $this->requestStackMock            = $this->createMock(RequestStack::class);
        $this->security                    = $this->createMock(CorePermissions::class);
    }

    public function testIsTrackedTrue(): void
    {
        $trackingId  = 'randomTrackingId';
        $requestMock = $this->createStub(Request::class);

        $this->requestStackMock->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($requestMock);

        $this->cookieHelperMock->expects($this->once())
            ->method('getCookie')
            ->with('mautic_device_id', null)
            ->willReturn($trackingId);
        $leadDeviceMock = $this->createStub(LeadDevice::class);
        $leadDeviceMock->method('getLead')->willReturn(new Lead());

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $this->leadDeviceRepositoryMock->expects($this->once())
            ->method('getByTrackingId')
            ->with($trackingId)
            ->willReturn($leadDeviceMock);

        $this->assertTrue($this->getDeviceTrackingService()->isTracked());
    }

    public function testIsTrackedFalse(): void
    {
        $trackingId  = 'randomTrackingId';
        $requestMock = $this->createStub(Request::class);

        $this->requestStackMock->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($requestMock);

        $this->cookieHelperMock->expects($this->once())
            ->method('getCookie')
            ->with('mautic_device_id', null)
            ->willReturn($trackingId);

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $this->leadDeviceRepositoryMock->expects($this->once())
            ->method('getByTrackingId')
            ->with($trackingId)
            ->willReturn(null);

        $this->assertFalse($this->getDeviceTrackingService()->isTracked());
    }

    public function testGetTrackedDeviceCookie(): void
    {
        $trackingId     = 'randomTrackingId';
        $leadDeviceMock = $this->createStub(LeadDevice::class);
        $leadDeviceMock->method('getLead')->willReturn(new Lead());
        $requestMock    = $this->createStub(Request::class);

        $this->requestStackMock->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($requestMock);

        $this->cookieHelperMock->expects($this->once())
            ->method('getCookie')
            ->with('mautic_device_id', null)
            ->willReturn($trackingId);

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $this->leadDeviceRepositoryMock->expects($this->once())
            ->method('getByTrackingId')
            ->with($trackingId)
            ->willReturn($leadDeviceMock);

        $this->assertSame($leadDeviceMock, $this->getDeviceTrackingService()->getTrackedDevice());
    }

    public function testGetTrackedDeviceGetFromRequest(): void
    {
        $trackingId     = 'randomTrackingId';
        $requestMock    = $this->createMock(Request::class);
        $leadDeviceMock = $this->createStub(LeadDevice::class);
        $leadDeviceMock->method('getLead')->willReturn(new Lead());

        $this->requestStackMock->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($requestMock);

        $this->cookieHelperMock->expects($this->once())
            ->method('getCookie')
            ->with('mautic_device_id', null)
            ->willReturn(null);

        $requestMock->expects($this->once())
            ->method('get')
            ->with('mautic_device_id', null)
            ->willReturn($trackingId);

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $this->leadDeviceRepositoryMock->expects($this->once())
            ->method('getByTrackingId')
            ->with($trackingId)
            ->willReturn($leadDeviceMock);

        $this->assertSame($leadDeviceMock, $this->getDeviceTrackingService()->getTrackedDevice());
    }

    public function testGetTrackedDeviceNoTrackingId(): void
    {
        $requestMock = $this->createMock(Request::class);

        $this->requestStackMock->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($requestMock);

        $this->cookieHelperMock->expects($this->once())
            ->method('getCookie')
            ->with('mautic_device_id', null)
            ->willReturn(null);

        $requestMock->expects($this->once())
            ->method('get')
            ->with('mautic_device_id', null)
            ->willReturn(null);

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $this->leadDeviceRepositoryMock->expects($this->never())
            ->method('getByTrackingId');

        $this->assertNotInstanceOf(LeadDevice::class, $this->getDeviceTrackingService()->getTrackedDevice());
    }

    public function testGetTrackedDeviceNoRequest(): void
    {
        $deviceTrackingService = $this->getDeviceTrackingService();
        $this->assertNotInstanceOf(LeadDevice::class, $deviceTrackingService->getTrackedDevice());
    }

    /**
     * Test tracking device with already tracked current device.
     */
    public function testTrackCurrentDeviceAlreadyTracked(): void
    {
        $leadDeviceMock        = $this->createStub(LeadDevice::class);
        $trackingId            = 'randomTrackingId';
        $trackedLeadDeviceMock = $this->createStub(LeadDevice::class);
        $trackedLeadDeviceMock->method('getLead')->willReturn(new Lead());

        $requestMock = $this->createStub(Request::class);
        $this->requestStackMock->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($requestMock);

        $this->cookieHelperMock->expects($this->once())
            ->method('getCookie')
            ->with('mautic_device_id', null)
            ->willReturn($trackingId);

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $this->leadDeviceRepositoryMock->expects($this->once())
            ->method('getByTrackingId')
            ->with($trackingId)
            ->willReturn($trackedLeadDeviceMock);

        $deviceTrackingService = $this->getDeviceTrackingService();

        $deviceTrackingService->trackCurrentDevice($leadDeviceMock, false);
    }

    /**
     * Test tracking device with already tracked current device, replace existing tracking.
     */
    public function testTrackCurrentDeviceAlreadyTrackedReplaceExistingTracking(): void
    {
        $leadDeviceMock           = $this->createMock(LeadDevice::class);
        $trackedLeadDeviceMock    = $this->createStub(LeadDevice::class);
        $trackedLeadDeviceMock->method('getLead')->willReturn(new Lead());
        $requestMock              = $this->createStub(Request::class);
        $trackingId               = 'randomTrackingId';
        $uniqueTrackingIdentifier = '1234567890abcdefghij123';

        $this->requestStackMock->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($requestMock);

        $this->cookieHelperMock->expects($this->once())
            ->method('getCookie')
            ->with('mautic_device_id', null)
            ->willReturn($trackingId);

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);
        $matcher = $this->any();

        $this->leadDeviceRepositoryMock->expects($matcher)->method('getByTrackingId')
            ->willReturnCallback(function (...$parameters) use ($matcher, $trackingId, $trackedLeadDeviceMock) {
                if (1 === $matcher->numberOfInvocations()) {
                    $this->assertSame($trackingId, $parameters[0]);

                    return $trackedLeadDeviceMock;
                }
            });

        $this->randomHelperMock->expects($this->once())
            ->method('generate')
            ->with(23)
            ->willReturn($uniqueTrackingIdentifier);

        $this->entityManagerMock->expects($this->once())
            ->method('persist')
            ->with($leadDeviceMock);

        // index 0-3 for leadDeviceRepository::findOneBy
        $leadDeviceMock->method('getTrackingId')
            ->willReturnOnConsecutiveCalls(null, $uniqueTrackingIdentifier);

        $leadDeviceMock->expects($this->once())
            ->method('setTrackingId')
            ->with($uniqueTrackingIdentifier)
            ->willReturn($leadDeviceMock);

        $leadDeviceMock->expects($this->atLeastOnce())
            ->method('getLead')
            ->willReturn(new Lead());
        $matcher = $this->atLeastOnce();

        $this->cookieHelperMock->expects($matcher)->method('setCookie')
            ->willReturnCallback(function (...$parameters) use ($matcher, $uniqueTrackingIdentifier): void {
                if (1 === $matcher->numberOfInvocations()) {
                    $this->assertSame('mautic_device_id', $parameters[0]);
                    $this->assertSame($uniqueTrackingIdentifier, $parameters[1]);
                    $this->assertSame(31_536_000, $parameters[2]);
                }
            });

        $this->assertSame($leadDeviceMock, $this->getDeviceTrackingService()->trackCurrentDevice($leadDeviceMock, true));
    }

    /**
     * Test tracking device without already tracked current device.
     */
    public function testTrackCurrentDeviceNotTrackedYet(): void
    {
        $leadDeviceMock           = $this->createMock(LeadDevice::class);
        $uniqueTrackingIdentifier = '1234567890abcdefghij123';
        $requestMock              = $this->createMock(Request::class);

        $this->requestStackMock->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($requestMock);

        $this->cookieHelperMock->expects($this->once())
            ->method('getCookie')
            ->with('mautic_device_id', null)
            ->willReturn(null);

        $requestMock->expects($this->once())
            ->method('get')
            ->with('mautic_device_id', null)
            ->willReturn(null);

        $this->randomHelperMock->expects($this->once())
            ->method('generate')
            ->with(23)
            ->willReturn($uniqueTrackingIdentifier);

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        // index 0-3 for leadDeviceRepository::findOneBy
        $leadDeviceMock->method('getTrackingId')
            ->willReturnOnConsecutiveCalls(null, $uniqueTrackingIdentifier);

        $leadDeviceMock->expects($this->once())
            ->method('setTrackingId')
            ->with($uniqueTrackingIdentifier)
            ->willReturn($leadDeviceMock);

        $leadDeviceMock->expects($this->atLeastOnce())
            ->method('getLead')
            ->willReturn(new Lead());

        $matcher = $this->atLeastOnce();
        $this->cookieHelperMock->expects($matcher)->method('setCookie')
            ->willReturnCallback(function (...$parameters) use ($matcher, $uniqueTrackingIdentifier): void {
                if (1 === $matcher->numberOfInvocations()) {
                    $this->assertSame('mautic_device_id', $parameters[0]);
                    $this->assertSame($uniqueTrackingIdentifier, $parameters[1]);
                    $this->assertSame(31_536_000, $parameters[2]);
                }
            });

        $this->entityManagerMock->expects($this->once())
            ->method('persist')
            ->with($leadDeviceMock);

        $this->entityManagerMock->expects($this->once())
            ->method('flush');

        $this->assertSame($leadDeviceMock, $this->getDeviceTrackingService()->trackCurrentDevice($leadDeviceMock, false));
    }

    /**
     * Test that a user is not tracked.
     */
    public function testUserIsNotTracked(): void
    {
        $this->leadDeviceRepositoryMock->expects($this->never())
            ->method('getByTrackingId');

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(false);

        $this->getDeviceTrackingService()->getTrackedDevice();
    }

    public function testADeviceTrackedEarlierInTheRequestIsReplacedForAContactWhoTurnedTrackingOff(): void
    {
        $contactWhoTurnedTrackingOff = $this->createStub(Lead::class);
        $contactWhoTurnedTrackingOff->method('getId')->willReturn(5);

        $earlierDevice = new LeadDevice();
        $earlierDevice->setLead(new Lead());

        $device = new LeadDevice();
        $device->setLead($contactWhoTurnedTrackingOff);

        $this->security->method('isAnonymous')->willReturn(true);
        $this->requestStackMock->method('getCurrentRequest')->willReturn(new Request());
        $this->randomHelperMock->method('generate')->willReturn('1234567890abcdefghij123');

        $service = $this->getDeviceTrackingService($contactWhoTurnedTrackingOff);
        $service->trackCurrentDevice($earlierDevice, true);
        $this->assertSame($earlierDevice, $service->getTrackedDevice());

        $service->trackCurrentDevice($device, true);

        $this->assertSame($device, $service->getTrackedDevice(), 'the earlier device is not taken for this contact');
        $this->assertNull($device->getTrackingId());
        $this->assertSame('1234567890abcdefghij123', $earlierDevice->getTrackingId(), 'the earlier device keeps its own tracking ID');
    }

    private function getDeviceTrackingService(?Lead $contactWhoTurnedTrackingOff = null): DeviceTrackingService
    {
        return new DeviceTrackingService(
            $this->cookieHelperMock,
            $this->entityManagerMock,
            $this->leadDeviceRepositoryMock,
            $this->randomHelperMock,
            $this->requestStackMock,
            $this->security,
            $this->createTrackingPreferenceHelper($contactWhoTurnedTrackingOff),
            $this->createStub(IpLookupHelper::class)
        );
    }
}
