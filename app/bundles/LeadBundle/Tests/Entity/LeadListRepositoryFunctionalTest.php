<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Entity;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadListRepository;
use Mautic\LeadBundle\Entity\ListLead;

final class LeadListRepositoryFunctionalTest extends MauticMysqlTestCase
{
    public function testCheckLeadSegmentsByIds(): void
    {
        $lead     = $this->createLead();
        $segmentA = $this->createSegment();
        $segmentB = $this->createSegment('B');
        $segmentC = $this->createSegment('C');
        $this->createSegmentMember($segmentA, $lead);
        $this->createSegmentMember($segmentB, $lead, true);

        $leadListRepository = $this->getService(LeadListRepository::class);

        $result = $leadListRepository->checkLeadSegmentsByIds($lead, [$segmentA->getId()]);
        $this->assertTrue($result);

        $result = $leadListRepository->checkLeadSegmentsByIds($lead, [$segmentB->getId()]);
        $this->assertFalse($result);

        $result = $leadListRepository->checkLeadSegmentsByIds($lead, [$segmentC->getId()]);
        $this->assertFalse($result);

        $result = $leadListRepository->checkLeadSegmentsByIds($lead, [$segmentA->getId(), $segmentB->getId(), $segmentC->getId()]);
        $this->assertTrue($result);
    }

    public function testSegmentTypeSearchCommands(): void
    {
        $dynamicSegment = $this->buildSegment('DynamicSearch');
        $dynamicSegment->setFilters([
            [
                'glue'     => 'and',
                'type'     => 'lookup',
                'field'    => 'email',
                'operator' => '=',
                'filter'   => 'dynamic@example.test',
                'display'  => '',
            ],
        ]);
        $this->em->persist($dynamicSegment);
        $this->em->flush();
        $staticSegment  = $this->createSegment('StaticSearch');

        /** @var LeadListRepository $leadListRepository */
        $leadListRepository = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadListRepository::class);

        $commands = $leadListRepository->getSearchCommands();
        $this->assertContains('mautic.lead.list.searchcommand.dynamic', $commands);
        $this->assertContains('mautic.lead.list.searchcommand.static', $commands);

        $dynamicResults = $leadListRepository->getEntities([
            'filter'           => ['string' => sprintf('ids:%d,%d is:dynamic', $dynamicSegment->getId(), $staticSegment->getId())],
            'ignore_paginator' => true,
        ]);
        $dynamicIds = array_map(intval(...), array_keys($dynamicResults));
        $this->assertSame([$dynamicSegment->getId()], $dynamicIds);

        $staticResults = $leadListRepository->getEntities([
            'filter'           => ['string' => sprintf('ids:%d,%d is:static', $dynamicSegment->getId(), $staticSegment->getId())],
            'ignore_paginator' => true,
        ]);
        $staticIds = array_map(intval(...), array_keys($staticResults));
        $this->assertSame([$staticSegment->getId()], $staticIds);
    }

    public function testGetSegmentStatisticsAggregatesActiveLeadSources(): void
    {
        $segment = $this->createSegment();
        $manuallyAddedLead = $this->createLead('manual@example.com');
        $filterAddedLead = $this->createLead('filter@example.com');
        $removedLead = $this->createLead('removed@example.com');

        $this->createSegmentMember($segment, $manuallyAddedLead, false, true);
        $this->createSegmentMember($segment, $filterAddedLead);
        $this->createSegmentMember($segment, $removedLead, true, true);

        $repository = self::getContainer()->get(LeadListRepository::class);

        $this->assertSame(
            ['total' => 2, 'manuallyAdded' => 1, 'filterAdded' => 1, 'manuallyRemoved' => 1],
            $repository->getSegmentStatistics($segment->getId(), true)
        );
        $this->assertSame(
            ['total' => 2, 'manuallyAdded' => 1, 'filterAdded' => null, 'manuallyRemoved' => 1],
            $repository->getSegmentStatistics($segment->getId(), false)
        );
    }

    public function testSaveRebuildStartDateKeepsTheStartOfAnotherRun(): void
    {
        $segment            = $this->createSegment();
        $leadListRepository = $this->getService(LeadListRepository::class);
        $utc                = new \DateTimeZone('UTC');

        $this->assertTrue($leadListRepository->saveRebuildStartDate($segment, new \DateTime('2026-01-01 10:00:00', $utc)));
        $this->assertEquals(new \DateTime('2026-01-01 10:00:00', $utc), $segment->getLastRebuildStartDate());

        $this->em->getConnection()->update(
            MAUTIC_TABLE_PREFIX.LeadList::TABLE_NAME,
            ['last_rebuild_start_date' => '2026-01-01 10:20:00', 'last_built_date' => '2026-01-01 10:21:00'],
            ['id' => $segment->getId()]
        );

        $this->assertFalse($leadListRepository->saveRebuildStartDate($segment, new \DateTime('2026-01-01 10:30:00', $utc)));
        $this->assertEquals(new \DateTime('2026-01-01 10:20:00', $utc), $segment->getLastRebuildStartDate());
        $this->assertEquals(new \DateTime('2026-01-01 10:21:00', $utc), $segment->getLastBuiltDate(), 'The segment must show what the other run left.');
        $this->assertTrue($leadListRepository->saveRebuildStartDate($segment, new \DateTime('2026-01-01 10:50:00', $utc)));
    }

    public function testSaveRebuildStartDateKeepsTheFirstStartOfAnotherRun(): void
    {
        $segment = $this->createSegment();
        $utc     = new \DateTimeZone('UTC');

        $this->em->getConnection()->update(
            MAUTIC_TABLE_PREFIX.LeadList::TABLE_NAME,
            ['last_rebuild_start_date' => '2026-01-01 10:20:00'],
            ['id' => $segment->getId()]
        );

        $this->assertFalse($this->getService(LeadListRepository::class)->saveRebuildStartDate($segment, new \DateTime('2026-01-01 10:30:00', $utc)));
        $this->assertEquals(new \DateTime('2026-01-01 10:20:00', $utc), $segment->getLastRebuildStartDate());
    }

    public function testSaveRebuildStartDateOfASegmentDeletedMeanwhile(): void
    {
        $segment = $this->createSegment();
        $this->em->getConnection()->delete(MAUTIC_TABLE_PREFIX.LeadList::TABLE_NAME, ['id' => $segment->getId()]);

        $this->assertFalse($this->getService(LeadListRepository::class)->saveRebuildStartDate($segment, new \DateTime()));
    }

    private function createLead(string $email = 'test@test.com'): Lead
    {
        $lead = new Lead();
        $lead->setFirstname('Contact');
        $lead->setEmail($email);
        $this->em->persist($lead);
        $this->em->flush();

        return $lead;
    }

    private function createSegment(string $suffix = 'A'): LeadList
    {
        $segment = $this->buildSegment($suffix);
        $this->em->persist($segment);
        $this->em->flush();

        return $segment;
    }

    private function buildSegment(string $suffix): LeadList
    {
        $segment = new LeadList();
        $segment->setName("Segment {$suffix}");
        $segment->setPublicName("Segment {$suffix}");
        $segment->setAlias("segment-{$suffix}");

        return $segment;
    }

    protected function createSegmentMember(LeadList $segment, Lead $lead, bool $isManuallyRemoved = false, bool $isManuallyAdded = false): void
    {
        $segmentMember = new ListLead();
        $segmentMember->setLead($lead);
        $segmentMember->setList($segment);
        $segmentMember->setManuallyRemoved($isManuallyRemoved);
        $segmentMember->setManuallyAdded($isManuallyAdded);
        $segmentMember->setDateAdded(new \DateTime());
        $this->em->persist($segmentMember);
        $this->em->flush();
    }
}
