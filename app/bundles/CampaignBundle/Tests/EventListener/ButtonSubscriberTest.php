<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\EventListener;

use Mautic\CampaignBundle\EventListener\ButtonSubscriber;
use Mautic\CoreBundle\Event\CustomButtonEvent;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Twig\Helper\ButtonHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ButtonSubscriberTest extends TestCase
{
    /**
     * Requests without a matched route (e.g. the lead:getNewLeads AJAX call that renders
     * list rows) produce a CustomButtonEvent whose route is null.
     */
    public function testInjectViewButtonsDoesNotFailWhenRouteIsNull(): void
    {
        $security = $this->createMock(CorePermissions::class);
        $security->method('isGranted')->willReturn(true);

        $router = $this->createMock(RouterInterface::class);
        $router->expects($this->never())->method('generate');

        $subscriber = new ButtonSubscriber($this->createStub(TranslatorInterface::class), $router, $security);
        $event      = new CustomButtonEvent(ButtonHelper::LOCATION_LIST_ACTIONS, new Request());

        $this->assertNull($event->getRoute());

        $subscriber->injectViewButtons($event);

        $this->assertSame([], $event->getButtons());
    }
}
