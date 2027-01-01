<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Controller;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\CoreBundle\Exception\InvalidDecodedStringException;
use Mautic\CoreBundle\Factory\ModelFactory;
use Mautic\CoreBundle\Helper\AppVersion;
use Mautic\CoreBundle\Helper\AssetGenerationHelper;
use Mautic\CoreBundle\Helper\BundleHelper;
use Mautic\CoreBundle\Helper\ClickthroughHelper;
use Mautic\CoreBundle\Helper\CookieHelper;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Service\FlashBag;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\CoreBundle\Twig\Helper\AnalyticsHelper;
use Mautic\CoreBundle\Twig\Helper\AssetsHelper;
use Mautic\InstallBundle\Install\InstallService;
use Mautic\IntegrationsBundle\Helper\BuilderIntegrationsHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Helper\ContactRequestHelper;
use Mautic\LeadBundle\Tests\Helper\ContactTrackingPreferenceHelperTrait;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\LeadBundle\Tracker\Service\DeviceTrackingService\DeviceTrackingServiceInterface;
use Mautic\PageBundle\Controller\PublicController;
use Mautic\PageBundle\Entity\Page;
use Mautic\PageBundle\Entity\Redirect;
use Mautic\PageBundle\Entity\VideoHitRepository;
use Mautic\PageBundle\Event\TrackingEvent;
use Mautic\PageBundle\Helper\TrackingHelper;
use Mautic\PageBundle\Model\PageModel;
use Mautic\PageBundle\Model\RedirectModel;
use Mautic\PageBundle\Model\Tracking404Model;
use Mautic\PageBundle\Model\VideoModel;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Asset\Packages;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

#[AllowMockObjectsWithoutExpectations]
final class PublicControllerTest extends TestCase
{
    use ContactTrackingPreferenceHelperTrait;

    private MockObject&Container $internalContainer;

    private Stub&LoggerInterface $logger;

    /**
     * @var ModelFactory<object>&Stub
     */
    private Stub&ModelFactory $modelFactory;

    private MockObject&RedirectModel $redirectModel;

    private Redirect $redirect;

    private Request $request;

    private MockObject&IpLookupHelper $ipLookupHelper;

    private MockObject&PageModel $pageModel;

    private MockObject&ContactRequestHelper $contactRequestHelper;

    private MockObject&RouterInterface $router;

    protected function setUp(): void
    {
        $this->request              = new Request();
        $this->internalContainer    = $this->createMock(Container::class);
        $this->logger               = $this->createStub(LoggerInterface::class);
        $this->modelFactory         = $this->createStub(ModelFactory::class);
        $this->redirectModel        = $this->createMock(RedirectModel::class);
        $this->redirect             = new Redirect();
        $this->ipLookupHelper       = $this->createMock(IpLookupHelper::class);
        $this->pageModel            = $this->createMock(PageModel::class);
        $this->contactRequestHelper = $this->createMock(ContactRequestHelper::class);
        $this->router               = $this->createMock(RouterInterface::class);

        parent::setUp();
    }

    /**
     * Test that the appropriate variant is displayed based on hit counts and variant weights.
     */
    public function testVariantPageWeightsAreAppropriate(): void
    {
        // Each of these should return the one with the greatest weight deficit based on
        // A = 50%
        // B = 25%
        // C = 25%

        // A = 0/50; B = 0/25; C = 0/25
        $this->assertSame('pageA', $this->getVariantContent(0, 0, 0));

        // A = 100/50; B = 0/25; C = 0/25
        $this->assertSame('pageB', $this->getVariantContent(1, 0, 0));

        // A = 50/50; B = 50/25; C = 0/25;
        $this->assertSame('pageC', $this->getVariantContent(1, 1, 0));

        // A = 33/50; B = 33/25; C = 33/25;
        $this->assertSame('pageA', $this->getVariantContent(1, 1, 1));

        // A = 66/50; B = 33/25; C = 0/25
        $this->assertSame('pageC', $this->getVariantContent(2, 1, 0));

        // A = 50/50; B = 25/25; C = 25/25
        $this->assertSame('pageA', $this->getVariantContent(2, 1, 1));

        // A = 33/50; B = 66/50; C = 0/25
        $this->assertSame('pageC', $this->getVariantContent(1, 2, 0));

        // A = 25/50; B = 50/50; C = 25/25
        $this->assertSame('pageA', $this->getVariantContent(1, 2, 1));

        // A = 55/50; B = 18/25; C = 27/25
        $this->assertSame('pageB', $this->getVariantContent(6, 2, 3));

        // A = 50/50; B = 25/25; C = 25/25
        $this->assertSame('pageA', $this->getVariantContent(6, 3, 3));
    }

    private function getVariantContent(int $aCount, int $bCount, int $cCount): string
    {
        $pageEntityA = new Page();
        ReflectionHelper::setEntityId($pageEntityA, 1);
        $pageEntityA->setVariantHits($aCount);
        $pageEntityA->setCustomHtml('pageA');

        $pageEntityB = new Page();
        ReflectionHelper::setEntityId($pageEntityB, 2);
        $pageEntityB->setVariantParent($pageEntityA);
        $pageEntityB->setVariantHits($bCount);
        $pageEntityB->setCustomHtml('pageB');
        $pageEntityB->setVariantSettings(['weight' => '25']);

        $pageEntityC = new Page();
        ReflectionHelper::setEntityId($pageEntityC, 3);
        $pageEntityC->setVariantParent($pageEntityA);
        $pageEntityC->setVariantHits($cCount);
        $pageEntityC->setCustomHtml('pageC');
        $pageEntityC->setVariantSettings(['weight' => '25']);

        $variantChildren = new \ReflectionProperty($pageEntityA, 'variantChildren');
        $variantChildren->setValue($pageEntityA, new ArrayCollection([2 => $pageEntityB, 3 => $pageEntityC]));

        $pathsHelper = $this->createStub(PathsHelper::class);
        $assetHelper = new AssetsHelper(
            $this->createStub(Packages::class),
            $pathsHelper,
            new AssetGenerationHelper(
                $this->createStub(BundleHelper::class),
                $pathsHelper,
                $this->createStub(CoreParametersHelper::class),
                $this->createStub(AppVersion::class),
            ),
            $this->createStub(BuilderIntegrationsHelper::class),
            $this->createStub(InstallService::class),
            '',
        );

        $mauticSecurity = $this->createMock(CorePermissions::class);
        $mauticSecurity->method('hasEntityAccess')
            ->willReturn(false);

        $analyticsHelper = new AnalyticsHelper($this->createStub(CoreParametersHelper::class));

        $pageModel = $this->createMock(PageModel::class);
        $pageModel->method('getHitQuery')
            ->willReturn([]);
        $pageModel->method('getEntityBySlugs')
            ->willReturn($pageEntityA);
        $pageModel->method('hitPage')
            ->willReturn(true);

        $this->contactRequestHelper->method('getContactFromQuery')
            ->willReturn(new Lead());

        $this->request->attributes->set('ignore_mismatch', true);

        $controller = new PublicController(
            $this->createStub(ManagerRegistry::class),
            $this->modelFactory,
            $this->createStub(UserHelper::class),
            $this->createStub(CoreParametersHelper::class),
            new EventDispatcher(),
            $this->createStub(Translator::class),
            $this->createStub(FlashBag::class),
            new RequestStack([$this->request]),
            $mauticSecurity
        );
        $controller->setContainer($this->internalContainer);

        $response = $controller->indexAction(
            $this->request,
            $this->contactRequestHelper,
            $this->createStub(CookieHelper::class),
            $analyticsHelper,
            $assetHelper,
            $this->createStub(Tracking404Model::class),
            $this->router,
            $this->createStub(DeviceTrackingServiceInterface::class),
            $pageModel,
            '/page/a',
        );

        return $response->getContent();
    }

    public function testThatInvalidClickTroughGetsProcessed(): void
    {
        $redirectId  = 'someRedirectId';
        $clickTrough = 'someClickTroughValue';
        $redirectUrl = 'https://someurl.test/';

        $this->redirectModel->expects($this->once())
            ->method('getRedirectById')
            ->with($redirectId)
            ->willReturn($this->redirect);

        $this->redirect->setIsPublished(true);
        $this->redirect->setUrl($redirectUrl);

        $this->ipLookupHelper->expects($this->once())
            ->method('isRequestTrackable')
            ->willReturn(true);

        $getContactFromRequestCallback = function ($queryFields) use ($clickTrough): null {
            if (empty($queryFields)) {
                return null;
            }

            throw new InvalidDecodedStringException($clickTrough);
        };

        $this->contactRequestHelper->expects($this->exactly(2))
            ->method('getContactFromQuery')
            ->willReturnCallback($getContactFromRequestCallback);

        $this->router->expects($this->once())
            ->method('generate')
            ->willReturn('/asset/');

        $this->internalContainer
            ->expects($this->once())
            ->method('get')
            ->willReturnMap([
                ['router', Container::EXCEPTION_ON_INVALID_REFERENCE, $this->router],
            ]);

        $this->request->query->set('ct', $clickTrough);

        $controller = new PublicController(
            $this->createStub(ManagerRegistry::class),
            $this->modelFactory,
            $this->createStub(UserHelper::class),
            $this->createConfiguredStub(CoreParametersHelper::class, ['get' => true]),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(Translator::class),
            $this->createStub(FlashBag::class),
            new RequestStack(),
            $this->createStub(CorePermissions::class)
        );
        $controller->setContainer($this->internalContainer);

        $response = $controller->redirectAction(
            $this->request,
            $this->contactRequestHelper,
            $this->ipLookupHelper,
            $this->logger,
            $this->redirectModel,
            $this->pageModel,
            $this->createTrackingPreferenceHelper(),
            $redirectId
        );

        $this->assertSame('https://someurl.test/', $response->getTargetUrl());
    }

    #[DataProvider('provideRedirectUrls')]
    public function testAssetRedirectUrlWithClickThrough(string $redirectUrl, string $targetUrl): void
    {
        $redirectId   = 'dummy_redirect_id';
        $clickThrough = 'dummy_click_through';

        $this->redirectModel->expects($this->once())
            ->method('getRedirectById')
            ->with($redirectId)
            ->willReturn($this->redirect);

        $this->redirect->setIsPublished(true);
        $this->redirect->setUrl($redirectUrl);

        $this->ipLookupHelper->expects($this->once())
            ->method('isRequestTrackable')
            ->willReturn(true);

        $getContactFromRequestCallback = function ($queryFields) use ($clickThrough): null {
            if (empty($queryFields)) {
                return null;
            }

            throw new InvalidDecodedStringException($clickThrough);
        };

        $this->contactRequestHelper->expects($this->exactly(2))
            ->method('getContactFromQuery')
            ->willReturnCallback($getContactFromRequestCallback);

        $this->router->expects($this->once())
            ->method('generate')
            ->with('mautic_asset_download')
            ->willReturn('/asset');

        $this->internalContainer
            ->expects($this->once())
            ->method('get')
            ->willReturnMap([
                ['router', Container::EXCEPTION_ON_INVALID_REFERENCE, $this->router],
            ]);

        $this->request->query->set('ct', $clickThrough);

        $controller = new PublicController(
            $this->createStub(ManagerRegistry::class),
            $this->modelFactory,
            $this->createStub(UserHelper::class),
            $this->createConfiguredStub(CoreParametersHelper::class, ['get' => true]),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(Translator::class),
            $this->createStub(FlashBag::class),
            new RequestStack(),
            $this->createStub(CorePermissions::class)
        );
        $controller->setContainer($this->internalContainer);

        $response = $controller->redirectAction(
            $this->request,
            $this->contactRequestHelper,
            $this->ipLookupHelper,
            $this->logger,
            $this->redirectModel,
            $this->pageModel,
            $this->createTrackingPreferenceHelper(),
            $redirectId
        );
        $this->assertSame($targetUrl, $response->getTargetUrl());
        $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testRedirectStillWorksWhenCountingAnUntrackedClickFails(): void
    {
        $redirectId = 'dummy_redirect_id';

        $this->redirectModel->method('getRedirectById')->willReturn($this->redirect);
        $this->redirect->setIsPublished(true);
        $this->redirect->setUrl('https://someurl.test/');
        $this->ipLookupHelper->method('isRequestTrackable')->willReturn(false);
        $this->router->method('generate')->willReturn('/asset');
        $this->internalContainer->expects($this->atLeast(1))->method('get')->willReturnMap([
            ['router', Container::EXCEPTION_ON_INVALID_REFERENCE, $this->router],
        ]);

        $this->pageModel->expects($this->once())
            ->method('countUntrackedClick')
            ->willThrowException(new DeadlockException($this->createStub(DriverExceptionInterface::class), null));

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $this->request->query->set('ct', ClickthroughHelper::encodeArrayForUrl(['source' => ['email', 5], 'lead' => 1]));

        $controller = new PublicController(
            $this->createStub(ManagerRegistry::class),
            $this->modelFactory,
            $this->createStub(UserHelper::class),
            $this->createStub(CoreParametersHelper::class),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(Translator::class),
            $this->createStub(FlashBag::class),
            new RequestStack(),
            $this->createStub(CorePermissions::class)
        );
        $controller->setContainer($this->internalContainer);

        $response = $controller->redirectAction(
            $this->request,
            $this->contactRequestHelper,
            $this->ipLookupHelper,
            $logger,
            $this->redirectModel,
            $this->pageModel,
            $this->createTrackingPreferenceHelper(),
            $redirectId
        );

        $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('https://someurl.test/', $response->getTargetUrl());
    }

    public static function provideRedirectUrls(): \Generator
    {
        yield 'No query parameters' => [
            'redirectUrl' => 'https://some.test.url/asset/1:examplefilejpg',
            'targetUrl'   => 'https://some.test.url/asset/1:examplefilejpg?ct=dummy_click_through',
        ];

        yield 'With query parameter' => [
            'redirectUrl' => 'https://some.test.url/asset/1:examplefilejpg?param=value',
            'targetUrl'   => 'https://some.test.url/asset/1:examplefilejpg?param=value&ct=dummy_click_through',
        ];

        yield 'With click-through parameter' => [
            'redirectUrl' => 'https://some.test.url/asset/1:examplefilejpg?ct=parameter',
            'targetUrl'   => 'https://some.test.url/asset/1:examplefilejpg?ct=dummy_click_through',
        ];
    }

    public function testMtcTrackingEvent(): void
    {
        $request = new Request(['foo' => 'bar']);
        $contact = new Lead();
        $contact->setEmail('foo@bar.com');

        $mtcSessionEventArray = ['mtc' => 'foobar'];

        $event           = new TrackingEvent($contact, $request, $mtcSessionEventArray);
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->with($event)
            ->willReturnCallback(
                function (TrackingEvent $event): TrackingEvent {
                    $contact  = $event->getContact()->getEmail();
                    $request  = $event->getRequest();
                    $response = $event->getResponse();

                    $response->set('tracking', $contact);
                    $response->set('foo', $request->attributes->all()['foo'] ?? $request->query->all()['foo'] ?? $request->request->all()['foo'] ?? null);

                    return $event;
                }
            );

        $security = $this->createMock(CorePermissions::class);
        $security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $deviceTrackingService = $this->createStub(DeviceTrackingServiceInterface::class);

        $trackingHelper = $this->createMock(TrackingHelper::class);
        $trackingHelper->expects($this->once())
            ->method('getCacheItem')
            ->willReturn($mtcSessionEventArray);

        $contactTracker = $this->createMock(ContactTracker::class);
        $contactTracker->method('getContact')
            ->willReturn($contact);

        $publicController = new PublicController(
            $this->createStub(ManagerRegistry::class),
            $this->modelFactory,
            $this->createStub(UserHelper::class),
            $this->createStub(CoreParametersHelper::class),
            $eventDispatcher,
            $this->createStub(Translator::class),
            $this->createStub(FlashBag::class),
            new RequestStack(),
            $security
        );

        $this->ipLookupHelper->method('isRequestTrackable')->willReturn(true);

        $response = $publicController->trackingAction(
            $request,
            $deviceTrackingService,
            $trackingHelper,
            $contactTracker,
            $this->pageModel,
            $this->ipLookupHelper,
            $this->createTrackingPreferenceHelper()
        );

        $json = json_decode($response->getContent(), true);

        $this->assertEquals(
            [
                'mtc'      => 'foobar',
                'tracking' => 'foo@bar.com',
                'foo'      => 'bar',
            ],
            $json['events']
        );
    }

    public function testTrackingActionWithInvalidCt(): void
    {
        $this->pageModel->expects($this->once())->method('hitPage')->willReturnCallback(
            function (): never {
                throw new InvalidDecodedStringException();
            }
        );

        $security = $this->createMock(CorePermissions::class);
        $security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $publicController = new PublicController(
            $this->createStub(ManagerRegistry::class),
            $this->modelFactory,
            $this->createStub(UserHelper::class),
            $this->createStub(CoreParametersHelper::class),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(Translator::class),
            $this->createStub(FlashBag::class),
            new RequestStack(),
            $security
        );

        $response = $publicController->trackingAction(
            $this->request,
            $this->createStub(DeviceTrackingServiceInterface::class),
            $this->createStub(TrackingHelper::class),
            $this->createStub(ContactTracker::class),
            $this->pageModel,
            $this->ipLookupHelper,
            $this->createTrackingPreferenceHelper()
        );
        $this->assertEquals(
            ['success' => 0],
            json_decode($response->getContent(), true)
        );
    }

    public function testTrackingActionWithoutContact(): void
    {
        $security = $this->createMock(CorePermissions::class);
        $security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->never())
            ->method('dispatch');

        $deviceTrackingService = $this->createMock(DeviceTrackingServiceInterface::class);
        $deviceTrackingService->expects($this->never())
            ->method('getTrackedDevice');

        $trackingHelper = $this->createMock(TrackingHelper::class);
        $trackingHelper->expects($this->never())
            ->method('getCacheItem');

        $contactTracker = $this->createMock(ContactTracker::class);
        $contactTracker->expects($this->once())
            ->method('getContact')
            ->willReturn(null);

        $this->ipLookupHelper->expects($this->once())
            ->method('isRequestTrackable')
            ->willReturn(true);

        $publicController = new PublicController(
            $this->createStub(ManagerRegistry::class),
            $this->modelFactory,
            $this->createStub(UserHelper::class),
            $this->createStub(CoreParametersHelper::class),
            $eventDispatcher,
            $this->createStub(Translator::class),
            $this->createStub(FlashBag::class),
            new RequestStack(),
            $security
        );

        $response = $publicController->trackingAction(
            $this->request,
            $deviceTrackingService,
            $trackingHelper,
            $contactTracker,
            $this->pageModel,
            $this->ipLookupHelper,
            $this->createTrackingPreferenceHelper()
        );

        $this->assertSame(
            ['success' => 0],
            json_decode($response->getContent(), true)
        );
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('malformedVideoHitProvider')]
    public function testVideoHitWithMalformedInputReturnsJsonFailure(array $parameters): void
    {
        $videoModel = new \ReflectionClass(VideoModel::class)->newInstanceWithoutConstructor();
        $videoModel->autowireVideoModel(
            $this->ipLookupHelper,
            $this->createStub(ContactTracker::class),
            $this->createStub(VideoHitRepository::class),
        );

        $security = $this->createStub(CorePermissions::class);
        new \ReflectionProperty(VideoModel::class, 'security')->setValue($videoModel, $security);

        $publicController = new PublicController(
            $this->createStub(ManagerRegistry::class),
            $this->modelFactory,
            $this->createStub(UserHelper::class),
            $this->createStub(CoreParametersHelper::class),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(Translator::class),
            $this->createStub(FlashBag::class),
            new RequestStack(),
            $security
        );

        // the malformed value has to be rejected before the hit is processed any further
        $this->ipLookupHelper->expects($this->never())->method('getIpAddress');

        $request = new Request($parameters);
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        $response = $publicController->hitVideoAction($request, $videoModel);

        $this->assertSame('{"success":false}', $response->getContent());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedVideoHitProvider(): iterable
    {
        yield 'array url' => [['guid' => 'abc', 'url' => ['x']]];
        yield 'array total_watched' => [['guid' => 'abc', 'total_watched' => ['1']]];
    }
}
