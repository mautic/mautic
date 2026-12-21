<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Field\Dispatcher;

use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Exception\NoListenerException;
use Mautic\LeadBundle\Field\Dispatcher\FieldColumnBackgroundJobDispatcher;
use Mautic\LeadBundle\Field\Event\AddColumnBackgroundEvent;
use Mautic\LeadBundle\Field\Event\DeleteColumnBackgroundEvent;
use Mautic\LeadBundle\Field\Event\UpdateColumnBackgroundEvent;
use Mautic\LeadBundle\Field\Exception\AbortColumnCreateException;
use Mautic\LeadBundle\Field\Exception\AbortColumnUpdateException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class FieldColumnBackgroundJobDispatcherTest extends TestCase
{
    /**
     * @var MockObject&EventDispatcherInterface
     */
    private MockObject $dispatcher;

    protected function setUp(): void
    {
        $this->dispatcher = $this->createMock(EventDispatcherInterface::class);

        parent::setUp();
    }

    public function testNoListener(): void
    {
        $this->dispatcher->expects($this->once())->method('hasListeners')->willReturn(false);
        $this->dispatcher->expects($this->never())->method('dispatch');

        $fieldColumnBackgroundJobDispatcher = new FieldColumnBackgroundJobDispatcher($this->dispatcher);

        $this->expectException(NoListenerException::class);
        $this->expectExceptionMessageIsOrContains('There is no Listener for this event');

        $fieldColumnBackgroundJobDispatcher->dispatchPreAddColumnEvent(new LeadField());
    }

    public function testNoListenerUpdate(): void
    {
        $this->dispatcher->expects($this->once())->method('hasListeners')->willReturn(false);
        $this->dispatcher->expects($this->never())->method('dispatch');

        $fieldColumnBackgroundJobDispatcher = new FieldColumnBackgroundJobDispatcher($this->dispatcher);

        $this->expectException(NoListenerException::class);
        $this->expectExceptionMessageIsOrContains('There is no Listener for this event');

        $fieldColumnBackgroundJobDispatcher->dispatchPreUpdateColumnEvent(new LeadField());
    }

    public function testNoListenerDelete(): void
    {
        $this->dispatcher->expects($this->once())->method('hasListeners')->willReturn(false);
        $this->dispatcher->expects($this->never())->method('dispatch');

        $fieldColumnBackgroundJobDispatcher = new FieldColumnBackgroundJobDispatcher($this->dispatcher);

        $this->expectException(NoListenerException::class);
        $this->expectExceptionMessageIsOrContains('There is no Listener for this event');

        $fieldColumnBackgroundJobDispatcher->dispatchPreDeleteColumnEvent(new LeadField());
    }

    public function testNormalProcess(): void
    {
        $this->dispatcher->expects($this->once())->method('hasListeners')->willReturn(true);
        $this->dispatcher->expects($this->once())->method('dispatch')->with(
            $this->isInstanceOf(AddColumnBackgroundEvent::class),
        );

        $fieldColumnBackgroundJobDispatcher = new FieldColumnBackgroundJobDispatcher($this->dispatcher);
        $fieldColumnBackgroundJobDispatcher->dispatchPreAddColumnEvent(new LeadField());
    }

    public function testNormalProcessUpdate(): void
    {
        $this->dispatcher->expects($this->once())->method('hasListeners')->willReturn(true);
        $this->dispatcher->expects($this->once())->method('dispatch')->with(
            $this->isInstanceOf(UpdateColumnBackgroundEvent::class),
        );

        $fieldColumnBackgroundJobDispatcher = new FieldColumnBackgroundJobDispatcher($this->dispatcher);
        $fieldColumnBackgroundJobDispatcher->dispatchPreUpdateColumnEvent(new LeadField());
    }

    public function testNormalProcessDelete(): void
    {
        $this->dispatcher->expects($this->once())->method('hasListeners')->willReturn(true);
        $this->dispatcher->expects($this->once())->method('dispatch')->with(
            $this->isInstanceOf(DeleteColumnBackgroundEvent::class),
        );

        $fieldColumnBackgroundJobDispatcher = new FieldColumnBackgroundJobDispatcher($this->dispatcher);
        $fieldColumnBackgroundJobDispatcher->dispatchPreDeleteColumnEvent(new LeadField());
    }

    public function testStopPropagation(): void
    {
        $this->dispatcher->expects($this->once())->method('hasListeners')->willReturn(true);
        $this->dispatcher->expects($this->once())->method('dispatch')->with(
            $this->callback(function (AddColumnBackgroundEvent $event): true {
                $event->stopPropagation();

                return true;
            }),
        );

        $fieldColumnBackgroundJobDispatcher = new FieldColumnBackgroundJobDispatcher($this->dispatcher);

        $this->expectException(AbortColumnCreateException::class);
        $this->expectExceptionMessageIsOrContains('Column cannot be created now');

        $fieldColumnBackgroundJobDispatcher->dispatchPreAddColumnEvent(new LeadField());
    }

    public function testStopPropagationUpdate(): void
    {
        $this->dispatcher->expects($this->once())->method('hasListeners')->willReturn(true);
        $this->dispatcher->expects($this->once())->method('dispatch')->with(
            $this->callback(function (UpdateColumnBackgroundEvent $event): true {
                $event->stopPropagation();

                return true;
            }),
        );

        $fieldColumnBackgroundJobDispatcher = new FieldColumnBackgroundJobDispatcher($this->dispatcher);

        $this->expectException(AbortColumnUpdateException::class);
        $this->expectExceptionMessageIsOrContains('Column cannot be updated now');

        $fieldColumnBackgroundJobDispatcher->dispatchPreUpdateColumnEvent(new LeadField());
    }

    public function testStopPropagationDelete(): void
    {
        $this->dispatcher->expects($this->once())->method('hasListeners')->willReturn(true);
        $this->dispatcher->expects($this->once())->method('dispatch')->with(
            $this->callback(function (DeleteColumnBackgroundEvent $event): true {
                $event->stopPropagation();

                return true;
            }),
        );

        $fieldColumnBackgroundJobDispatcher = new FieldColumnBackgroundJobDispatcher($this->dispatcher);

        $this->expectException(AbortColumnUpdateException::class);
        $this->expectExceptionMessageIsOrContains('Column cannot be deleted now');

        $fieldColumnBackgroundJobDispatcher->dispatchPreDeleteColumnEvent(new LeadField());
    }
}
