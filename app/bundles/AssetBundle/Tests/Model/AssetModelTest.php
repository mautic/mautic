<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests\Model;

use Doctrine\ORM\EntityManager;
use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Entity\AssetRepository;
use Mautic\AssetBundle\Entity\Download;
use Mautic\AssetBundle\Entity\DownloadRepository;
use Mautic\AssetBundle\Event\AssetLoadEvent;
use Mautic\AssetBundle\Model\AssetModel;
use Mautic\CacheBundle\Cache\CacheProvider;
use Mautic\CategoryBundle\Entity\CategoryRepository;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Event\EntityPostSave;
use Mautic\CoreBundle\Event\EntityPreSave;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\EmailBundle\Entity\EmailRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\LeadBundle\Tracker\Factory\DeviceDetectorFactory\DeviceDetectorFactory;
use Mautic\LeadBundle\Tracker\Service\DeviceCreatorService\DeviceCreatorService;
use Mautic\LeadBundle\Tracker\Service\DeviceTrackingService\DeviceTrackingServiceInterface;
use Mautic\PageBundle\Helper\AggregateAnalyticsHelper;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AllowMockObjectsWithoutExpectations]
final class AssetModelTest extends TestCase
{
    private AssetModel $assetModel;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CoreBundle\Helper\CoreParametersHelper
     */
    private MockObject $coreParametersHelper;

    private LeadModel&Stub $leadModel;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Symfony\Component\HttpFoundation\RequestStack
     */
    private MockObject $requestStack;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CoreBundle\Helper\IpLookupHelper
     */
    private MockObject $ipLookupHelper;

    private DeviceDetectorFactory $deviceDetectorFactory;

    private DeviceCreatorService $deviceCreatorService;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\LeadBundle\Tracker\Service\DeviceTrackingService\DeviceTrackingServiceInterface
     */
    private MockObject $deviceTrackingService;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\LeadBundle\Tracker\ContactTracker
     */
    private MockObject $contactTracker;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Doctrine\ORM\EntityManager
     */
    private MockObject $entityManager;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CoreBundle\Security\Permissions\CorePermissions
     */
    private MockObject $corePermissions;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Symfony\Component\EventDispatcher\EventDispatcherInterface
     */
    private MockObject $eventDispatcher;

    private Stub&UrlGeneratorInterface $urlGenerator;

    private Translator&Stub $translator;

    private UserHelper&Stub $userHelper;

    private LoggerInterface&Stub $logger;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\AssetBundle\Entity\AssetRepository
     */
    private MockObject $assetRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $this->coreParametersHelper->expects($this->atLeastOnce())
            ->method('get')
            ->willReturnMap([
                ['max_size', null, '2MB'],
                ['track_asset_downloads', true, true],
                ['aggregate_analytics', true, true],
            ]);
        $cacheProvider               = new CacheProvider($this->coreParametersHelper, $this->createStub(ContainerInterface::class));
        $this->leadModel             = $this->createStub(LeadModel::class);
        $this->requestStack          = $this->createMock(RequestStack::class);
        $this->ipLookupHelper        = $this->createMock(IpLookupHelper::class);
        $this->deviceDetectorFactory = new DeviceDetectorFactory($cacheProvider);
        $this->deviceCreatorService  = new DeviceCreatorService();
        $this->deviceTrackingService = $this->createMock(DeviceTrackingServiceInterface::class);
        $this->contactTracker        = $this->createMock(ContactTracker::class);
        $this->entityManager         = $this->createMock(EntityManager::class);
        $this->corePermissions       = $this->createMock(CorePermissions::class);
        $this->eventDispatcher       = $this->createMock(EventDispatcherInterface::class);
        $this->urlGenerator          = $this->createStub(UrlGeneratorInterface::class);
        $this->translator            = $this->createStub(Translator::class);
        $this->userHelper            = $this->createStub(UserHelper::class);
        $this->logger                = $this->createStub(LoggerInterface::class);
        $this->assetRepository       = $this->createMock(AssetRepository::class);

        $this->assetModel = new AssetModel(
            $this->leadModel,
            $this->requestStack,
            $this->ipLookupHelper,
            $this->deviceCreatorService,
            $this->deviceDetectorFactory,
            $this->deviceTrackingService,
            $this->contactTracker,
            $this->entityManager,
            $this->corePermissions,
            $this->eventDispatcher,
            $this->urlGenerator,
            $this->translator,
            $this->userHelper,
            $this->logger,
            $this->coreParametersHelper,
            $this->createStub(EmailRepository::class),
            $this->assetRepository,
            $this->createStub(DownloadRepository::class),
            $this->createStub(CategoryRepository::class),
        );
        $this->assetModel->autowireAssetModel(new AggregateAnalyticsHelper($this->coreParametersHelper));
    }

    public function testPostSaveEventKeepsChangesReadInPreSaveEvent(): void
    {
        $asset = new Asset();
        $asset->setTitle('New title');

        $postSaveChanges = null;
        $this->eventDispatcher->method('hasListeners')->willReturn(true);
        $this->eventDispatcher->expects($this->exactly(2))
            ->method('dispatch')
            ->willReturnCallback(static function (object $event) use (&$postSaveChanges): object {
                if ($event instanceof EntityPreSave) {
                    $event->getChanges();
                }

                if ($event instanceof EntityPostSave) {
                    $postSaveChanges = $event->getChanges();
                }

                return $event;
            });

        $this->assetModel->saveEntity($asset);

        $this->assertIsArray($postSaveChanges);
        $this->assertSame([null, 'New title'], $postSaveChanges['title']);
    }

    /**
     * Test that TrackDownload works only with a request.
     */
    public function testTrackDownloadRequest(): void
    {
        $asset = new Asset();

        $this->corePermissions->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $this->requestStack->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn(null);

        $this->entityManager->expects($this->never())
            ->method('persist');

        $this->entityManager->expects($this->never())
            ->method('flush');

        $this->entityManager->expects($this->never())
            ->method('detach');

        $this->assetModel->trackDownload($asset);
    }

    /**
     * Test that TrackDownload works successfully.
     */
    public function testTrackDownload(): void
    {
        $asset = new Asset();
        ReflectionHelper::setEntityId($asset, 1);

        $lead  = new Lead();

        $this->corePermissions->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $this->ipLookupHelper->method('isRequestTrackable')->willReturn(true);

        $request = new Request([
            'utm_campaign' => 'test_utm_campaign',
            'utm_content'  => 'test_utm_content',
            'utm_medium'   => 'test_utm_medium',
            'utm_source'   => 'test_utm_source',
            'utm_term'     => 'test_utm_term',
        ]);

        $request->server->set('HTTP_REFERER', 'http://localhost');

        $this->requestStack->expects($this->once())
            ->method('getCurrentRequest')
            ->willReturn($request);

        $this->deviceTrackingService->expects($this->once())
            ->method('isTracked')
            ->willReturn(false);

        $this->contactTracker->expects($this->once())
            ->method('getContact')
            ->willReturn($lead);

        $trackedDevice = new LeadDevice();
        $trackedDevice->setTrackingId('test-tracking-id');
        $this->deviceTrackingService->expects($this->once())
            ->method('getTrackedDevice')
            ->willReturn($trackedDevice);

        $this->assetRepository->expects($this->once())
            ->method('upDownloadCount')
            ->with(
                $asset->getId(),
                1,
                true,
            );

        $ipAddress = new IpAddress('127.0.0.1');

        $this->ipLookupHelper->expects($this->exactly(2))
            ->method('getIpAddress')
            ->willReturn($ipAddress);

        $this->eventDispatcher->expects($this->once())
            ->method('hasListeners')
            ->with(AssetLoadEvent::class)
            ->willReturn(false);

        /** @var ?Download $download */
        $download = null;

        $this->entityManager->expects($this->once())
            ->method('persist')
            ->willReturnCallback(function (object $downloadPersist) use (&$download): void {
                $download = $downloadPersist;
                $this->assertInstanceOf(Download::class, $download);
            });

        $this->entityManager->expects($this->once())
            ->method('flush');

        $this->entityManager->expects($this->once())
            ->method('detach')
            ->willReturnCallback(function (object $downloadDetach) use (&$download): void {
                $this->assertSame($downloadDetach, $download);
            });

        $this->assetModel->trackDownload($asset);

        $this->assertSame('test_utm_campaign', $download->getUtmCampaign());
        $this->assertSame('test_utm_content', $download->getUtmContent());
        $this->assertSame('test_utm_medium', $download->getUtmMedium());
        $this->assertSame('test_utm_source', $download->getUtmSource());
        $this->assertSame('test_utm_term', $download->getUtmTerm());
        $this->assertEquals('200', $download->getCode());
        $this->assertEquals($ipAddress, $download->getIpAddress());
        $this->assertEquals($lead, $download->getLead());
        $this->assertEquals($asset, $download->getAsset());
        $this->assertEquals('http://localhost', $download->getReferer());
    }

    public function testDownloadWithoutATrackingIdIsCountedButNotAsUnique(): void
    {
        $asset = new Asset();
        ReflectionHelper::setEntityId($asset, 1);

        $this->corePermissions->method('isAnonymous')->willReturn(true);
        $this->ipLookupHelper->method('isRequestTrackable')->willReturn(true);
        $this->contactTracker->method('getContact')->willReturn(null);
        $this->deviceTrackingService->method('getTrackedDevice')->willReturn(null);

        // Without an identifier Mautic can't tell whether the visitor downloaded the asset before
        $this->assetRepository->expects($this->once())
            ->method('upDownloadCount')
            ->with($asset->getId(), 1, false);
        $this->entityManager->expects($this->never())->method('persist');

        $this->assetModel->trackDownload($asset, new Request());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function failedDownloadProvider(): iterable
    {
        yield 'tracked visitor' => [true];
        yield 'visitor with a privacy signal' => [false];
    }

    #[DataProvider('failedDownloadProvider')]
    public function testDeniedOrMissingFileIsNotCountedAsADownload(bool $trackable): void
    {
        $asset = new Asset();

        $this->corePermissions->method('isAnonymous')->willReturn(true);
        $this->ipLookupHelper->method('isRequestTrackable')->willReturn($trackable);
        $this->ipLookupHelper->method('isRequestCountable')->willReturn(true);
        $this->ipLookupHelper->method('getIpAddress')->willReturn(new IpAddress('203.0.113.30'));
        $this->contactTracker->method('getContact')->willReturn(new Lead());
        $trackedDevice = $this->createStub(LeadDevice::class);
        $trackedDevice->method('getTrackingId')->willReturn('failed-download-device');
        $this->deviceTrackingService->method('getTrackedDevice')->willReturn($trackedDevice);

        $this->assetRepository->expects($this->never())->method('upDownloadCount');

        $this->assetModel->trackDownload($asset, new Request(), 401);
        $this->assetModel->trackDownload($asset, new Request(), 404);
    }

    #[DataProvider('getEntityBySlugsProvider')]
    public function testGetEntityBySlugs(
        string $slug,
        bool $expectsLookup,
        bool $shouldResolve,
        ?string $alias,
    ): void {
        $asset = null;

        if ($expectsLookup) {
            $asset = new Asset();
            $asset->setAlias($alias);
        }

        $model = $this->getMockBuilder(AssetModel::class)
            ->setConstructorArgs([
                $this->leadModel,
                $this->requestStack,
                $this->ipLookupHelper,
                $this->deviceCreatorService,
                $this->deviceDetectorFactory,
                $this->deviceTrackingService,
                $this->contactTracker,
                $this->entityManager,
                $this->corePermissions,
                $this->eventDispatcher,
                $this->urlGenerator,
                $this->translator,
                $this->userHelper,
                $this->logger,
                $this->coreParametersHelper,
                $this->createStub(EmailRepository::class),
                $this->createStub(AssetRepository::class),
                $this->createStub(DownloadRepository::class),
                $this->createStub(CategoryRepository::class),
            ])
            ->onlyMethods(['getEntity'])
            ->getMock();

        if ($expectsLookup) {
            $model->expects($this->once())
                ->method('getEntity')
                ->willReturn($asset);
        } else {
            $model->expects($this->never())
                ->method('getEntity');
        }

        $result = $model->getEntityBySlugs($slug);

        if ($shouldResolve) {
            $this->assertSame($asset, $result);
        } else {
            $this->assertNotInstanceOf(Asset::class, $result);
        }
    }

    /**
     * @return iterable<string, array{string, bool, bool, ?string}>
     */
    public static function getEntityBySlugsProvider(): iterable
    {
        yield 'id with alias' => [
            '123:alias',
            true,
            true,
            'alias',
        ];

        yield 'id with wrong alias (BC)' => [
            '123:wrong-alias',
            true,
            true,
            'real-alias',
        ];

        yield 'id with trailing colon' => [
            '123:',
            true,
            true,
            'alias',
        ];

        yield 'id with trailing colon but alias is null' => [
            '123:',
            true,
            false,
            null,
        ];

        yield 'bare id' => [
            '123',
            false,
            false,
            null,
        ];

        yield 'non-numeric id' => [
            'abc:alias',
            false,
            false,
            null,
        ];

        yield 'empty id' => [
            ':alias',
            false,
            false,
            null,
        ];

        yield 'id with empty alias (BC)' => [
            '123:',
            true,
            true,
            '',
        ];
    }
}
