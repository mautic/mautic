<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\EventListener;

use Mautic\CoreBundle\Event\EntityExportEvent;
use Mautic\CoreBundle\Event\EntityImportEvent;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadListRepository;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class SegmentImportExportSubscriberFunctionalTest extends MauticMysqlTestCase
{
    public function testTheRebuildIntervalIsExportedAndImported(): void
    {
        $segment = new LeadList();
        $segment->setName('Segment');
        $segment->setPublicName('Segment');
        $segment->setAlias('segment');
        $segment->setRebuildIntervalMinutes(30);
        $this->em->persist($segment);
        $this->em->flush();

        $dispatcher  = $this->getService(EventDispatcherInterface::class);
        $exportEvent = new EntityExportEvent(LeadList::ENTITY_NAME, $segment->getId());
        $dispatcher->dispatch($exportEvent);
        $exportedSegments = $exportEvent->getEntities()[LeadList::ENTITY_NAME];

        $this->em->remove($segment);
        $this->em->flush();
        $this->em->clear();

        $dispatcher->dispatch(new EntityImportEvent(LeadList::ENTITY_NAME, $exportedSegments, 1));

        $importedSegments = $this->getService(LeadListRepository::class)->findBy(['alias' => 'segment']);
        $this->assertCount(1, $importedSegments);
        $this->assertSame(30, $importedSegments[0]->getRebuildIntervalMinutes());
    }
}
