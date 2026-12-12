<?php

namespace Mautic\LeadBundle\Entity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<ListLead>
 */
class ListLeadRepository extends CommonRepository
{
    public const DELETE_BATCH_SIZE = 5000;

    /**
     * Updates lead ID (e.g. after a lead merge).
     */
    public function updateLead($fromLeadId, $toLeadId): void
    {
        // First check to ensure the $toLead doesn't already exist
        $results = $this->_em->getConnection()->createQueryBuilder()
            ->select('l.leadlist_id')
            ->from(MAUTIC_TABLE_PREFIX.'lead_lists_leads', 'l')
            ->where('l.lead_id = '.$toLeadId)
            ->executeQuery()
            ->fetchAllAssociative();

        $lists = [];
        foreach ($results as $r) {
            $lists[] = $r['leadlist_id'];
        }

        $q = $this->_em->getConnection()->createQueryBuilder();
        $q->update(MAUTIC_TABLE_PREFIX.'lead_lists_leads')
            ->set('lead_id', (int) $toLeadId)
            ->where('lead_id = '.(int) $fromLeadId);

        if ([] !== $lists) {
            $q->andWhere(
                $q->expr()->notIn('leadlist_id', ':ids')
            )
                ->setParameter('ids', $lists, ArrayParameterType::INTEGER)
                ->executeStatement();

            // Delete remaining leads as the new lead already belongs
            $this->_em->getConnection()->createQueryBuilder()
                ->delete(MAUTIC_TABLE_PREFIX.'lead_lists_leads')
                ->where('lead_id = '.(int) $fromLeadId)
                ->executeStatement();
        } else {
            $q->executeStatement();
        }
    }

    /**
     * Adds the contact to the segment as a member found by the segment filters, and returns whether a row was added.
     * No row is added, and no error is thrown, when the contact or the segment no longer exists or the contact is a member already.
     * Any other error is thrown.
     */
    public function insertMember(int $segmentId, int $contactId, \DateTime $dateAdded): bool
    {
        $table = $this->getTableName();

        try {
            return 1 === $this->getEntityManager()->getConnection()->executeStatement(
                "INSERT INTO {$table} (leadlist_id, lead_id, date_added, manually_removed, manually_added) VALUES (:segmentId, :contactId, :dateAdded, :false, :false)",
                ['segmentId' => $segmentId, 'contactId' => $contactId, 'dateAdded' => $dateAdded, 'false' => false],
                ['segmentId' => Types::INTEGER, 'contactId' => Types::INTEGER, 'dateAdded' => Types::DATETIME_MUTABLE, 'false' => Types::BOOLEAN]
            );
        } catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException|\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            return false;
        }
    }

    /**
     * @param mixed[] $filters
     */
    public function getContactsCountBySegment(int $segmentId, array $filters = []): int
    {
        $qb = $this->createQueryBuilder('ll');
        $qb->select('count(ll.list) as count')
            ->where('ll.list = :segmentId')
            ->setParameter('segmentId', $segmentId);

        foreach ($filters as $colName => $val) {
            $entityFieldName = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $colName))));
            $qb->andWhere(sprintf('ll.%s=:%s', $entityFieldName, $entityFieldName));
            $qb->setParameter($entityFieldName, $val);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function deleteAnonymousContacts(): int
    {
        $conn           = $this->getEntityManager()->getConnection();
        $tableName      = $this->getTableName();
        $leadsTableName = MAUTIC_TABLE_PREFIX.'leads';
        $tempTableName  = 'to_delete';
        $conn->executeQuery(sprintf('DROP TEMPORARY TABLE IF EXISTS %s', $tempTableName));
        $conn->executeQuery(sprintf('CREATE TEMPORARY TABLE %s select lll.leadlist_id, lll.lead_id from %s lll join %s l on l.id = lll.lead_id where l.date_identified is null;', $tempTableName, $tableName, $leadsTableName));
        $deleteQuery       = sprintf('DELETE lll FROM %s lll JOIN (SELECT leadlist_id, lead_id FROM %s LIMIT %d) d USING (leadlist_id, lead_id); ', $tableName, $tempTableName, self::DELETE_BATCH_SIZE);
        $deletedRecordCount= 0;
        while ($deletedRows = $conn->executeQuery($deleteQuery)->rowCount()) {
            $deletedRecordCount += $deletedRows;
        }

        return $deletedRecordCount;
    }

    public function removeLeadsByListId(int $listId): void
    {
        $table_name = MAUTIC_TABLE_PREFIX.'lead_lists_leads';
        $conn       = $this->getEntityManager()->getConnection();
        do {
            $deletedRows = $conn->executeStatement(
                "DELETE FROM {$table_name} WHERE leadlist_id = :listId LIMIT ".self::DELETE_BATCH_SIZE,
                ['listId' => $listId]
            );
        } while ($deletedRows > 0);
    }

    /**
     * Removes the contact from the segment unless it was manually added, and returns whether a row was deleted.
     * Nothing is deleted, and no error is thrown, when the contact is no longer a member of the segment.
     */
    public function deleteMember(int $segmentId, int $contactId): bool
    {
        $table = $this->getTableName();

        return 1 === $this->getEntityManager()->getConnection()->executeStatement(
            "DELETE FROM {$table} WHERE leadlist_id = :segmentId AND lead_id = :contactId AND manually_added = :false",
            ['segmentId' => $segmentId, 'contactId' => $contactId, 'false' => false],
            ['segmentId' => Types::INTEGER, 'contactId' => Types::INTEGER, 'false' => Types::BOOLEAN]
        );
    }
}
