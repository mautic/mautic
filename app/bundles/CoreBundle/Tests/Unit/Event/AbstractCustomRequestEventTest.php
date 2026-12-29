<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Event;

use Mautic\CoreBundle\Event\CustomButtonEvent;
use Mautic\CoreBundle\Event\CustomTemplateEvent;
use Mautic\CoreBundle\Twig\Helper\ButtonHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class AbstractCustomRequestEventTest extends TestCase
{
    public function testMissingRouteHasAnEmptyName(): void
    {
        $event = new CustomButtonEvent(ButtonHelper::LOCATION_LIST_ACTIONS, new Request());

        $this->assertSame('', $event->getRouteName());
        $this->assertNull($event->getRoute());
        $this->assertSame([null, []], $event->getRoute(true));
    }

    public function testTemplateWithoutRequestHasAnEmptyRouteName(): void
    {
        $event = new CustomTemplateEvent(null, 'test');

        $this->assertSame('', $event->getRouteName());
    }

    public function testMatchedRouteKeepsItsParameters(): void
    {
        $request = new Request(attributes: ['_route' => 'mautic_contact_index', '_route_params' => ['page' => 2]]);
        $event   = new CustomButtonEvent(ButtonHelper::LOCATION_LIST_ACTIONS, $request);

        $this->assertSame('mautic_contact_index', $event->getRouteName());
        $this->assertSame('mautic_contact_index', $event->getRoute());
        $this->assertSame(['mautic_contact_index', ['page' => 2]], $event->getRoute(true));
    }

    public function testAjaxRouteTakesPrecedence(): void
    {
        $request = new Request(attributes: [
            '_route'    => 'mautic_core_ajax',
            'ajaxRoute' => ['_route' => 'mautic_campaign_index', '_route_params' => ['page' => 3]],
        ]);
        $event = new CustomButtonEvent(ButtonHelper::LOCATION_LIST_ACTIONS, $request);

        $this->assertSame('mautic_campaign_index', $event->getRouteName());
        $this->assertSame(['mautic_campaign_index', ['page' => 3]], $event->getRoute(true));
    }
}
