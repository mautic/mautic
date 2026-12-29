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

final class ListModelRebuildFunctionalTest extends MauticMysqlTestCase
{
    private ?int $deletedContactId = null;

    /**
     * A contact deleted after the rebuild read its batch is skipped, and the other contacts of the batch are added and logged.
     */
    public function testRebuildSkipsAContactDeletedAfterItsBatchWasRead(): void
    {
        $contactIds = $this->createContacts(['one@race.example', 'two@race.example', 'three@race.example']);
        $segmentId  = $this->createSegment('race.example');
        $this->em->clear();

        $listModel = self::getContainer()->get(ListModel::class);
        (new \ReflectionProperty(ListModel::class, 'leadSegmentService'))->setValue($listModel, $this->createSegmentServiceThatDeletesTheSecondCandidate());

        $addedCount = $listModel->rebuildListLeads($this->em->find(LeadList::class, $segmentId), 10);

        $this->assertNotNull($this->deletedContactId);
        $remainingContactIds = array_values(array_diff($contactIds, [$this->deletedContactId]));
        $this->assertTrue($this->em->isOpen());
        $this->assertSame(2, $addedCount);
        $this->assertSame($remainingContactIds, $this->fetchMemberIds($segmentId));
        $this->assertSame($remainingContactIds, $this->fetchAddedLogContactIds($segmentId));
    }

    /**
     * Creates one contact per email address and returns their IDs in ascending order.
     *
     * @param list<string> $emails
     *
     * @return list<int>
     */
    private function createContacts(array $emails): array
    {
        $contacts = [];
        foreach ($emails as $email) {
            $contact = new Lead();
            $contact->setEmail($email);
            $this->em->persist($contact);
            $contacts[] = $contact;
        }
        $this->em->flush();

        $contactIds = array_map(fn (Lead $contact): int => $contact->getId(), $contacts);
        sort($contactIds);

        return $contactIds;
    }

    /**
     * Creates a segment of the contacts whose email contains the given text and returns its ID.
     */
    private function createSegment(string $emailText): int
    {
        $segment = new LeadList();
        $segment->setName('Rebuild race segment');
        $segment->setPublicName('Rebuild race segment');
        $segment->setAlias('rebuild-race-segment');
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
     * Creates a segment service that reads candidates like the real one and deletes the second candidate of the first batch right after reading it.
     */
    private function createSegmentServiceThatDeletesTheSecondCandidate(): ContactSegmentService
    {
        $leadsTable    = $this->em->getClassMetadata(Lead::class)->getTableName();
        $deleteContact = function (int $contactId) use ($leadsTable): void {
            $this->connection->delete($leadsTable, ['id' => $contactId]);
            $this->deletedContactId = $contactId;
        };

        return new class(self::getContainer()->get(ContactSegmentFilterFactory::class), self::getContainer()->get(ContactSegmentQueryBuilder::class), $deleteContact) extends ContactSegmentService {
            private bool $isCandidateDeleted = false;

            /**
             * Takes the services of the real segment service and the call that deletes a contact.
             */
            public function __construct(ContactSegmentFilterFactory $contactSegmentFilterFactory, ContactSegmentQueryBuilder $contactSegmentQueryBuilder, private readonly \Closure $deleteContact)
            {
                parent::__construct($contactSegmentFilterFactory, $contactSegmentQueryBuilder, new NullLogger());
            }

            /**
             * Returns the new contacts of the segment, and deletes the second one of the first batch after reading it.
             *
             * @param int $limit
             *
             * @return array<int,mixed[]>
             */
            public function getNewLeadListLeads(LeadList $segment, array $batchLimiters, $limit = 1000): array
            {
                $candidates = parent::getNewLeadListLeads($segment, $batchLimiters, $limit);

                if (!$this->isCandidateDeleted && isset($candidates[$segment->getId()][1]['id'])) {
                    $this->isCandidateDeleted = true;
                    ($this->deleteContact)((int) $candidates[$segment->getId()][1]['id']);
                }

                return $candidates;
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
     * Returns the IDs of the contacts with an "added to segment" timeline row for the segment, in ascending order.
     *
     * @return list<int>
     */
    private function fetchAddedLogContactIds(int $segmentId): array
    {
        $table = $this->em->getClassMetadata(LeadEventLog::class)->getTableName();

        return array_map(intval(...), $this->connection->fetchFirstColumn("SELECT lead_id FROM {$table} WHERE bundle = 'lead' AND object = 'segment' AND action = 'added' AND object_id = ? ORDER BY lead_id", [$segmentId]));
    }
}
