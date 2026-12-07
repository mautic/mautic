<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\EventListener;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Event\ListChangeEvent;
use Mautic\LeadBundle\EventListener\TimelineEventLogSegmentSubscriber;

final class TimelineEventLogSegmentSubscriberFunctionalTest extends MauticMysqlTestCase
{
    /**
     * A contact deleted before its segment batch is logged is skipped, and the other contacts of the batch get their timeline row.
     */
    public function testBatchChangeSkipsADeletedContact(): void
    {
        $segment        = new LeadList();
        $liveContact    = new Lead();
        $deletedContact = new Lead();
        $segment->setName('Timeline race segment');
        $segment->setPublicName('Timeline race segment');
        $segment->setAlias('timeline-race-segment');
        $this->em->persist($segment);
        $this->em->persist($liveContact);
        $this->em->persist($deletedContact);
        $this->em->flush();
        $this->connection->delete($this->em->getClassMetadata(Lead::class)->getTableName(), ['id' => $deletedContact->getId()]);

        self::getContainer()->get(TimelineEventLogSegmentSubscriber::class)->onBatchChange(new ListChangeEvent([$liveContact, $deletedContact], $segment, true));

        $this->assertTrue($this->em->isOpen());
        $this->assertSame([$liveContact->getId()], $this->fetchAddedLogContactIds((int) $segment->getId()));
    }

    /**
     * A contact in the batch that is persisted but not saved yet still gets its timeline row.
     */
    public function testBatchChangeLogsAContactThatIsNotSavedYet(): void
    {
        $segment      = new LeadList();
        $savedContact = new Lead();
        $segment->setName('Timeline unsaved segment');
        $segment->setPublicName('Timeline unsaved segment');
        $segment->setAlias('timeline-unsaved-segment');
        $this->em->persist($segment);
        $this->em->persist($savedContact);
        $this->em->flush();
        $unsavedContact = new Lead();
        $this->em->persist($unsavedContact);

        self::getContainer()->get(TimelineEventLogSegmentSubscriber::class)->onBatchChange(new ListChangeEvent([$savedContact, $unsavedContact], $segment, true));

        $this->assertSame([$savedContact->getId(), $unsavedContact->getId()], $this->fetchAddedLogContactIds((int) $segment->getId()));
    }

    /**
     * The segment rebuild sends rows with an "id" key, not contact entities. A deleted contact in such a batch is skipped, and the other contacts get their timeline row.
     */
    public function testBatchChangeWithContactRowsSkipsADeletedContact(): void
    {
        $segment        = new LeadList();
        $liveContact    = new Lead();
        $deletedContact = new Lead();
        $segment->setName('Timeline rows segment');
        $segment->setPublicName('Timeline rows segment');
        $segment->setAlias('timeline-rows-segment');
        $this->em->persist($segment);
        $this->em->persist($liveContact);
        $this->em->persist($deletedContact);
        $this->em->flush();
        $this->connection->delete($this->em->getClassMetadata(Lead::class)->getTableName(), ['id' => $deletedContact->getId()]);
        $rows = [['id' => (string) $liveContact->getId()], ['id' => (string) $deletedContact->getId()]];

        self::getContainer()->get(TimelineEventLogSegmentSubscriber::class)->onBatchChange(new ListChangeEvent($rows, $segment, false));

        $this->assertTrue($this->em->isOpen());
        $this->assertSame([$liveContact->getId()], $this->fetchLogContactIds((int) $segment->getId(), 'removed'));
    }

    /**
     * Returns the IDs of the contacts with an "added to segment" timeline row for the segment, in ascending order.
     *
     * @return list<int>
     */
    private function fetchAddedLogContactIds(int $segmentId): array
    {
        return $this->fetchLogContactIds($segmentId, 'added');
    }

    /**
     * Returns the IDs of the contacts with a timeline row of the given segment action for the segment, in ascending order.
     *
     * @return list<int>
     */
    private function fetchLogContactIds(int $segmentId, string $action): array
    {
        $table = $this->em->getClassMetadata(LeadEventLog::class)->getTableName();

        return array_map(intval(...), $this->connection->fetchFirstColumn("SELECT lead_id FROM {$table} WHERE bundle = 'lead' AND object = 'segment' AND action = ? AND object_id = ? ORDER BY lead_id", [$action, $segmentId]));
    }
}
