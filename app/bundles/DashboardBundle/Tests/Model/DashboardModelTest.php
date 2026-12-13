<?php

declare(strict_types=1);

namespace Mautic\DashboardBundle\Tests\Model;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CacheBundle\Cache\CacheProviderTagAwareInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\Filesystem;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\DashboardBundle\Entity\Widget;
use Mautic\DashboardBundle\Entity\WidgetRepository;
use Mautic\DashboardBundle\Event\GenerateWidgetDetailEvent;
use Mautic\DashboardBundle\Factory\WidgetDetailEventFactory;
use Mautic\DashboardBundle\Model\DashboardModel;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AllowMockObjectsWithoutExpectations]
final class DashboardModelTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CoreBundle\Helper\CoreParametersHelper
     */
    private MockObject $coreParametersHelper;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Symfony\Component\HttpFoundation\Session\Session
     */
    private MockObject $session;

    private DashboardModel $model;

    protected function setUp(): void
    {
        $this->coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $this->session              = $this->createMock(Session::class);
        $requestStack               = $this->createMock(RequestStack::class);
        $requestStack->method('getSession')
            ->willReturn($this->session);

        $this->model = new DashboardModel(
            $this->coreParametersHelper,
            $this->createStub(PathsHelper::class),
            $this->createStub(WidgetDetailEventFactory::class),
            $this->createStub(Filesystem::class),
            $requestStack,
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(CorePermissions::class),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(Translator::class),
            $this->createStub(UserHelper::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(CacheProviderTagAwareInterface::class),
            $this->createStub(WidgetRepository::class), // $widgetRepository
        );
    }

    public function testGetDefaultFilterFromSession(): void
    {
        $dateFromStr = '-1 month';
        $dateFrom    = new \DateTime($dateFromStr);
        $dateTo      = new \DateTime('23:59:59'); // till end of the 'to' date selected

        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('default_daterange_filter', $dateFromStr)
            ->willReturn($dateFromStr);

        $this->session->expects($this->exactly(2))
            ->method('get')
            ->willReturnOnConsecutiveCalls(
                $dateFrom->format(\DateTimeInterface::ATOM),
                $dateTo->format(\DateTimeInterface::ATOM)
            );

        $filter = $this->model->getDefaultFilter();

        $this->assertSame($dateFrom->format(\DateTimeInterface::ATOM), $filter['dateFrom']->format(\DateTimeInterface::ATOM));

        $this->assertSame($dateTo->format(\DateTimeInterface::ATOM), $filter['dateTo']->format(\DateTimeInterface::ATOM));
    }

    public function testPopulateWidgetContentCatchesExceptionAndSetsGenericErrorMessage(): void
    {
        $widget    = new Widget();
        $exception = new \RuntimeException('DB connection failed — secret host: db.internal');
        $event     = $this->createStub(GenerateWidgetDetailEvent::class);

        $widgetEventFactory = $this->createMock(WidgetDetailEventFactory::class);
        $widgetEventFactory->method('createGenerate')->willReturn($event);

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->willThrowException($exception);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                self::stringContains('failed to load'),
                self::callback(fn (array $ctx): bool => $exception === $ctx['exception'])
            );

        $this->coreParametersHelper->method('get')->willReturn(null);

        $requestStack = $this->createMock(RequestStack::class);
        $requestStack->method('getSession')->willReturn($this->session);

        $model = new DashboardModel(
            $this->coreParametersHelper,
            $this->createStub(PathsHelper::class),
            $widgetEventFactory,
            $this->createStub(Filesystem::class),
            $requestStack,
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(CorePermissions::class),
            $dispatcher,
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(Translator::class),
            $this->createStub(UserHelper::class),
            $logger,
            $this->createStub(CacheProviderTagAwareInterface::class),
            $this->createStub(WidgetRepository::class), // $widgetRepository
        );

        // Pass timezone to skip userHelper->getUser()->getTimezone()
        $model->populateWidgetContent($widget, ['timezone' => 'UTC']);

        $this->assertSame('mautic.dashboard.widget.load.failed', $widget->getErrorMessage());
    }
}
