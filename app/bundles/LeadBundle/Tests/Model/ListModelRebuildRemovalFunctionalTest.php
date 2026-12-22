<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Model;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\LeadBundle\Segment\ContactSegmentFilterFactory;
use Mautic\LeadBundle\Segment\ContactSegmentService;
use Mautic\LeadBundle\Segment\Query\ContactSegmentQueryBuilder;
use Psr\Log\NullLogger;

final class ListModelRebuildRemovalFunctionalTest extends MauticMysqlTestCase
{
    private ?int $deletedContactId = null;

    /**
     * A member deleted after the rebuild read its batch of members to remove is skipped, and the other members of the batch are removed and logged.
     */
    public function testRebuildSkipsAMemberDeletedAfterItsBatchWasRead(): void
    {
        $segmentId  = $this->createSegment('staying.example');
        $contactIds = $this->createMembers($segmentId, ['one@leaving.example', 'two@leaving.example', 'three@leaving.example']);
        $this->em->clear();

        $listModel = self::getContainer()->get(ListModel::class);
        (new \ReflectionProperty(ListModel::class, 'leadSegmentService'))->setValue($listModel, $this->createSegmentServiceThatDeletesTheSecondOrphan());

        $removedCount = $listModel->rebuildListLeads($this->em->find(LeadList::class, $segmentId), 10);

        $this->assertNotNull($this->deletedContactId);
        $remainingContactIds = array_values(array_diff($contactIds, [$this->deletedContactId]));
        $this->assertTrue($this->em->isOpen());
        $this->assertSame(2, $removedCount);
        $this->assertSame([], $this->fetchMemberIds($segmentId));
        $this->assertSame($remainingContactIds, $this->fetchRemovedLogContactIds($segmentId));
    }

    /**
     * Creates a segment of the contacts whose email contains the given text and returns its ID.
     */
    private function createSegment(string $emailText): int
    {
        $segment = new LeadList();
        $segment->setName('Rebuild removal segment');
        $segment->setPublicName('Rebuild removal segment');
        $segment->setAlias('rebuild-removal-segment');
        $segment->setFilters([
            [
                'glue'     => 'and',
                'field'    => 'email',
                'object'   => 'lead',
                'type'     => 'email',
                'filter'   => $emailText,
                'display'  => null,
                'operator' => 'like',
            ],
        ]);
        $this->em->persist($segment);
        $this->em->flush();

        return (int) $segment->getId();
    }

    /**
     * Creates one contact per email address as a member the segment filters added, and returns their IDs in ascending order.
     *
     * @param list<string> $emails
     *
     * @return list<int>
     */
    private function createMembers(int $segmentId, array $emails): array
    {
        $segment  = $this->em->getReference(LeadList::class, $segmentId);
        $contacts = [];
        foreach ($emails as $email) {
            $contact = new Lead();
            $contact->setEmail($email);
            $this->em->persist($contact);

            $member = new ListLead();
            $member->setList($segment);
            $member->setLead($contact);
            $member->setDateAdded(new \DateTime());
            $member->setManuallyAdded(false);
            $member->setManuallyRemoved(false);
            $this->em->persist($member);

            $contacts[] = $contact;
        }
        $this->em->flush();

        $contactIds = array_map(fn (Lead $contact): int => $contact->getId(), $contacts);
        sort($contactIds);

        return $contactIds;
    }

    /**
     * Creates a segment service that reads the members to remove like the real one and deletes the contact of the second one of the first batch right after reading it.
     */
    private function createSegmentServiceThatDeletesTheSecondOrphan(): ContactSegmentService
    {
        $leadsTable    = $this->em->getClassMetadata(Lead::class)->getTableName();
        $deleteContact = function (int $contactId) use ($leadsTable): void {
            $this->connection->delete($leadsTable, ['id' => $contactId]);
            $this->deletedContactId = $contactId;
        };

        return new class(self::getContainer()->get(ContactSegmentFilterFactory::class), self::getContainer()->get(ContactSegmentQueryBuilder::class), $deleteContact) extends ContactSegmentService {
            private bool $isOrphanDeleted = false;

            /**
             * Takes the services of the real segment service and the call that deletes a contact.
             */
            public function __construct(ContactSegmentFilterFactory $contactSegmentFilterFactory, ContactSegmentQueryBuilder $contactSegmentQueryBuilder, private readonly \Closure $deleteContact)
            {
                parent::__construct($contactSegmentFilterFactory, $contactSegmentQueryBuilder, new NullLogger());
            }

            /**
             * Returns the members the segment filters no longer match, and deletes the contact of the second one of the first batch after reading it.
             *
             * @param int|null $limit
             *
             * @return array<int,mixed[]>
             */
            public function getOrphanedLeadListLeads(LeadList $segment, array $batchLimiters = [], $limit = null): array
            {
                $orphans = parent::getOrphanedLeadListLeads($segment, $batchLimiters, $limit);

                if (!$this->isOrphanDeleted && isset($orphans[$segment->getId()][1]['id'])) {
                    $this->isOrphanDeleted = true;
                    ($this->deleteContact)((int) $orphans[$segment->getId()][1]['id']);
                }

                return $orphans;
            }
        };
    }

    /**
     * Returns the IDs of the segment's members in ascending order.
     *
     * @return list<int>
     */
    private function fetchMemberIds(int $segmentId): array
    {
        $table = $this->em->getClassMetadata(ListLead::class)->getTableName();

        return array_map(intval(...), $this->connection->fetchFirstColumn("SELECT lead_id FROM {$table} WHERE leadlist_id = ? ORDER BY lead_id", [$segmentId]));
    }

    /**
     * Returns the IDs of the contacts with a "removed from segment" timeline row for the segment, in ascending order.
     *
     * @return list<int>
     */
    private function fetchRemovedLogContactIds(int $segmentId): array
    {
        $table = $this->em->getClassMetadata(LeadEventLog::class)->getTableName();

        return array_map(intval(...), $this->connection->fetchFirstColumn("SELECT lead_id FROM {$table} WHERE bundle = 'lead' AND object = 'segment' AND action = 'removed' AND object_id = ? ORDER BY lead_id", [$segmentId]));
    }
}
