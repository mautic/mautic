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
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Rule\AnyInvokedCount;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

#[AllowMockObjectsWithoutExpectations]
final class DeviceTrackingServiceTest extends TestCase
{
    use ContactTrackingPreferenceHelperTrait;

    /**
     * @var MockObject&CookieHelper
     */
    private MockObject $cookieHelperMock;

    /**
     * @var MockObject&EntityManagerInterface
     */
    private MockObject $entityManagerMock;

    /**
     * @var MockObject&RandomHelperInterface
     */
    private MockObject $randomHelperMock;

    /**
     * @var MockObject&LeadDeviceRepository
     */
    private MockObject $leadDeviceRepositoryMock;

    /**
     * @var MockObject&RequestStack
     */
    private MockObject $requestStackMock;

    /**
     * @var MockObject&CorePermissions
     */
    private MockObject $security;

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
        $leadDeviceMock = new LeadDevice();
        $leadDeviceMock->setLead(new Lead());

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
        $leadDeviceMock = new LeadDevice();
        $leadDeviceMock->setLead(new Lead());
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
        $requestMock    = new Request(['mautic_device_id' => $trackingId]);
        $leadDeviceMock = new LeadDevice();
        $leadDeviceMock->setLead(new Lead());

        $this->requestStackMock->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($requestMock);

        $this->cookieHelperMock->expects($this->once())
            ->method('getCookie')
            ->with('mautic_device_id', null)
            ->willReturn(null);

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
        $requestMock = new Request();

        $this->requestStackMock->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($requestMock);

        $this->cookieHelperMock->expects($this->once())
            ->method('getCookie')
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
        $leadDeviceMock        = new LeadDevice();
        $trackingId            = 'randomTrackingId';
        $trackedLeadDeviceMock = new LeadDevice();
        $trackedLeadDeviceMock->setLead(new Lead());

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
        $leadDeviceMock           = new LeadDevice();
        $leadDeviceMock->setLead(new Lead());
        $trackedLeadDeviceMock    = new LeadDevice();
        $trackedLeadDeviceMock->setLead(new Lead());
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
        $matcher = new AnyInvokedCount();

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

        $matcher = new AnyInvokedCount();

        $this->cookieHelperMock->expects($matcher)->method('setCookie')
            ->willReturnCallback(function (...$parameters) use ($matcher, $uniqueTrackingIdentifier): void {
                if (1 === $matcher->numberOfInvocations()) {
                    $this->assertSame('mautic_device_id', $parameters[0]);
                    $this->assertSame($uniqueTrackingIdentifier, $parameters[1]);
                    $this->assertSame(31_536_000, $parameters[2]);
                }
            });

        $deviceTrackingService = $this->getDeviceTrackingService();
        $deviceTrackingService->trackCurrentDevice($leadDeviceMock, true);

        $this->assertSame($uniqueTrackingIdentifier, $leadDeviceMock->getTrackingId());
    }

    /**
     * Test tracking device without already tracked current device.
     */
    public function testTrackCurrentDeviceNotTrackedYet(): void
    {
        $leadDeviceMock           = new LeadDevice();
        $leadDeviceMock->setLead(new Lead());
        $uniqueTrackingIdentifier = '1234567890abcdefghij123';
        $requestMock              = new Request();

        $this->requestStackMock->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($requestMock);

        $this->cookieHelperMock->expects($this->once())
            ->method('getCookie')
            ->with('mautic_device_id', null)
            ->willReturn(null);

        $this->randomHelperMock->expects($this->once())
            ->method('generate')
            ->with(23)
            ->willReturn($uniqueTrackingIdentifier);

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $matcher = new AnyInvokedCount();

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

        $deviceTrackingService = $this->getDeviceTrackingService();
        $deviceTrackingService->trackCurrentDevice($leadDeviceMock, false);

        $this->assertSame($uniqueTrackingIdentifier, $leadDeviceMock->getTrackingId());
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
