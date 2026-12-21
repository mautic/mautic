<?php

declare(strict_types=1);

namespace Mautic\DashboardBundle\Tests\Event;

use Mautic\CacheBundle\Cache\CacheProviderTagAwareInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\DashboardBundle\Entity\Widget;
use Mautic\DashboardBundle\Event\GenerateWidgetDetailEvent;
use Mautic\DashboardBundle\Event\WidgetDetailEvent;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class WidgetDetailEventTest extends TestCase
{
    private WidgetDetailEvent $widgetDetailEvent;

    /**
     * @var MockObject&Translator
     */
    private MockObject $translator;

    private Widget $widget;

    protected function setUp(): void
    {
        parent::setUp();

        $this->translator            = $this->createMock(Translator::class);
        $this->widget                = new Widget();

        $this->widgetDetailEvent = new GenerateWidgetDetailEvent(
            $this->translator,
            $this->createStub(CorePermissions::class),
            $this->widget,
            $this->createStub(CacheProviderTagAwareInterface::class)
        );
    }

    public function testGetCacheKey(): void
    {
        $this->widget->setParams(['dateFrom' => '', 'dateTo' => '']);

        $this->translator->expects($this->once())
            ->method('getLocale')
            ->willReturn('en');
        $this->assertStringContainsString('dashboard.widget.', $this->widgetDetailEvent->getCacheKey());
    }

    public function testSetErrorMessageKeepsEventAndWidgetInSync(): void
    {
        $this->widgetDetailEvent->setErrorMessage('Missing permission');

        $this->assertSame('Missing permission', $this->widgetDetailEvent->getErrorMessage());
        $this->assertSame('Missing permission', $this->widget->getErrorMessage());
    }
}
