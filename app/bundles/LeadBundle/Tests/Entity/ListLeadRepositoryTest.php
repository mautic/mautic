<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Entity;

use Doctrine\DBAL\Exception\DriverException;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\LeadBundle\Entity\ListLeadRepository;

final class ListLeadRepositoryTest extends MauticMysqlTestCase
{
    private ListLeadRepository $listLeadRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->listLeadRepository = self::getContainer()->get(ListLeadRepository::class);
    }

    public function testGetContactsCountBySegment(): void
    {
        $filters       = ['manually_removed' => 0];
        $contact       = new Lead();
        $segment       = new LeadList();
        $segmentMember = new ListLead();

        $segment->setName('A segment');
        $segment->setPublicName('A segment');
        $segment->setAlias('asegment');

        $segmentMember->setLead($contact);
        $segmentMember->setList($segment);
        $segmentMember->setManuallyRemoved(false);
        $segmentMember->setDateAdded(new \DateTime());

        $this->em->persist($contact);
        $this->em->persist($segment);
        $this->em->persist($segmentMember);
        $this->em->flush();

        $this->assertSame(1, $this->listLeadRepository->getContactsCountBySegment($segment->getId(), $filters));

        $segmentMember->setManuallyRemoved(true);
        $this->em->persist($segmentMember);
        $this->em->flush();

        $this->assertSame(0, $this->listLeadRepository->getContactsCountBySegment($segment->getId(), $filters));
    }

    /**
     * A contact is added as a filter member, with the date stored in UTC.
     */
    public function testInsertMemberAddsTheContact(): void
    {
        [$segmentId, $contactId] = $this->createSegmentAndContact();

        $this->assertTrue($this->listLeadRepository->insertMember($segmentId, $contactId, new \DateTime('2026-03-20 10:00:00', new \DateTimeZone('Europe/Paris'))));
        $this->assertSame(['date_added' => '2026-03-20 09:00:00', 'manually_added' => 0, 'manually_removed' => 0], $this->fetchMemberRow($segmentId, $contactId));
    }

    /**
     * A contact deleted in the meantime is not added, and no error is thrown.
     */
    public function testInsertMemberSkipsADeletedContact(): void
    {
        [$segmentId, $contactId] = $this->createSegmentAndContact();
        $this->connection->delete($this->em->getClassMetadata(Lead::class)->getTableName(), ['id' => $contactId]);

        $this->assertFalse($this->listLeadRepository->insertMember($segmentId, $contactId, new \DateTime()));
        $this->assertNull($this->fetchMemberRow($segmentId, $contactId));
    }

    /**
     * A contact that is a member already keeps its row as it is.
     */
    public function testInsertMemberLeavesAnExistingMemberAsItIs(): void
    {
        [$segmentId, $contactId] = $this->createSegmentAndContact();
        $this->connection->insert($this->em->getClassMetadata(ListLead::class)->getTableName(), ['leadlist_id' => $segmentId, 'lead_id' => $contactId, 'date_added' => '2026-01-01 00:00:00', 'manually_added' => 1, 'manually_removed' => 0]);

        $this->assertFalse($this->listLeadRepository->insertMember($segmentId, $contactId, new \DateTime()));
        $this->assertSame(['date_added' => '2026-01-01 00:00:00', 'manually_added' => 1, 'manually_removed' => 0], $this->fetchMemberRow($segmentId, $contactId));
    }

    /**
     * Any other insert error is thrown, such as a date the database cannot store.
     */
    public function testInsertMemberThrowsOtherInsertErrors(): void
    {
        [$segmentId, $contactId] = $this->createSegmentAndContact();

        $this->expectException(DriverException::class);

        $this->listLeadRepository->insertMember($segmentId, $contactId, (new \DateTime('2026-01-01 00:00:00'))->setDate(10000, 1, 1));
    }

    /**
     * Creates a segment and a contact and returns their IDs.
     *
     * @return array{int, int}
     */
    private function createSegmentAndContact(): array
    {
        $segment = new LeadList();
        $segment->setName('Insert member segment');
        $segment->setPublicName('Insert member segment');
        $segment->setAlias('insert-member-segment');
        $contact = new Lead();
        $this->em->persist($segment);
        $this->em->persist($contact);
        $this->em->flush();

        return [(int) $segment->getId(), $contact->getId()];
    }

    /**
     * Returns the stored date and flags of the contact's membership in the segment, or null without one.
     *
     * @return array{date_added: string, manually_added: int, manually_removed: int}|null
     */
    private function fetchMemberRow(int $segmentId, int $contactId): ?array
    {
        $table = $this->em->getClassMetadata(ListLead::class)->getTableName();
        $row   = $this->connection->fetchAssociative("SELECT date_added, manually_added, manually_removed FROM {$table} WHERE leadlist_id = ? AND lead_id = ?", [$segmentId, $contactId]);

        if (false === $row) {
            return null;
        }

        return ['date_added' => (string) $row['date_added'], 'manually_added' => (int) $row['manually_added'], 'manually_removed' => (int) $row['manually_removed']];
    }
}
