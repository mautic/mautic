<?php

declare(strict_types=1);

namespace Mautic\CategoryBundle\Tests\EventListener;

use Mautic\CategoryBundle\EventListener\ButtonSubscriber;
use Mautic\CoreBundle\Event\CustomButtonEvent;
use Mautic\CoreBundle\Twig\Helper\ButtonHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ButtonSubscriberTest extends TestCase
{
    /**
     * Requests without a matched route (e.g. the lead:getNewLeads AJAX call that renders
     * contact list rows) produce a CustomButtonEvent whose route is null.
     */
    public function testInjectContactBulkButtonsDoesNotFailWhenRouteIsNull(): void
    {
        $router = $this->createMock(RouterInterface::class);
        $router->expects($this->never())->method('generate');

        $subscriber = new ButtonSubscriber($router, $this->createStub(TranslatorInterface::class));
        $event      = new CustomButtonEvent(ButtonHelper::LOCATION_BULK_ACTIONS, new Request());

        $this->assertNull($event->getRoute());

        $subscriber->injectContactBulkButtons($event);

        $this->assertSame([], $event->getButtons());
    }
}
