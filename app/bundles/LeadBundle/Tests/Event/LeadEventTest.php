<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Event;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Event\LeadIdentifiedEvent;
use PHPUnit\Framework\TestCase;

final class LeadEventTest extends TestCase
{
    public function testConstructGettersSetters(): void
    {
        $lead  = new Lead();
        $event = new LeadIdentifiedEvent($lead, false, []);

        $this->assertEquals($lead, $event->getLead());
        $this->assertFalse($event->isNew());

        $event = new LeadIdentifiedEvent($lead, false, []);
        $this->assertFalse($event->isNew());

        $event = new LeadIdentifiedEvent($lead, true, []);
        $this->assertTrue($event->isNew());
    }
}
