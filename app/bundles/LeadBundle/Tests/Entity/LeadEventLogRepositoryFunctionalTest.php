<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Entity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\DriverException;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\LeadEventLogRepository;

final class LeadEventLogRepositoryFunctionalTest extends MauticMysqlTestCase
{
    /**
     * Each contact gets a row with the entry's values, the date stored in UTC.
     */
    public function testInsertForContactsCopiesTheEntryForEachContact(): void
    {
        $contactIds = $this->createContacts(2);

        $this->assertSame(2, $this->getRepository()->insertForContacts($this->createEntry(), $contactIds));

        $expectedRow = ['user_id' => 5, 'user_name' => 'Tester', 'bundle' => 'lead', 'object' => 'segment', 'action' => 'added', 'object_id' => 7, 'date_added' => '2026-03-20 09:00:00', 'properties' => ['object_description' => 'A segment']];
        $this->assertSame([$contactIds[0] => $expectedRow, $contactIds[1] => $expectedRow], $this->fetchRows($contactIds));
    }

    /**
     * A contact deleted in the meantime gets no row, and no error is thrown.
     */
    public function testInsertForContactsSkipsADeletedContact(): void
    {
        [$liveContactId, $deletedContactId] = $this->createContacts(2);
        $this->connection->delete($this->em->getClassMetadata(Lead::class)->getTableName(), ['id' => $deletedContactId]);

        $this->assertSame(1, $this->getRepository()->insertForContacts($this->createEntry(), [$liveContactId, $deletedContactId]));
        $this->assertSame([$liveContactId], array_keys($this->fetchRows([$liveContactId, $deletedContactId])));
    }

    /**
     * Contacts beyond one insert batch get their rows too.
     */
    public function testInsertForContactsAddsMoreContactsThanOneBatch(): void
    {
        $contactIds = $this->createContacts(LeadEventLogRepository::INSERT_BATCH_SIZE + 1);

        $this->assertSame(count($contactIds), $this->getRepository()->insertForContacts($this->createEntry(), $contactIds));
        $this->assertSame($contactIds, array_keys($this->fetchRows($contactIds)));
    }

    /**
     * Any other insert error is thrown, such as a date the database cannot store.
     */
    public function testInsertForContactsThrowsOtherInsertErrors(): void
    {
        $contactIds = $this->createContacts(2);
        $entry      = $this->createEntry()->setDateAdded((new \DateTime('2026-01-01 12:00:00', new \DateTimeZone('UTC')))->setDate(10000, 1, 1));

        $this->expectException(DriverException::class);

        $this->getRepository()->insertForContacts($entry, $contactIds);
    }

    /**
     * Returns the repository under test.
     */
    private function getRepository(): LeadEventLogRepository
    {
        return self::getContainer()->get(LeadEventLogRepository::class);
    }

    /**
     * Creates the given number of contacts and returns their IDs in ascending order.
     *
     * @return list<int>
     */
    private function createContacts(int $count): array
    {
        $contacts = [];
        for ($index = 0; $index < $count; ++$index) {
            $contact = new Lead();
            $this->em->persist($contact);
            $contacts[] = $contact;
        }
        $this->em->flush();

        $contactIds = array_map(fn (Lead $contact): int => $contact->getId(), $contacts);
        sort($contactIds);

        return $contactIds;
    }

    /**
     * Returns a segment timeline entry without a contact.
     */
    private function createEntry(): LeadEventLog
    {
        $entry = new LeadEventLog();
        $entry->setUserId(5)
            ->setUserName('Tester')
            ->setBundle('lead')
            ->setObject('segment')
            ->setAction('added')
            ->setObjectId(7)
            ->setDateAdded(new \DateTime('2026-03-20 10:00:00', new \DateTimeZone('Europe/Paris')))
            ->setProperties(['object_description' => 'A segment']);

        return $entry;
    }

    /**
     * Returns the stored timeline rows of the contacts, keyed by contact ID in ascending order.
     *
     * @param list<int> $contactIds
     *
     * @return array<int, array{user_id: int, user_name: string, bundle: string, object: string, action: string, object_id: int, date_added: string, properties: mixed}>
     */
    private function fetchRows(array $contactIds): array
    {
        $table = $this->em->getClassMetadata(LeadEventLog::class)->getTableName();
        $rows  = $this->connection->fetchAllAssociative(
            "SELECT lead_id, user_id, user_name, bundle, object, action, object_id, date_added, properties FROM {$table} WHERE lead_id IN (?) ORDER BY lead_id",
            [$contactIds],
            [ArrayParameterType::INTEGER]
        );

        $rowsByContactId = [];
        foreach ($rows as $row) {
            $rowsByContactId[(int) $row['lead_id']] = [
                'user_id'    => (int) $row['user_id'],
                'user_name'  => (string) $row['user_name'],
                'bundle'     => (string) $row['bundle'],
                'object'     => (string) $row['object'],
                'action'     => (string) $row['action'],
                'object_id'  => (int) $row['object_id'],
                'date_added' => (string) $row['date_added'],
                'properties' => json_decode((string) $row['properties'], true),
            ];
        }

        return $rowsByContactId;
    }
}
