<?php

namespace Mautic\LeadBundle\Entity;

use Doctrine\DBAL\ArrayParameterType;
use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<MergeRecord>
 */
class MergeRecordRepository extends CommonRepository
{
    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function wrapInTransaction(callable $callback): mixed
    {
        return $this->getEntityManager()->wrapInTransaction($callback);
    }

    /**
     * Locks the rows of both contacts until the transaction ends, in the order of their IDs, so merges that share a
     * contact wait for each other instead of ending in a deadlock.
     */
    public function lockContacts(Lead $winner, Lead $loser): void
    {
        $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM '.MAUTIC_TABLE_PREFIX.'leads WHERE id IN (?, ?) ORDER BY id FOR UPDATE',
            [$winner->getId(), $loser->getId()]
        );
    }

    /**
     * @return Lead|null
     */
    public function findMergedContact($id)
    {
        $record = $this->findOneBy(['mergedId' => (int) $id], ['dateAdded' => 'desc']);
        if ($record instanceof MergeRecord) {
            $contact = $record->getContact();

            // Clear these records from the EM so that subsequent fetches don't return deleted entities
            $this->getEntityManager()->detach($record);

            return $contact;
        }

        return null;
    }

    /**
     * Keep track of subseqent merges by cascading records to the latest lead that was merged into.
     */
    public function moveMergeRecord($fromId, $toId): void
    {
        $connection = $this->getEntityManager()->getConnection();
        $recordIds  = $connection->createQueryBuilder()
            ->select('id')
            ->from(MAUTIC_TABLE_PREFIX.'contact_merge_records')
            ->where('contact_id = '.(int) $fromId)
            ->executeQuery()
            ->fetchFirstColumn();

        if ([] === $recordIds) {
            return;
        }

        $connection->createQueryBuilder()
            ->update(MAUTIC_TABLE_PREFIX.'contact_merge_records')
            ->set('contact_id', (int) $toId)
            ->where('id IN (:recordIds)')
            ->setParameter('recordIds', $recordIds, ArrayParameterType::INTEGER)
            ->executeStatement();
    }
}
