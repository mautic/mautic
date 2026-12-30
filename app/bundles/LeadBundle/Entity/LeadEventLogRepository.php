<?php

namespace Mautic\LeadBundle\Entity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<LeadEventLog>
 */
class LeadEventLogRepository extends CommonRepository
{
    use TimelineTrait;

    public const INSERT_BATCH_SIZE = 20;

    /**
     * Returns paginator with failed rows.
     *
     * @param string $bundle
     * @param string $object
     *
     * @return Paginator
     */
    public function getFailedRows($importId, array $args = [], $bundle = 'lead', $object = 'import')
    {
        return $this->getSpecificRows($importId, 'failed', $args, $bundle, $object);
    }

    public function getEntities(array $args = [])
    {
        $entities = parent::getEntities($args);
        $entities = iterator_to_array($entities);

        foreach ($entities as $key => $row) {
            if (
                isset($row['properties']['error'])
                && preg_match('/SQLSTATE\[\w+\]: (.*)/', $row['properties']['error'], $matches)
            ) {
                $entities[$key]['properties']['error'] = $matches[1];
            }
        }

        return $entities;
    }

    /**
     * Returns paginator with specific type of rows.
     *
     * @param string $bundle
     * @param string $object
     *
     * @return Paginator
     */
    public function getSpecificRows($objectId, $action, array $args = [], $bundle = 'lead', $object = 'import')
    {
        return $this->getEntities(
            array_merge(
                [
                    'start'          => 0,
                    'limit'          => 100,
                    'orderBy'        => $this->getTableAlias().'.dateAdded',
                    'orderByDir'     => 'ASC',
                    'filter'         => [
                        'force' => [
                            [
                                'column' => $this->getTableAlias().'.bundle',
                                'expr'   => 'eq',
                                'value'  => $bundle,
                            ],
                            [
                                'column' => $this->getTableAlias().'.object',
                                'expr'   => 'eq',
                                'value'  => $object,
                            ],
                            [
                                'column' => $this->getTableAlias().'.action',
                                'expr'   => 'eq',
                                'value'  => $action,
                            ],
                            [
                                'column' => $this->getTableAlias().'.objectId',
                                'expr'   => 'eq',
                                'value'  => $objectId,
                            ],
                        ],
                    ],
                    'hydration_mode' => 'HYDRATE_ARRAY',
                ],
                $args
            )
        );
    }

    /**
     * @param ?string           $bundle
     * @param ?string           $object
     * @param array|string|null $actions
     *
     * @return array
     */
    public function getEvents(?Lead $contact = null, $bundle = null, $object = null, $actions = null, array $options = [])
    {
        $alias = $this->getTableAlias();
        $qb    = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('*')
            ->from(MAUTIC_TABLE_PREFIX.'lead_event_log', $alias);

        if ($contact) {
            $qb->andWhere($alias.'.lead_id = :lead')
                ->setParameter('lead', $contact->getId());
        }

        if ($bundle) {
            $qb->andWhere($alias.'.bundle = :bundle')
                ->setParameter('bundle', $bundle);
        }

        if ($object) {
            $qb->andWhere($alias.'.object = :object')
                ->setParameter('object', $object);
        }

        if ($actions) {
            if (is_array($actions)) {
                $qb->andWhere(
                    $qb->expr()->in($alias.'.action', ':actions')
                )
                    ->setParameter('actions', $actions, ArrayParameterType::STRING);
            } else {
                $qb->andWhere($alias.'.action = :action')
                    ->setParameter('action', $actions);
            }
        }

        if (!empty($options['search'])) {
            $qb->andWhere($qb->expr()->like('LOWER('.$alias.'.properties)', $qb->expr()->literal('%'.strtolower($options['search']).'%')));
        }

        return $this->getTimelineResults($qb, $options, $alias.'.action', $alias.'.date_added', [], ['date_added'], null, $alias.'.id');
    }

    /**
     * Updates lead ID (e.g. after a lead merge).
     *
     * @param int $fromLeadId
     * @param int $toLeadId
     */
    public function updateLead($fromLeadId, $toLeadId): void
    {
        $q = $this->_em->getConnection()->createQueryBuilder();
        $q->update(MAUTIC_TABLE_PREFIX.'lead_event_log')
            ->set('lead_id', (int) $toLeadId)
            ->where('lead_id = '.(int) $fromLeadId)
            ->executeStatement();
    }

    /**
     * Adds a copy of the timeline entry for each contact that still exists, and returns how many rows were added.
     * The entry's own contact is not used. A contact deleted in the meantime is skipped without an error.
     * Any other insert error is thrown.
     *
     * @param list<int> $contactIds
     */
    public function insertForContacts(LeadEventLog $entry, array $contactIds): int
    {
        $entryValues = [
            'userId'     => $entry->getUserId(),
            'userName'   => $entry->getUserName(),
            'bundle'     => $entry->getBundle(),
            'object'     => $entry->getObject(),
            'action'     => $entry->getAction(),
            'objectId'   => $entry->getObjectId(),
            'dateAdded'  => $entry->getDateAdded(),
            'properties' => $entry->getProperties(),
        ];
        $entryTypes = [
            'userId'     => Types::INTEGER,
            'userName'   => Types::STRING,
            'bundle'     => Types::STRING,
            'object'     => Types::STRING,
            'action'     => Types::STRING,
            'objectId'   => Types::INTEGER,
            'dateAdded'  => Types::DATETIME_MUTABLE,
            'properties' => Types::JSON,
        ];
        $addedCount = 0;

        foreach (array_chunk($contactIds, self::INSERT_BATCH_SIZE) as $contactIdChunk) {
            try {
                $addedCount += $this->insertRows($entryValues, $entryTypes, $contactIdChunk);
            } catch (ForeignKeyConstraintViolationException) {
                $addedCount += $this->insertRowsOneByOne($entryValues, $entryTypes, $contactIdChunk);
            }
        }

        return $addedCount;
    }

    /**
     * Adds one row with the entry's values for each contact in a single statement, and returns how many rows were added.
     * A contact that no longer exists makes the whole statement fail.
     *
     * @param array<string, mixed>  $entryValues
     * @param array<string, string> $entryTypes
     * @param list<int>             $contactIds
     */
    private function insertRows(array $entryValues, array $entryTypes, array $contactIds): int
    {
        $rows           = [];
        $parameters     = $entryValues;
        $parameterTypes = $entryTypes;

        foreach ($contactIds as $index => $contactId) {
            $rows[]                              = "(:contactId{$index}, :userId, :userName, :bundle, :object, :action, :objectId, :dateAdded, :properties)";
            $parameters["contactId{$index}"]     = $contactId;
            $parameterTypes["contactId{$index}"] = Types::INTEGER;
        }

        return (int) $this->getEntityManager()->getConnection()->executeStatement(
            "INSERT INTO {$this->getTableName()} (lead_id, user_id, user_name, bundle, object, action, object_id, date_added, properties) VALUES ".implode(', ', $rows),
            $parameters,
            $parameterTypes
        );
    }

    /**
     * Adds the rows one contact at a time, skipping a contact that no longer exists, and returns how many rows were added.
     *
     * @param array<string, mixed>  $entryValues
     * @param array<string, string> $entryTypes
     * @param list<int>             $contactIds
     */
    private function insertRowsOneByOne(array $entryValues, array $entryTypes, array $contactIds): int
    {
        $addedCount = 0;

        foreach ($contactIds as $contactId) {
            $addedCount += $this->insertRowIfContactExists($entryValues, $entryTypes, $contactId);
        }

        return $addedCount;
    }

    /**
     * Adds the row for one contact, and returns 1 when it was added or 0 when the contact no longer exists.
     *
     * @param array<string, mixed>  $entryValues
     * @param array<string, string> $entryTypes
     */
    private function insertRowIfContactExists(array $entryValues, array $entryTypes, int $contactId): int
    {
        try {
            return $this->insertRows($entryValues, $entryTypes, [$contactId]);
        } catch (ForeignKeyConstraintViolationException) {
            return 0;
        }
    }

    /**
     * Defines default table alias for lead_event_log table.
     */
    public function getTableAlias(): string
    {
        return 'lel';
    }
}
