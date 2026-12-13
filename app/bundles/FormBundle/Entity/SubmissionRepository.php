<?php

namespace Mautic\FormBundle\Entity;

use Doctrine\Common\Collections\Order;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\QueryBuilder;
use Mautic\CoreBundle\Doctrine\Query\QueryBuilder as TrackingQueryBuilder;
use Mautic\CoreBundle\Doctrine\ReservedWords;
use Mautic\CoreBundle\Doctrine\Schema\AssetName;
use Mautic\CoreBundle\Entity\CommonRepository;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\LeadBundle\Entity\TimelineTrait;
use Mautic\PageBundle\Entity\Page;

/**
 * @extends CommonRepository<Submission>
 */
final class SubmissionRepository extends CommonRepository
{
    use TimelineTrait;

    /**
     * @param Submission $entity
     */
    public function saveEntity(object $entity, bool $flush = true): void
    {
        parent::saveEntity($entity, $flush);

        // add the results
        $results                  = $entity->getResults();
        $results['submission_id'] = $entity->getId();
        $form                     = $entity->getForm();
        $results['form_id']       = $form->getId();

        if (!empty($results)) {
            // Check that alias is SQL safe since it will be used for the column name
            $databasePlatform = $this->getEntityManager()->getConnection()->getDatabasePlatform();
            foreach ($results as $alias => $value) {
                if (ReservedWords::isReserved($alias)) {
                    $results[$databasePlatform->quoteSingleIdentifier($alias)] = $value;
                    unset($results[$alias]);
                }
            }

            $this->getEntityManager()->getConnection()->insert($this->getResultsTableName($form->getId(), $form->getAlias()), $results);
        }
    }

    /**
     * @param array<string, mixed> $args
     */
    public function getEntities(array $args = []): iterable
    {
        /** @var Form $form */
        $form = $args['form'];

        // DBAL
        $viewOnlyFields = $args['viewOnlyFields'] ?? [];
        if (empty($viewOnlyFields)) {
            $viewOnlyFields = ['button', 'freetext', 'freehtml', 'pagebreak', 'captcha'];
        }

        // Get the list of custom fields
        $fq = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $fq->select('f.id, f.label, f.alias, f.type')
            ->from(MAUTIC_TABLE_PREFIX.'form_fields', 'f')
            ->where('f.form_id = '.$form->getId())
            ->andWhere(
                $fq->expr()->notIn('f.type', ':types'),
                $fq->expr()->eq('f.save_result', ':saveResult')
            )
            ->orderBy('f.field_order, f.id', 'ASC')
            ->setParameter('saveResult', true)
            ->setParameter('types', $viewOnlyFields, ArrayParameterType::STRING);

        $results = $fq->executeQuery()->fetchAllAssociative();

        $fields = [];
        foreach ($results as $r) {
            $fields[$r['alias']] = $r;
        }
        unset($results);
        $fieldAliases = array_keys($fields);

        $dq = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $dq->select('count(r.submission_id) as count')
            ->from($this->getResultsTableName($form->getId(), $form->getAlias()), 'r')
            ->innerJoin('r', MAUTIC_TABLE_PREFIX.'form_submissions', 's', 'r.submission_id = s.id')
            ->leftJoin('s', MAUTIC_TABLE_PREFIX.'ip_addresses', 'i', 's.ip_id = i.id')
            ->where('r.form_id = '.$form->getId());

        $this->buildWhereClause($dq, $args);

        // get a total count
        $result  = $dq->executeQuery()->fetchAllAssociative();
        $total   = $result[0]['count'];

        // now get the actual paginated results
        $this->buildOrderByClause($dq, $args);
        $this->buildLimiterClauses($dq, $args);

        $databasePlatform = $this->getEntityManager()->getConnection()->getDatabasePlatform();
        // Quote reserved keywords in field aliases
        $fieldAliases = array_map($databasePlatform->quoteSingleIdentifier(...), $fieldAliases);

        $fieldAliasSql = ([] !== $fieldAliases) ? ', r.'.implode(',r.', $fieldAliases) : '';
        $dq->select('r.submission_id, s.date_submitted as dateSubmitted, s.lead_id as leadId, s.referer, i.ip_address as ipAddress'.$fieldAliasSql);
        $results = $dq->executeQuery()->fetchAllAssociative();

        // loop over results to put form submission results in something that can be assigned to the entities
        $values         = [];
        $flattenResults = !empty($args['flatten_results']);
        foreach ($results as &$result) {
            $submissionId = $result['submission_id'];
            unset($result['submission_id']);

            $values[$submissionId] = [];
            foreach ($result as $k => $r) {
                if (isset($fields[$k])) {
                    if ($flattenResults) {
                        $values[$submissionId][$k] = $r;
                    } else {
                        $values[$submissionId][$k]          = $fields[$k];
                        $values[$submissionId][$k]['value'] = $r;
                    }
                }
            }
            $result['id']      =     $submissionId;
            $result['results'] = $values[$submissionId];
        }

        if (empty($args['simpleResults'])) {
            // get an array of IDs for ORM query
            $ids = array_keys($values);

            if (count($ids)) {
                // ORM

                // build the order by id since the order was applied above
                // unfortunately, can't use MySQL's FIELD function since we have to be cross-platform
                $order = '(CASE';
                foreach ($ids as $count => $id) {
                    $order .= ' WHEN s.id = '.$id.' THEN '.$count;
                    ++$count;
                }
                $order .= ' ELSE '.$count.' END) AS HIDDEN ORD';

                // ORM - generates lead entities
                $returnEntities = !empty($args['return_entities']);
                $leadSelect     = $returnEntities ? 'l' : 'partial l.{id}';
                $q              = $this
                    ->createQueryBuilder('s');
                $q->select('s, p, i,'.$leadSelect.','.$order)
                    ->leftJoin('s.ipAddress', 'i')
                    ->leftJoin('s.page', 'p')
                    ->leftJoin('s.lead', 'l');

                // only pull the submissions as filtered via DBAL
                $q->where(
                    $q->expr()->in('s.id', ':ids')
                )->setParameter('ids', $ids);

                $q->orderBy('ORD', Order::Ascending->value);
                $results = $returnEntities ? $q->getQuery()->getResult() : $q->getQuery()->getArrayResult();

                foreach ($results as &$r) {
                    if ($r instanceof Submission) {
                        $r->setResults($values[$r->getId()]);
                    } else {
                        $r['results'] = $values[$r['id']];
                    }
                }
            }
        }

        return (!empty($args['withTotalCount'])) ?
            [
                'count'   => $total,
                'results' => $results,
            ] : $results;
    }

    /**
     * @param int $id
     */
    public function getEntity($id = 0): ?Submission
    {
        $entity = parent::getEntity($id);

        if (null != $entity) {
            $form = $entity->getForm();

            // use DBAL to get entity fields
            $q = $this->getEntityManager()->getConnection()->createQueryBuilder();
            $q->select('*')
                ->from($this->getResultsTableName($form->getId(), $form->getAlias()), 'r')
                ->where('r.submission_id = :id')
                ->setParameter('id', $id);
            $results = $q->executeQuery()->fetchAllAssociative();

            if ($results !== []) {
                unset($results[0]['submission_id']);
                $entity->setResults($results[0]);
            }
        }

        return $entity;
    }

    /**
     * Get all submissions that derive from a landing page.
     *
     * @param array<mixed> $args
     *
     * @return array{count: int, results: list<array<string, mixed>>}
     */
    public function getEntitiesByPage(array $args = []): array
    {
        /** @var Page $activePage */
        $activePage = $args['activePage'];

        $dq = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $dq->select('count(s.id) as count')
            ->from(MAUTIC_TABLE_PREFIX.'form_submissions', 's')
            ->innerJoin('s', MAUTIC_TABLE_PREFIX.'pages', 'p', 's.page_id = p.id')
            ->leftJoin('s', MAUTIC_TABLE_PREFIX.'ip_addresses', 'i', 's.ip_id = i.id')
            ->where($dq->expr()->eq('s.page_id', ':page'))
            ->setParameter('page', $activePage->getId());

        $this->buildWhereClause($dq, $args);

        // get a total count
        $result = $dq->executeQuery()->fetchAllAssociative();

        $total  = $result[0]['count'];

        // now get the actual paginated results
        $this->buildOrderByClause($dq, $args);
        $this->buildLimiterClauses($dq, $args);

        $dq->select('s.id, s.date_submitted as dateSubmitted, s.lead_id as leadId, s.form_id as formId, s.referer, i.ip_address as ipAddress');
        $results = $dq->executeQuery()->fetchAllAssociative();

        return [
            'count'   => $total,
            'results' => $results,
        ];
    }

    /**
     * @param array<mixed> $filter
     */
    public function getFilterExpr(QueryBuilder|DbalQueryBuilder $q, array $filter, ?string $unique = null): array
    {
        if ('s.date_submitted' === $filter['column']) {
            $date       = new DateTimeHelper($filter['value'], 'Y-m-d')->toUtcString();
            $date1      = $this->generateRandomParameterName();
            $date2      = $this->generateRandomParameterName();
            $parameters = [$date1 => $date.' 00:00:00', $date2 => $date.' 23:59:59'];
            $expr       = $q->expr()->and(
                $q->expr()->gte('s.date_submitted', ":{$date1}"),
                $q->expr()->lte('s.date_submitted', ":{$date2}")
            );

            return [$expr, $parameters];
        }

        return parent::getFilterExpr($q, $filter);
    }

    protected function getDefaultOrder(): array
    {
        return [
            ['s.date_submitted', 'ASC'],
        ];
    }

    /**
     * Fetch the base submission data from the database.
     *
     * @param array<string, mixed> $options
     *
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function getSubmissions(array $options = []): array
    {
        $query = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $query->select('fs.id, f.name, fs.form_id, fs.page_id, fs.date_submitted AS "dateSubmitted", fs.lead_id')
            ->from(MAUTIC_TABLE_PREFIX.'form_submissions', 'fs')
            ->leftJoin('fs', MAUTIC_TABLE_PREFIX.'forms', 'f', 'f.id = fs.form_id');

        if (!empty($options['leadId'])) {
            $query->andWhere('fs.lead_id = :leadId')
                ->setParameter('leadId', $options['leadId']);
        }

        if (!empty($options['id'])) {
            $query->andWhere($query->expr()->eq('fs.form_id', ':id'))
            ->setParameter('id', $options['id']);
        }

        if (isset($options['search']) && $options['search']) {
            $query->andWhere(
                $query->expr()->like('f.name', ':search')
            )->setParameter('search', '%'.$options['search'].'%');
        }

        return $this->getTimelineResults($query, $options, 'f.name', 'fs.date_submitted', [], ['dateSubmitted'], null, 'fs.id');
    }

    /**
     * Get list of forms ordered by it's count.
     *
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function getTopReferrers(DbalQueryBuilder $query, int $limit = 10, int $offset = 0): array
    {
        $query->select('fs.referer, count(fs.referer) as sessions')
            ->groupBy('fs.referer')
            ->orderBy('sessions', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset);

        return $query->executeQuery()->fetchAllAssociative();
    }

    /**
     * Get list of forms ordered by it's count.
     *
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function getMostSubmitted(DbalQueryBuilder $query, int $limit = 10, int $offset = 0, string $column = 'fs.id', string $as = 'submissions'): array
    {
        $asSelect = ($as) ? ' as '.$as : '';

        $query->select('f.name as title, f.id, count(distinct '.$column.')'.$asSelect)
            ->groupBy('f.id, f.name')
            ->orderBy($as, 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset);

        return $query->executeQuery()->fetchAllAssociative();
    }

    /**
     * @param int|int[] $pageId
     *
     * @return mixed[]
     */
    public function getSubmissionCountsByPage(int|array $pageId, ?\DateTimeInterface $fromDate = null): array
    {
        $q = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $q->select('count(distinct(s.tracking_id)) as count, s.page_id as id, p.title as name, p.variant_hits as total')
            ->from(MAUTIC_TABLE_PREFIX.'form_submissions', 's')
            ->join('s', MAUTIC_TABLE_PREFIX.'pages', 'p', 's.page_id = p.id');

        if (is_array($pageId)) {
            $q->where($q->expr()->in('s.page_id', ':pageIds'))
                ->setParameter('pageIds', array_map(intval(...), $pageId), ArrayParameterType::INTEGER)
                ->groupBy('s.page_id, p.title, p.variant_hits');
        } else {
            $q->where($q->expr()->eq('s.page_id', ':page'))
                ->setParameter('page', (int) $pageId);
        }

        if (null != $fromDate) {
            $dh = new DateTimeHelper($fromDate);
            $q->andWhere($q->expr()->gte('s.date_submitted', ':date'))
                ->setParameter('date', $dh->toUtcString());
        }

        return $q->executeQuery()->fetchAllAssociative();
    }

    /**
     * Get submission count by email by linking emails that have been associated with a page hit that has the
     * same tracking ID as a form submission tracking ID and thus assumed happened in the same session.
     *
     * @param int|int[] $emailId
     * @return mixed[]
     */
    public function getSubmissionCountsByEmail(int|array $emailId, ?\DateTimeInterface $fromDate = null): array
    {
        // link email to page hit tracking id to form submission tracking id
        $q = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $q->select('count(distinct(s.tracking_id)) as count, e.id, e.subject as name, e.variant_sent_count as total')
            ->from(MAUTIC_TABLE_PREFIX.'form_submissions', 's')
            ->join('s', MAUTIC_TABLE_PREFIX.'page_hits', 'h', 's.tracking_id = h.tracking_id')
            ->join('h', MAUTIC_TABLE_PREFIX.'emails', 'e', 'h.email_id = e.id');

        if (is_array($emailId)) {
            $q->where($q->expr()->in('e.id', ':ids'))
                ->setParameter('ids', array_map(intval(...), $emailId), ArrayParameterType::INTEGER)
                ->groupBy('e.id, e.subject, e.variant_sent_count');
        } else {
            $q->where($q->expr()->eq('e.id', ':id'))
                ->setParameter('id', (int) $emailId);
        }

        if (null != $fromDate) {
            $dh = new DateTimeHelper($fromDate);
            $q->andWhere($q->expr()->gte('s.date_submitted', ':date'))
                ->setParameter('date', $dh->toUtcString());
        }

        return $q->executeQuery()->fetchAllAssociative();
    }

    /**
     * Updates lead ID (e.g. after a lead merge).
     */
    public function updateLead(int|string $fromLeadId, int|string $toLeadId): void
    {
        $q = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $q->update(MAUTIC_TABLE_PREFIX.'form_submissions')
            ->set('lead_id', (int) $toLeadId)
            ->where('lead_id = '.(int) $fromLeadId)
            ->executeStatement();
    }

    /**
     * Validates that an array of submission IDs belong to a specific form.
     *
     * @param int[] $ids
     */
    public function validateSubmissions(array $ids, int $formId): array
    {
        $q = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $q->select('s.id')
            ->from(MAUTIC_TABLE_PREFIX.'form_submissions', 's')
            ->where(
                $q->expr()->and(
                    $q->expr()->eq('s.form_id', (string) ((int) $formId)),
                    $q->expr()->in('s.id', ':ids')
                )
            )
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER);

        $validIds = [];
        $results  = $q->executeQuery()->fetchAllAssociative();

        foreach ($results as $r) {
            $validIds[] = $r['id'];
        }

        return $validIds;
    }

    /**
     * Compare a form result value with defined value for defined lead.
     *
     * @param int         $lead         ID
     * @param int         $form         ID
     * @param string      $formAlias
     * @param int         $field        alias
     * @param string      $value        to compare with
     * @param string      $operatorExpr for WHERE clause
     * @param string|null $type
     */
    public function compareValue($lead, $form, $formAlias, $field, $value, $operatorExpr, $type = null): bool
    {
        // Modify operator
        switch ($operatorExpr) {
            case 'like':
            case 'notLike':
                $value = !str_contains($value, '%') ? '%'.$value.'%' : $value;
                break;
            case 'startsWith':
                $operatorExpr    = 'like';
                $value .= '%';
                break;
            case 'endsWith':
                $operatorExpr   = 'like';
                $value          = '%'.$value;
                break;
            case 'contains':
                $operatorExpr   = 'like';
                $value          = '%'.$value.'%';
                break;
        }

        // use DBAL to get entity fields
        $q = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $q->select('s.id')
            ->from($this->getResultsTableName($form, $formAlias), 'r')
            ->leftJoin('r', MAUTIC_TABLE_PREFIX.'form_submissions', 's', 's.id = r.submission_id')
            ->where(
                $q->expr()->and(
                    $q->expr()->eq('s.lead_id', ':lead'),
                    $q->expr()->eq('s.form_id', ':form')
                )
            )
            ->setParameter('lead', (int) $lead)
            ->setParameter('form', (int) $form);

        match ($type) {
            'boolean', 'number' => $q->andWhere($q->expr()->{$operatorExpr}('r.'.$field, $value)),
            default => $q->andWhere($q->expr()->{$operatorExpr}('r.'.$field, ':value'))
                ->setParameter('value', $value),
        };

        $result = $q->executeQuery()->fetchAssociative();

        return !empty($result['id']);
    }

    public function getSubmissionCounts(Form $form): array|false
    {
        $query = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $query->select('COUNT(fs.id) AS `total`, COUNT(DISTINCT (fs.lead_id)) AS `unique`')
            ->from(MAUTIC_TABLE_PREFIX.'form_submissions', 'fs');
        $query->where($query->expr()->eq('fs.form_id', ':id'))
                ->setParameter('id', $form->getId());

        return $query->executeQuery()->fetchAssociative();
    }

    /**
     * Compile and return the form result table name.
     *
     * @param int    $formId
     * @param string $formAlias
     */
    public function getResultsTableName($formId, $formAlias): string
    {
        return MAUTIC_TABLE_PREFIX.'form_results_'.$formId.'_'.$formAlias;
    }

    public function getTableAlias(): string
    {
        return 'fs';
    }

    /**
     * @throws Exception
     */
    public function deleteFormResultsTableRecord(Submission $submission): void
    {
        $formId     = $submission->getForm()->getId();
        $formAlias  = $submission->getForm()->getAlias();

        $qb = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->delete($this->getResultsTableName($formId, $formAlias))
            ->where('submission_id = :submissionId')
            ->setParameter('submissionId', $submission->getId());

        $qb->executeStatement();
    }

    /**
     * @param array<int,string> $submissionIds
     *
     * @throws Exception
     */
    public function batchDeleteFormResultsTableRecord(array $submissionIds): void
    {
        if ([] !== $submissionIds) {
            $entity = $this->getEntity((int) $submissionIds[0]);
            $form   = $entity->getForm();

            $qb = $this->getEntityManager()->getConnection()->createQueryBuilder();
            $qb->delete($this->getResultsTableName($form->getId(), $form->getAlias()))
               ->where($qb->expr()->in('submission_id', $submissionIds));

            $qb->executeStatement();
        }
    }

    public function getOrphanSubmissionRecords(string $tableName, int $maxResults): TrackingQueryBuilder
    {
        $submissionTable =  MAUTIC_TABLE_PREFIX.'form_submissions';

        return $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('fr.submission_id')
            ->from($tableName, 'fr')
            ->leftJoin('fr', $submissionTable, 'fs', 'fs.id = fr.submission_id')
            ->where('fs.id is null')
            ->setMaxResults($maxResults);
    }

    /**
     * @param array<int,string> $inValidSubmissionIds
     *
     * @throws Exception
     */
    public function deleteOrphanSubmissionRecords(string $tableName, array $inValidSubmissionIds): void
    {
        $qb = $this->getEntityManager()->getConnection()->createQueryBuilder();

        $qb->delete($tableName)
            ->where($qb->expr()->in('submission_id', $inValidSubmissionIds))
            ->executeStatement();
    }

    public function recordDeletedContact(int $contactId): void
    {
        $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->update(MAUTIC_TABLE_PREFIX.'form_submissions')
            ->set('deleted_lead_id', ':contactId')
            ->where('lead_id = :contactId')
            ->setParameter('contactId', $contactId)
            ->executeStatement();
    }

    /**
     * @param int[] $excludedFormIds
     *
     * @return array<int, int> Form ID => number of submissions
     */
    public function countSubmissionsOfDeletedContactsByForm(?int $formId = null, array $excludedFormIds = []): array
    {
        return $this->countSubmissionsByForm(
            fn (DbalQueryBuilder $qb) => $this->whereSubmissionOfDeletedContact($qb, 'fs'),
            $formId,
            $excludedFormIds
        );
    }

    /**
     * @return array<int, int> Form ID => number of submissions
     */
    public function countSubmissionsSubmittedBeforeByForm(\DateTimeInterface $date): array
    {
        return $this->countSubmissionsByForm(fn (DbalQueryBuilder $qb) => $this->whereSubmittedBefore($qb, $date));
    }

    /**
     * @return int[]
     */
    public function getSubmissionIdsOfDeletedContacts(int $formId, int $limit, int $afterSubmissionId = 0): array
    {
        return $this->getSubmissionIds(
            fn (DbalQueryBuilder $qb) => $this->whereSubmissionOfDeletedContact($qb, 'fs'),
            $formId,
            $limit,
            $afterSubmissionId
        );
    }

    /**
     * @return int[]
     */
    public function getSubmissionIdsSubmittedBefore(int $formId, \DateTimeInterface $date, int $limit, int $afterSubmissionId = 0): array
    {
        return $this->getSubmissionIds(fn (DbalQueryBuilder $qb) => $this->whereSubmittedBefore($qb, $date), $formId, $limit, $afterSubmissionId);
    }

    /**
     * @param \Closure(DbalQueryBuilder): void $filter          Limits the submissions of the alias "fs"
     * @param int[]                            $excludedFormIds
     *
     * @return array<int, int> Form ID => number of submissions
     */
    private function countSubmissionsByForm(\Closure $filter, ?int $formId = null, array $excludedFormIds = []): array
    {
        $qb = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('fs.form_id', 'COUNT(fs.id) AS submission_count')
            ->from(MAUTIC_TABLE_PREFIX.'form_submissions', 'fs')
            ->groupBy('fs.form_id')
            ->orderBy('fs.form_id', 'ASC');

        $filter($qb);

        if (null !== $formId) {
            $qb->andWhere('fs.form_id = :formId')
                ->setParameter('formId', $formId);
        }

        if ([] !== $excludedFormIds) {
            $qb->andWhere('fs.form_id NOT IN (:excludedFormIds)')
                ->setParameter('excludedFormIds', $excludedFormIds, ArrayParameterType::INTEGER);
        }

        $counts = [];

        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $counts[(int) $row['form_id']] = (int) $row['submission_count'];
        }

        return $counts;
    }

    /**
     * @param \Closure(DbalQueryBuilder): void $filter Limits the submissions of the alias "fs"
     *
     * @return int[]
     */
    private function getSubmissionIds(\Closure $filter, int $formId, int $limit, int $afterSubmissionId): array
    {
        $qb = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('fs.id')
            ->from(MAUTIC_TABLE_PREFIX.'form_submissions', 'fs')
            ->where('fs.form_id = :formId')
            ->andWhere('fs.id > :afterSubmissionId')
            ->setParameter('formId', $formId)
            ->setParameter('afterSubmissionId', $afterSubmissionId)
            ->orderBy('fs.id', 'ASC')
            ->setMaxResults($limit);

        $filter($qb);

        return array_map(intval(...), $qb->executeQuery()->fetchFirstColumn());
    }

    private function whereSubmittedBefore(DbalQueryBuilder $qb, \DateTimeInterface $date): void
    {
        $qb->andWhere('fs.date_submitted < :submittedBefore')
            ->setParameter('submittedBefore', $date->format(DateTimeHelper::FORMAT_DB));
    }

    /**
     * @return string[]
     */
    public function getExistingResultsTableNames(): array
    {
        $tableNamePrefix = MAUTIC_TABLE_PREFIX.'form_results_';

        return array_values(array_filter(
            array_map(AssetName::fromName(...), $this->getEntityManager()->getConnection()->createSchemaManager()->introspectTableNames()),
            static fn (string $tableName): bool => str_starts_with($tableName, $tableNamePrefix)
        ));
    }

    /**
     * @param string[] $fieldAliases  Aliases of fields of type "file"
     * @param int[]    $submissionIds
     *
     * @return array<int, array<string, string>> Submission ID => [field alias => file name]
     */
    public function getUploadedFileNames(Form $form, array $fieldAliases, array $submissionIds): array
    {
        if ([] === $fieldAliases || [] === $submissionIds) {
            return [];
        }

        $connection       = $this->getEntityManager()->getConnection();
        $databasePlatform = $connection->getDatabasePlatform();
        $columns          = array_map(static fn (string $alias): string => 'r.'.$databasePlatform->quoteSingleIdentifier($alias), $fieldAliases);

        $rows = $connection->createQueryBuilder()
            ->select('r.submission_id', ...$columns)
            ->from($this->getResultsTableName($form->getId(), $form->getAlias()), 'r')
            ->where('r.submission_id IN (:submissionIds)')
            ->setParameter('submissionIds', $submissionIds, ArrayParameterType::INTEGER)
            ->executeQuery()
            ->fetchAllAssociative();

        $fileNames = [];

        foreach ($rows as $row) {
            foreach ($fieldAliases as $alias) {
                if (is_string($row[$alias] ?? null) && '' !== $row[$alias]) {
                    $fileNames[(int) $row['submission_id']][$alias] = $row[$alias];
                }
            }
        }

        return $fileNames;
    }

    /**
     * Stores the names the uploaded files of one submission have now.
     *
     * @param array<string, string|null> $fileNames Alias of a field of type "file" => file name, or null if the file does not exist anymore
     */
    public function updateUploadedFileNames(Form $form, int $submissionId, array $fileNames): void
    {
        if ([] === $fileNames) {
            return;
        }

        $connection       = $this->getEntityManager()->getConnection();
        $databasePlatform = $connection->getDatabasePlatform();
        $qb               = $connection->createQueryBuilder()
            ->update($this->getResultsTableName($form->getId(), $form->getAlias()))
            ->where('submission_id = :submissionId')
            ->setParameter('submissionId', $submissionId);

        foreach ($fileNames as $alias => $fileName) {
            $qb->set($databasePlatform->quoteSingleIdentifier($alias), $qb->createNamedParameter($fileName));
        }

        $qb->executeStatement();
    }

    /**
     * @param int[] $submissionIds
     */
    public function deleteSubmissionsOfDeletedContacts(Form $form, array $submissionIds, bool $resultsTableExists): int
    {
        return $this->deleteSubmissionsWithResults($form, $submissionIds, $resultsTableExists, true);
    }

    /**
     * Deletes the submissions and their form results records. The uploaded files must be deleted before.
     *
     * @param int[] $submissionIds
     */
    public function deleteSubmissions(Form $form, array $submissionIds, bool $resultsTableExists): int
    {
        return $this->deleteSubmissionsWithResults($form, $submissionIds, $resultsTableExists, false);
    }

    /**
     * @param int[] $submissionIds
     */
    private function deleteSubmissionsWithResults(Form $form, array $submissionIds, bool $resultsTableExists, bool $onlyOfDeletedContacts): int
    {
        if ([] === $submissionIds) {
            return 0;
        }

        $resultsTableName = $this->getResultsTableName($form->getId(), $form->getAlias());

        return (int) $this->getEntityManager()->getConnection()->transactional(
            function (Connection $connection) use ($form, $resultsTableName, $resultsTableExists, $submissionIds, $onlyOfDeletedContacts): int {
                if ($resultsTableExists) {
                    $connection->createQueryBuilder()
                        ->delete($resultsTableName)
                        ->where('submission_id IN (:submissionIds)')
                        ->setParameter('submissionIds', $submissionIds, ArrayParameterType::INTEGER)
                        ->executeStatement();
                }

                $qb = $connection->createQueryBuilder()
                    ->delete(MAUTIC_TABLE_PREFIX.'form_submissions')
                    ->where('id IN (:submissionIds)')
                    ->setParameter('submissionIds', $submissionIds, ArrayParameterType::INTEGER);

                if ($onlyOfDeletedContacts) {
                    $this->whereSubmissionOfDeletedContact($qb, MAUTIC_TABLE_PREFIX.'form_submissions');
                }

                $deleted = (int) $qb->executeStatement();

                if ($deleted > 0) {
                    // The SQL deletion skips SubmissionSubscriber::postRemove(), so the count for the submission limit is decreased in the same transaction
                    $connection->createQueryBuilder()
                        ->update(MAUTIC_TABLE_PREFIX.'forms')
                        ->set('submission_count', 'CASE WHEN submission_count > :deleted THEN submission_count - :deleted ELSE 0 END')
                        ->where('id = :formId')
                        ->setParameter('deleted', $deleted)
                        ->setParameter('formId', $form->getId())
                        ->executeStatement();
                }

                return $deleted;
            }
        );
    }

    /**
     * LeadSubscriber::onLeadPreDelete() records the contact in deleted_lead_id before the foreign key sets lead_id to NULL.
     * Submissions without this record are never deleted: they never had a contact, or their contact was deleted
     * before Mautic recorded deleted contacts, or without the contact model (for example by mautic:maintenance:cleanup).
     */
    private function whereSubmissionOfDeletedContact(DbalQueryBuilder $qb, string $submissionTable): void
    {
        $qb->andWhere($submissionTable.'.lead_id IS NULL')
            ->andWhere($submissionTable.'.deleted_lead_id IS NOT NULL');
    }
}
