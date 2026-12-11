<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Entity;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\LeadBundle\Entity\ListLeadRepository;

final class ListLeadRepositoryDeleteMemberTest extends MauticMysqlTestCase
{
    private ListLeadRepository $listLeadRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->listLeadRepository = self::getContainer()->get(ListLeadRepository::class);
    }

    /**
     * A member the segment filters added is removed.
     */
    public function testDeleteMemberRemovesAFilterMember(): void
    {
        [$segmentId, $contactId] = $this->createMember(false);

        $this->assertTrue($this->listLeadRepository->deleteMember($segmentId, $contactId));
        $this->assertFalse($this->isMember($segmentId, $contactId));
    }

    /**
     * A manually added member is kept.
     */
    public function testDeleteMemberKeepsAManuallyAddedMember(): void
    {
        [$segmentId, $contactId] = $this->createMember(true);

        $this->assertFalse($this->listLeadRepository->deleteMember($segmentId, $contactId));
        $this->assertTrue($this->isMember($segmentId, $contactId));
    }

    /**
     * A contact deleted in the meantime is skipped, and no error is thrown.
     */
    public function testDeleteMemberSkipsADeletedContact(): void
    {
        [$segmentId, $contactId] = $this->createMember(false);
        $this->connection->delete($this->em->getClassMetadata(Lead::class)->getTableName(), ['id' => $contactId]);

        $this->assertFalse($this->listLeadRepository->deleteMember($segmentId, $contactId));
    }

    /**
     * Creates a segment with one contact as its member, and returns the segment ID and the contact ID.
     *
     * @return array{int, int}
     */
    private function createMember(bool $isManuallyAdded): array
    {
        $segment = new LeadList();
        $segment->setName('Delete member segment');
        $segment->setPublicName('Delete member segment');
        $segment->setAlias('delete-member-segment');

        $contact = new Lead();

        $member = new ListLead();
        $member->setList($segment);
        $member->setLead($contact);
        $member->setDateAdded(new \DateTime());
        $member->setManuallyAdded($isManuallyAdded);
        $member->setManuallyRemoved(false);

        $this->em->persist($segment);
        $this->em->persist($contact);
        $this->em->persist($member);
        $this->em->flush();
        $this->em->clear();

        return [(int) $segment->getId(), $contact->getId()];
    }

    /**
     * Returns whether the contact has a membership row in the segment.
     */
    private function isMember(int $segmentId, int $contactId): bool
    {
        $table = $this->em->getClassMetadata(ListLead::class)->getTableName();

        return 1 === (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table} WHERE leadlist_id = ? AND lead_id = ?", [$segmentId, $contactId]);
    }
}
