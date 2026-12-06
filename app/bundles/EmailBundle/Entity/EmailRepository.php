<?php

namespace Mautic\EmailBundle\Entity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Mautic\ChannelBundle\Entity\MessageQueue;
use Mautic\CoreBundle\Entity\CommonRepository;
use Mautic\CoreBundle\Event\SearchCommandEvent;
use Mautic\CoreBundle\Event\SearchQueryEvent;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\CoreBundle\Helper\QueryBuilderManipulatorTrait;
use Mautic\EmailBundle\DTO\Repository\EmailPendingQueryOptions;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\ProjectBundle\Entity\ProjectRepositoryTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends CommonRepository<Email>
 */
class EmailRepository extends CommonRepository
{
    use ProjectRepositoryTrait;
    use QueryBuilderManipulatorTrait;

    protected EventDispatcherInterface $dispatcher;

    #[Required]
    public function autowireDispatcher(EventDispatcherInterface $dispatcher): void
    {
        $this->dispatcher = $dispatcher;
    }

    public const EMAILS_PREFIX        = 'e';

    public const DNC_PREFIX           = 'dnc';

    public const DNC_COUNT_PREFIX     = 'dnc_count';

    public const TRACKABLE_PREFIX     = 'tr';

    public const REDIRECT_PREFIX      = 'pr';

    /**
     * Get an array of do not email.
     *
     * @param array $leadIds
     */
    public function getDoNotEmailList($leadIds = []): array
    {
        $q = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $q->select('l.id, l.email')
            ->from(MAUTIC_TABLE_PREFIX.'lead_donotcontact', 'dnc')
            ->leftJoin('dnc', MAUTIC_TABLE_PREFIX.'leads', 'l', 'l.id = dnc.lead_id')
            ->where($q->expr()->eq('dnc.channel', $q->expr()->literal('email')))
            ->andWhere($q->expr()->neq('l.email', $q->expr()->literal('')));

        if ($leadIds) {
            $q->andWhere(
                $q->expr()->in('l.id', ':leadIds')
            )
            ->setParameter('leadIds', $leadIds, ArrayParameterType::INTEGER);
        }

        $results = $q->executeQuery()->fetchAllAssociative();

        $dnc = [];
        foreach ($results as $r) {
            $dnc[$r['id']] = strtolower($r['email']);
        }

        return $dnc;
    }

    /**
     * Check to see if an email is set as do not contact.
     *
     * @param string $email
     *
     * @return false|array{id: numeric-string, unsubscribed: bool, bounced: bool, manual: bool, comments: string}
     */
    public function checkDoNotEmail($email): false|array
    {
        $q = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $q->select('dnc.*')
            ->from(MAUTIC_TABLE_PREFIX.'lead_donotcontact', 'dnc')
            ->leftJoin('dnc', MAUTIC_TABLE_PREFIX.'leads', 'l', 'l.id = dnc.lead_id')
            ->where($q->expr()->eq('dnc.channel', $q->expr()->literal('email')))
            ->andWhere('l.email = :email')
            ->setParameter('email', $email);

        $results = $q->executeQuery()->fetchAllAssociative();

        $dnc     = count($results) ? $results[0] : null;

        if (null === $dnc) {
            return false;
        }

        $dnc['reason'] = (int) $dnc['reason'];

        return [
            'id'           => $dnc['id'],
            'unsubscribed' => (DoNotContact::UNSUBSCRIBED === $dnc['reason']),
            'bounced'      => (DoNotContact::BOUNCED === $dnc['reason']),
            'manual'       => (DoNotContact::MANUAL === $dnc['reason']),
            'comments'     => $dnc['comments'],
        ];
    }

    /**
     * Delete DNC row.
     *
     * @param int $id
     */
    public function deleteDoNotEmailEntry($id): void
    {
        $this->getEntityManager()->getConnection()->delete(MAUTIC_TABLE_PREFIX.'lead_donotcontact', ['id' => (int) $id]);
    }

    /**
     * Get a list of entities.
     *
     * @return Paginator
     */
    public function getEntities(array $args = [])
    {
        $q = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('e')
            ->from(Email::class, 'e', 'e.id');
        if (empty($args['iterable_mode'])) {
            $q->leftJoin('e.category', 'c');

            if (empty($args['ignoreListJoin']) && (!isset($args['email_type']) || 'list' == $args['email_type'])) {
                $q->leftJoin('e.lists', 'l');
            }
        }

        $args['qb'] = $q;

        return parent::getEntities($args);
    }

    /**
     * Get amounts of sent and read emails.
     *
     * @return array
     */
    public function getSentReadCount()
    {
        // Get entities
        $q = $this->getEntityManager()->createQueryBuilder();
        $q->select('SUM(e.sentCount) as sent_count, SUM(e.readCount) as read_count')
            ->from(Email::class, 'e');
        $results = $q->getQuery()->getSingleResult(Query::HYDRATE_ARRAY);

        if (!isset($results['sent_count'])) {
            $results['sent_count'] = 0;
        }
        if (!isset($results['read_count'])) {
            $results['read_count'] = 0;
        }

        return $results;
    }

    /**
     * Using an instance of EmailPendingQueryOptions is encouraged.
     *
     * @param int|EmailPendingQueryOptions $emailIdOrOptions
     * @param int[]|null                   $variantIds
     * @param int[]|null                   $listIds
     * @param bool                         $countOnly
     * @param int|null                     $limit
     * @param int|null                     $minContactId
     * @param int|null                     $maxContactId
     * @param bool                         $countWithMaxMin
     * @param \DateTime|null               $maxDate
     */
    public function getEmailPendingQuery(
        $emailIdOrOptions,
        $variantIds = null,
        $listIds = null,
        $countOnly = false,
        $limit = null,
        $minContactId = null,
        $maxContactId = null,
        $countWithMaxMin = false,
        $maxDate = null,
        ?int $maxThreads = null,
        ?int $threadId = null,
        ?\DateTimeInterface $sendStopDate = null,
    ): array|int|QueryBuilder {
        if ($emailIdOrOptions instanceof EmailPendingQueryOptions) {
            $emailId         = $emailIdOrOptions->getEmailId();
            $variantIds      = $emailIdOrOptions->getVariantIds();
            $listIds         = $emailIdOrOptions->getListIds();
            $countOnly       = $emailIdOrOptions->isCountOnly();
            $limit           = $emailIdOrOptions->getLimit();
            $minContactId    = $emailIdOrOptions->getMinContactId();
            $maxContactId    = $emailIdOrOptions->getMaxContactId();
            $countWithMaxMin = $emailIdOrOptions->isCountWithMaxMin();
            $maxDate         = $emailIdOrOptions->getMaxDate();
            $maxThreads      = $emailIdOrOptions->getMaxThreads();
            $threadId        = $emailIdOrOptions->getThreadId();
            $sendStopDate    = $emailIdOrOptions->getSendStopDate();
        } else {
            $emailId = $emailIdOrOptions;
        }

        // Do not include leads in the do not contact table
        $dncQb = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $dncQb->select('dnc.lead_id')
            ->from(MAUTIC_TABLE_PREFIX.'lead_donotcontact', 'dnc')
            ->where(
                $dncQb->expr()->and(
                    $dncQb->expr()->eq('dnc.lead_id', 'l.id'),
                    $dncQb->expr()->eq('dnc.channel', $dncQb->expr()->literal('email'))
                )
            );

        // Do not include contacts where the message is pending in the message queue
        $mqQb = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $mqQb->select('mq.lead_id')
            ->from(MAUTIC_TABLE_PREFIX.'message_queue', 'mq')
            ->where(
                $mqQb->expr()->and(
                    $mqQb->expr()->eq('mq.lead_id', 'l.id'),
                    $mqQb->expr()->neq('mq.status', $mqQb->expr()->literal(MessageQueue::STATUS_SENT)),
                    $mqQb->expr()->eq('mq.channel', $mqQb->expr()->literal('email'))
                )
            );

        // Do not include leads that have already been emailed
        $statQb = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $statQb->select('null')
            ->from(MAUTIC_TABLE_PREFIX.'email_stats', 'stat')
            ->where(
                $statQb->expr()->eq('stat.lead_id', 'l.id')
            );

        $statQb->andWhere($statQb->expr()->isNotNull('stat.lead_id'));

        if ($variantIds) {
            if (!in_array($emailId, $variantIds)) {
                $variantIds[] = (string) $emailId;
            }
            $statQb->andWhere($statQb->expr()->in('stat.email_id', ':variantIds'))
                ->setParameter('variantIds', $variantIds, ArrayParameterType::INTEGER);
            $mqQb->andWhere($mqQb->expr()->in('mq.channel_id', ':variantIds'))
                ->setParameter('variantIds', $variantIds, ArrayParameterType::INTEGER);
        } else {
            $statQb->andWhere($statQb->expr()->eq('stat.email_id', (int) $emailId));
            $mqQb->andWhere($mqQb->expr()->eq('mq.channel_id', (int) $emailId));
        }

        if ($emailIdOrOptions instanceof EmailPendingQueryOptions && $emailIdOrOptions->hasBoundedChecks() && $minContactId && is_numeric($minContactId)) {
            $dncQb->andWhere('dnc.lead_id >= :minContactId');
            $statQb->andWhere('stat.lead_id >= :minContactId');
            $mqQb->andWhere('mq.lead_id >= :minContactId');
        }

        // Only include those who belong to the associated lead lists
        if (null === $listIds) {
            // Get a list of lists associated with this email
            $lists = $this->getEntityManager()->getConnection()->createQueryBuilder()
                ->select('el.leadlist_id')
                ->from(MAUTIC_TABLE_PREFIX.'email_list_xref', 'el')
                ->where('el.email_id = '.(int) $emailId)
                ->executeQuery()
                ->fetchAllAssociative();

            $listIds = array_column($lists, 'leadlist_id');

            if ([] === $listIds) {
                // Prevent fatal error
                return ($countOnly) ? 0 : [];
            }
        } elseif (!is_array($listIds)) {
            $listIds = [$listIds];
        }

        // Main query
        $q = $this->getEntityManager()->getConnection()->createQueryBuilder();

        if ($countOnly) {
            $q->select('count(*) as count');
            if ($countWithMaxMin) {
                $q->addSelect('MIN(l.id) as min_id, MAX(l.id) as max_id');
            }
        } else {
            $q->select('l.*');
        }

        $q->from(MAUTIC_TABLE_PREFIX.'leads', 'l')
            ->andWhere(sprintf('l.id NOT IN (%s)', $dncQb->getSQL()))
            ->andWhere(sprintf('NOT EXISTS (%s)', $statQb->getSQL()))
            ->andWhere(sprintf('l.id NOT IN (%s)', $mqQb->getSQL()));

        if ($emailIdOrOptions instanceof EmailPendingQueryOptions && $emailIdOrOptions->isSegmentMembershipViaJoin()) {
            $this->emailPendingSegmentMembershipViaJoin($q, $listIds, $maxDate, $sendStopDate);
        } else {
            $this->emailPendingSegmentMembershipViaSubQuery($q, $listIds, $maxDate, $sendStopDate);
        }

        $this->copyParams($dncQb, $q);
        $this->copyParams($statQb, $q);
        $this->copyParams($mqQb, $q);

        $excludedListQb = $this->getExcludedListQuery((int) $emailId);

        if ($excludedListQb) {
            $q->andWhere(sprintf('l.id NOT IN (%s)', $excludedListQb->getSQL()));
            $this->copyParams($excludedListQb, $q);
        }

        // Do not include leads which are not subscribed to the category set for email.
        $unsubscribeLeadsQb = $this->getCategoryUnsubscribedLeadsQuery((int) $emailId);
        $q->andWhere(sprintf('l.id NOT IN (%s)', $unsubscribeLeadsQb->getSQL()));

        $q = $this->setMinMaxIds($q, 'l.id', $minContactId, $maxContactId);

        // Has an email
        $q->andWhere(
            $q->expr()->and(
                $q->expr()->isNotNull('l.email'),
                $q->expr()->neq('l.email', $q->expr()->literal(''))
            )
        );

        if ($threadId && $maxThreads) {
            if ($threadId <= $maxThreads) {
                $q->andWhere('MOD((l.id + :threadShift), :maxThreads) = 0')
                        ->setParameter('threadShift', $threadId - 1, ParameterType::INTEGER)
                        ->setParameter('maxThreads', $maxThreads, ParameterType::INTEGER);
            }
        }

        if (!empty($limit)) {
            $q->setFirstResult(0)
                ->setMaxResults($limit);
        }

        return $q;
    }

    /**
     * Useful to get next batch of contacts to send email to.
     *
     * Returns 0 if there are no rows.
     */
    public function getBatchMaxContactId(Email $email, int $minId, int $batchSize): int
    {
        $pq = $this->getEmailPendingQuery(
            (new EmailPendingQueryOptions($email->getId()))
                ->setVariantIds($email->getRelatedEntityIds())
                ->setSegmentMembershipViaJoin(true)
        );

        $pq->select('DISTINCT l.id');
        $pq->andWhere('l.id >= :minId');
        $pq->setParameter('minId', $minId);
        $pq->orderBy('l.id', 'ASC');
        $pq->setMaxResults($batchSize);

        $outerQb = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $outerQb->select('MAX(id)');
        $outerQb->from("({$pq->getSQL()})", 'subquery');
        $this->copyParams($pq, $outerQb);

        return (int) $outerQb->executeQuery()->fetchOne();
    }

    /**
     * @param int        $emailId
     * @param int[]|null $variantIds
     * @param int[]|null $listIds
     * @param bool       $countOnly
     * @param int|null   $limit
     * @param int|null   $minContactId
     * @param int|null   $maxContactId
     * @param bool       $countWithMaxMin
     *
     * @return array|int
     */
    public function getEmailPendingLeads(
        $emailId,
        $variantIds = null,
        $listIds = null,
        $countOnly = false,
        $limit = null,
        $minContactId = null,
        $maxContactId = null,
        $countWithMaxMin = false,
        ?int $maxThreads = null,
        ?int $threadId = null,
        ?\DateTimeInterface $sendStopDate = null,
    ) {
        $q = $this->getEmailPendingQuery(
            $emailId,
            $variantIds,
            $listIds,
            $countOnly,
            $limit,
            $minContactId,
            $maxContactId,
            $countWithMaxMin,
            null,
            $maxThreads,
            $threadId,
            $sendStopDate
        );

        if (!$q instanceof QueryBuilder) {
            return $q;
        }

        $results = $q->executeQuery()->fetchAllAssociative();

        if ($countOnly && $countWithMaxMin) {
            // returns array in format ['count' => #, ['min_id' => #, 'max_id' => #]]
            return $results[0];
        }
        if ($countOnly) {
            return (isset($results[0])) ? $results[0]['count'] : 0;
        }
        $leads = [];
        foreach ($results as $r) {
            $leads[$r['id']] = $r;
        }

        return $leads;
    }

    /**
     * Fetches the pending contacts of one segment in contact id order, from the lower bound of the options up.
     *
     * @param EmailPendingQueryOptions $options the email, variants, limit, contact id bounds and thread of the fetch
     * @param int                      $listId  the segment to fetch from
     *
     * @return array<int|string, array<string, mixed>> the pending contacts, keyed by contact id, in ascending id order
     */
    public function getSegmentPendingLeads(EmailPendingQueryOptions $options, int $listId): array
    {
        $leads = [];
        foreach ($this->getSegmentPendingQuery($options, $listId)->executeQuery()->fetchAllAssociative() as $row) {
            $leads[$row['id']] = $row;
        }

        return $leads;
    }

    /**
     * Builds the pending contacts query of one segment, read through the segment's index from the lower bound up.
     *
     * @param EmailPendingQueryOptions $options the email, variants, limit, contact id bounds and thread of the fetch
     * @param int                      $listId  the segment to fetch from
     *
     * @return QueryBuilder the query, ordered by contact id
     */
    private function getSegmentPendingQuery(EmailPendingQueryOptions $options, int $listId): QueryBuilder
    {
        $query = $this->getEmailPendingQuery(
            $options->setListIds([$listId])->setCountOnly(false)->setSegmentMembershipViaJoin(true)->setBoundedChecks(true)
        );
        \assert($query instanceof QueryBuilder);

        if (null !== $options->getMinContactId()) {
            $query->andWhere('ll.lead_id >= :segmentMinContactId')
                ->setParameter('segmentMinContactId', $options->getMinContactId(), ParameterType::INTEGER);
        }

        return $query->orderBy('ll.lead_id', 'ASC');
    }

    /**
     * Returns the highest contact id of a segment, members removed by hand included.
     *
     * @param int $listId the segment
     *
     * @return int the highest contact id, 0 for an empty segment
     */
    public function getSegmentMaxContactId(int $listId): int
    {
        return (int) $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('MAX(ll.lead_id)')
            ->from(MAUTIC_TABLE_PREFIX.'lead_lists_leads', 'll')
            ->where('ll.leadlist_id = :listId')
            ->setParameter('listId', $listId, ParameterType::INTEGER)
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * @param string|array<int|string> $search
     * @param int                      $limit
     * @param int                      $start
     * @param bool                     $viewOther
     * @param bool                     $topLevel
     * @param string|null              $emailType
     * @param int|null                 $variantParentId
     *
     * @return array
     */
    public function getEmailList($search = '', $limit = 10, $start = 0, $viewOther = false, $topLevel = false, $emailType = null, array $ignoreIds = [], $variantParentId = null)
    {
        $q = $this->createQueryBuilder('e');
        $q->select('partial e.{id, subject, name, language}');

        if (!empty($search)) {
            if (is_array($search)) {
                $search = array_map(intval(...), $search);
                $q->andWhere($q->expr()->in('e.id', ':search'))
                    ->setParameter('search', $search);
            } else {
                $q->andWhere(
                    $q->expr()->orX(
                        $q->expr()->like('e.name', ':search'),
                        $q->expr()->like('e.id', ':searchId')
                    )
                )
                    ->setParameter('search', "%{$search}%")
                    ->setParameter('searchId', $search);
            }
        }

        if (!$viewOther) {
            $q->andWhere($q->expr()->eq('e.createdBy', ':id'))
                ->setParameter('id', $this->currentUser->getId());
        }

        if ($topLevel) {
            if (true === $topLevel || '1' === $topLevel) {
                $topLevel = ['variant', 'translation'];
            } elseif (is_string($topLevel)) {
                $topLevel = [$topLevel];
            }

            foreach ($topLevel as $type) {
                match ($type) {
                    'variant'     => $q->andWhere($q->expr()->isNull('e.variantParent')),
                    'translation' => $q->andWhere($q->expr()->isNull('e.translationParent')),
                    default       => null,
                };
            }
        }

        if ($variantParentId) {
            $q->andWhere(
                $q->expr()->andX(
                    $q->expr()->eq('IDENTITY(e.variantParent)', (int) $variantParentId),
                    $q->expr()->eq('e.id', (int) $variantParentId)
                )
            );
        }

        if ([] !== $ignoreIds) {
            $q->andWhere($q->expr()->notIn('e.id', ':emailIds'))
                ->setParameter('emailIds', $ignoreIds);
        }

        if (!empty($emailType)) {
            $q->andWhere(
                $q->expr()->eq('e.emailType', $q->expr()->literal($emailType))
            );
        }

        $q->orderBy('e.name');

        if (!empty($limit)) {
            $q->setFirstResult($start)
                ->setMaxResults($limit);
        }

        return $q->getQuery()->getArrayResult();
    }

    /**
     * @return array<string, int>
     */
    public function getSentReadNotReadCount(QueryBuilder $queryBuilder): array
    {
        $queryBuilder->resetQueryPart('groupBy');
        $this->resetJoinsExceptDncCount($queryBuilder);

        $queryBuilder->select('SUM( e.sent_count) as sent_count, SUM( e.read_count) as read_count');
        $results = $queryBuilder->executeQuery()->fetchAssociative();

        if ($results) {
            $results['sent_count'] = (int) $results['sent_count'];
            $results['read_count'] = (int) $results['read_count'];
            $results['not_read']   = $results['sent_count'] - $results['read_count'];
        } else {
            $results             = [];
            $results['not_read'] = $results['sent_count'] = $results['read_count'] = 0;
        }

        return $results;
    }

    public function getUnsubscribedCount(QueryBuilder $queryBuilder): int
    {
        $this->resetJoinsExceptDncCount($queryBuilder);
        $this->addDNCTableForEmails($queryBuilder);
        $queryBuilder->select('e.id as email_id, dnc.lead_id');
        $queryBuilder->andWhere('dnc.reason='.DoNotContact::UNSUBSCRIBED);

        return $queryBuilder->executeQuery()->rowCount();
    }

    public function getUniqueClicks(QueryBuilder $queryBuilder): int
    {
        $this->addTrackableTablesForEmailStats($queryBuilder);
        $queryBuilder->select('SUM( tr.unique_hits) as `unique_clicks`');

        return (int) $queryBuilder->executeQuery()->fetchOne();
    }

    private function addTrackableTablesForEmailStats(QueryBuilder $qb): void
    {
        $trTable = MAUTIC_TABLE_PREFIX.'channel_url_trackables';
        $prTable = MAUTIC_TABLE_PREFIX.'page_redirects';

        if (!$this->isJoined($qb, $trTable, self::EMAILS_PREFIX, self::TRACKABLE_PREFIX)) {
            $qb->leftJoin(
                self::EMAILS_PREFIX,
                $trTable,
                self::TRACKABLE_PREFIX,
                'e.id = tr.channel_id AND tr.channel = \'email\''
            );
        }
        if (!$this->isJoined($qb, $prTable, self::TRACKABLE_PREFIX, self::REDIRECT_PREFIX)) {
            $qb->leftJoin(
                self::TRACKABLE_PREFIX,
                $prTable,
                self::REDIRECT_PREFIX,
                'tr.redirect_id = pr.id'
            );
        }
    }

    /**
     * Add the Do Not Contact table to the query builder.
     */
    private function addDNCTableForEmails(QueryBuilder $qb): void
    {
        $table = MAUTIC_TABLE_PREFIX.'lead_donotcontact';

        if (!$this->isJoined($qb, $table, self::EMAILS_PREFIX, self::DNC_PREFIX)) {
            $qb->leftJoin(
                self::EMAILS_PREFIX,
                $table,
                self::DNC_PREFIX,
                'e.id = dnc.channel_id AND dnc.channel=\'email\''
            );
        }
    }

    /**
     * Remove the report joins, but keep the per-email DNC counts. Report filters on DNC columns reference them.
     */
    private function resetJoinsExceptDncCount(QueryBuilder $qb): void
    {
        $dncCountJoins = array_filter(
            $qb->getQueryParts()['join'][self::EMAILS_PREFIX] ?? [],
            fn (array $join): bool => self::DNC_COUNT_PREFIX === $join['joinAlias']
        );

        $qb->resetQueryParts(['join']);

        foreach ($dncCountJoins as $join) {
            $qb->leftJoin(self::EMAILS_PREFIX, $join['joinTable'], $join['joinAlias'], $join['joinCondition']);
        }
    }

    private function isJoined(QueryBuilder $query, string $table, string $fromAlias, string $alias): bool
    {
        $joins = $query->getQueryParts()['join'][$fromAlias] ?? null;

        if (empty($joins)) {
            return false;
        }

        foreach ($joins as $join) {
            if ($join['joinTable'] == $table && $join['joinAlias'] == $alias) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \Doctrine\ORM\QueryBuilder|QueryBuilder $q
     * @param object                                  $filter
     *
     * @return array{0: mixed, 1: array<string, mixed>}
     */
    protected function addCatchAllWhereClause($q, $filter): array
    {
        return $this->addStandardCatchAllWhereClause($q, $filter, [
            'e.name',
            'e.subject',
        ]);
    }

    /**
     * @param \Doctrine\ORM\QueryBuilder|QueryBuilder $q
     * @param object                                  $filter
     *
     * @return array{0: mixed, 1: array<string, mixed>}
     */
    protected function addSearchCommandWhereClause($q, $filter): array
    {
        [$expr, $parameters] = $this->addStandardSearchCommandWhereClause($q, $filter);
        if ($expr) {
            return [$expr, $parameters];
        }

        [$expr, $parameters] = $this->dispatchAddSearchCommandWhereClause($q, $filter);
        if ($expr) {
            return [$expr, $parameters];
        }

        $command         = $filter->command;
        $unique          = $this->generateRandomParameterName();
        $returnParameter = false; // returning a parameter that is not used will lead to a Doctrine error
        $parameters      = [];

        switch ($command) {
            case $this->translator->trans('mautic.email.email.searchcommand.isexpired'):
            case $this->translator->trans('mautic.email.email.searchcommand.isexpired', [], null, 'en_US'):
                $expr = sprintf(
                    "(e.isPublished = :%1\$s AND e.publishDown IS NOT NULL AND e.publishDown <> '' AND e.publishDown < CURRENT_TIMESTAMP())",
                    $unique
                );
                $forceParameters = [$unique => true];
                break;
            case $this->translator->trans('mautic.email.email.searchcommand.ispending'):
            case $this->translator->trans('mautic.email.email.searchcommand.ispending', [], null, 'en_US'):
                $expr = sprintf(
                    "(e.isPublished = :%1\$s AND e.publishUp IS NOT NULL AND e.publishUp <> '' AND e.publishUp > CURRENT_TIMESTAMP())",
                    $unique
                );
                $forceParameters = [$unique => true];
                break;
            case $this->translator->trans('mautic.core.searchcommand.lang'):
                $langUnique      = $this->generateRandomParameterName();
                $langValue       = $filter->string.'_%';
                $forceParameters = [
                    $langUnique => $langValue,
                    $unique     => $filter->string,
                ];
                $expr            = '('.$q->expr()->eq('e.language', ":{$unique}").' OR '.$q->expr()->like('e.language', ":{$langUnique}").')';
                $returnParameter = true;
                break;
            case $this->translator->trans('mautic.email.email.searchcommand.triggered'):
            case $this->translator->trans('mautic.email.email.searchcommand.triggered', [], null, 'en_US'):
                $expr            = $q->expr()->eq('e.emailType', ":$unique");
                $forceParameters = [$unique => 'template'];
                break;
            case $this->translator->trans('mautic.email.email.searchcommand.segment'):
            case $this->translator->trans('mautic.email.email.searchcommand.segment', [], null, 'en_US'):
                $expr            = $q->expr()->eq('e.emailType', ":$unique");
                $forceParameters = [$unique => 'list'];
                break;
            case $this->translator->trans('mautic.project.searchcommand.name'):
            case $this->translator->trans('mautic.project.searchcommand.name', [], null, 'en_US'):
                return $this->handleProjectFilter(
                    $this->_em->getConnection()->createQueryBuilder(),
                    'email_id',
                    'email_projects_xref',
                    $this->getTableAlias(),
                    $filter->string,
                    $filter->not
                );
            case $this->translator->trans('mautic.core.searchcommand.name'):
            case $this->translator->trans('mautic.core.searchcommand.name', [], null, 'en_US'):
                $expr            = $q->expr()->like('e.name', ":$unique");
                $returnParameter = true;
                break;
            case $this->translator->trans('mautic.email.email.searchcommand.subject'):
            case $this->translator->trans('mautic.email.email.searchcommand.subject', [], null, 'en_US'):
                $expr            = $q->expr()->like('e.subject', ":$unique");
                $returnParameter = true;
                break;
        }

        if ($expr && $filter->not) {
            $expr = $q->expr()->not($expr);
        }

        if (!empty($forceParameters)) {
            $parameters = $forceParameters;
        } elseif ($returnParameter) {
            $string     = ($filter->strict) ? $filter->string : "%{$filter->string}%";
            $parameters = ["{$unique}" => $string];
        }

        return [$expr, $parameters];
    }

    /**
     * @return string[]
     */
    public function getSearchCommands(): array
    {
        $commands = [
            'mautic.core.searchcommand.ispublished',
            'mautic.core.searchcommand.isunpublished',
            'mautic.core.searchcommand.isuncategorized',
            'mautic.core.searchcommand.ismine',
            'mautic.core.searchcommand.name',
            'mautic.email.email.searchcommand.subject',
            'mautic.email.email.searchcommand.isexpired',
            'mautic.email.email.searchcommand.ispending',
            'mautic.core.searchcommand.category',
            'mautic.core.searchcommand.lang',
            'mautic.email.email.searchcommand.triggered',
            'mautic.email.email.searchcommand.segment',
            'mautic.project.searchcommand.name',
        ];

        $searchCommandEvent = new SearchCommandEvent($commands, 'email');
        $this->dispatcher->dispatch($searchCommandEvent);
        $commands = $searchCommandEvent->getCommands();

        return array_merge($commands, parent::getSearchCommands());
    }

    /**
     * @return array<array<string>>
     */
    protected function getDefaultOrder(): array
    {
        return [
            ['e.name', 'ASC'],
        ];
    }

    public function getTableAlias(): string
    {
        return 'e';
    }

    /**
     * Resets variant_start_date, variant_read_count, variant_sent_count.
     *
     * @param string[]|string|int $relatedIds
     * @param string              $date
     */
    public function resetVariants($relatedIds, $date): void
    {
        if (!is_array($relatedIds)) {
            $relatedIds = [(string) $relatedIds];
        }

        $qb = $this->getEntityManager()->getConnection()->createQueryBuilder();

        $qb->update(MAUTIC_TABLE_PREFIX.'emails')
            ->set('variant_read_count', 0)
            ->set('variant_sent_count', 0)
            ->set('variant_start_date', ':date')
            ->setParameter('date', $date)
            ->where(
                $qb->expr()->in('id', ':relatedIds')
            )
            ->setParameter('relatedIds', $relatedIds, ArrayParameterType::INTEGER)
            ->executeStatement();
    }

    /**
     * Clones email list cross-reference records and updates child emails to match the parent email.
     *
     * @param Email $entity the parent email entity
     */
    public function cloneFromParentToVariant(Email $entity): void
    {
        /** @var Email $parent */
        $parent    = $entity->getVariantParent() ?: $entity;
        $hasParent = $entity->getVariantParent() instanceof \Mautic\CoreBundle\Entity\VariantEntityInterface;

        if ($hasParent) {
            $entity->setPublishUp($parent->getPublishUp());
            $entity->setPublishDown($parent->getPublishDown());
            $entity->setIsPublished($parent->getIsPublished());
            $entity->setLists($parent->getLists()->toArray());
        } else {
            $variantsToUpdateFromParent = $entity->getVariantChildren()->toArray();
            foreach ($variantsToUpdateFromParent as $variant) {
                \assert($variant instanceof Email);
                $variant->setPublishUp($parent->getPublishUp());
                $variant->setPublishDown($parent->getPublishDown());
                $variant->setIsPublished($parent->getIsPublished());
                $variant->setLists(!empty($parent->getLists()) ? $parent->getLists()->toArray() : []);
            }
            $this->saveEntities($variantsToUpdateFromParent);
        }
    }

    public function upCountSent(int $id, int $increaseBy = 1, bool $variant = false): void
    {
        if ($increaseBy <= 0) {
            return;
        }

        $connection  = $this->getEntityManager()->getConnection();
        $updateQuery = $connection->createQueryBuilder()
            ->update(MAUTIC_TABLE_PREFIX.'emails')
            ->set('sent_count', 'sent_count + :increaseBy')
            ->where('id = :id');

        if ($variant) {
            $updateQuery->set('variant_sent_count', 'variant_sent_count + :increaseBy');
        }

        $updateQuery
            ->setParameter('increaseBy', $increaseBy)
            ->setParameter('id', $id);

        // Try to execute 3 times before throwing the exception
        $retrialLimit = 3;
        while ($retrialLimit >= 0) {
            try {
                $updateQuery->executeStatement();

                return;
            } catch (Exception $e) {
                --$retrialLimit;
                if (0 === $retrialLimit) {
                    throw $e;
                }
            }
        }
    }

    public function incrementRead(int $emailId, string $statId, bool $isVariant = false): void
    {
        $q = $this->getEntityManager()->getConnection()->createQueryBuilder();

        $subQuery = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('es.email_id')
            ->from(MAUTIC_TABLE_PREFIX.'email_stats', 'es')
            ->where('es.id = :statId')
            ->andWhere('es.is_read = 1');

        $q->update(MAUTIC_TABLE_PREFIX.'emails', 'e')
            ->set('read_count', 'read_count + 1')
            ->where(
                $q->expr()->and(
                    $q->expr()->eq('e.id', ':emailId'),
                    $q->expr()->notIn('e.id', $subQuery->getSQL())
                )
            )
            ->setParameter('emailId', $emailId)
            ->setParameter('statId', $statId);

        if ($isVariant) {
            $q->set('variant_read_count', 'variant_read_count + 1');
        }

        // Try to execute 3 times before throwing the exception
        $retrialLimit = 3;
        while ($retrialLimit >= 0) {
            try {
                $q->executeStatement();

                return;
            } catch (Exception $e) {
                --$retrialLimit;
                if (0 === $retrialLimit) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @return iterable<Email>
     */
    public function getPublishedBroadcastsIterable(?int $id = null, bool $allowNullForPublishedUp = false): iterable
    {
        return $this->getPublishedBroadcastsQuery($id, $allowNullForPublishedUp)->toIterable();
    }

    private function getPublishedBroadcastsQuery(?int $id = null, bool $allowNullForPublishedUp = false): Query
    {
        $qb   = $this->createQueryBuilder($this->getTableAlias());
        $expr = $this->getPublishedByDateOrmExpression($qb, null, true, true, $allowNullForPublishedUp);

        $expr->add(
            $qb->expr()->eq($this->getTableAlias().'.emailType', $qb->expr()->literal('list'))
        );

        // Translation children must not be broadcast independently. They are sent
        // by the parent's broadcast to the contacts with a matching preferred locale.
        $expr->add(
            $qb->expr()->isNull($this->getTableAlias().'.translationParent')
        );

        if (null !== $id && 0 !== $id) {
            $expr->add(
                $qb->expr()->eq($this->getTableAlias().'.id', (int) $id)
            );
        }
        $qb->where($expr);

        return $qb->getQuery();
    }

    /**
     * Set Max and/or Min ID where conditions to the query builder.
     *
     * @param int $minContactId
     * @param int $maxContactId
     */
    private function setMinMaxIds(QueryBuilder $q, string $column, $minContactId, $maxContactId): QueryBuilder
    {
        if ($minContactId && is_numeric($minContactId)) {
            $q->andWhere($column.' >= :minContactId');
            $q->setParameter('minContactId', $minContactId);
        }

        if ($maxContactId && is_numeric($maxContactId)) {
            $q->andWhere($column.' <= :maxContactId');
            $q->setParameter('maxContactId', $maxContactId);
        }

        return $q;
    }

    private function getCategoryUnsubscribedLeadsQuery(int $emailId): QueryBuilder
    {
        $qb = $this->getEntityManager()->getConnection()
            ->createQueryBuilder();

        return $qb->select('lc.lead_id')
            ->from(MAUTIC_TABLE_PREFIX.'lead_categories', 'lc')
            ->innerJoin('lc', MAUTIC_TABLE_PREFIX.'emails', 'e', 'e.category_id = lc.category_id')
            ->where($qb->expr()->eq('e.id', $emailId))
            ->andWhere('lc.manually_removed = 1');
    }

    /**
     * @return int[]
     */
    public function getSegmentEmailIdsByListId(int $listId): array
    {
        $connection = $this->getEntityManager()->getConnection();

        $includedIds = $connection->createQueryBuilder()
            ->select('DISTINCT xref.email_id')
            ->from(MAUTIC_TABLE_PREFIX.'email_list_xref', 'xref')
            ->innerJoin('xref', MAUTIC_TABLE_PREFIX.'emails', 'e', 'e.id = xref.email_id')
            ->where('xref.leadlist_id = :listId')
            ->andWhere("e.email_type = 'list'")
            ->setParameter('listId', $listId)
            ->fetchFirstColumn();

        $excludedIds = $connection->createQueryBuilder()
            ->select('DISTINCT excl.email_id')
            ->from(MAUTIC_TABLE_PREFIX.'email_list_excluded', 'excl')
            ->innerJoin('excl', MAUTIC_TABLE_PREFIX.'emails', 'e', 'e.id = excl.email_id')
            ->where('excl.leadlist_id = :listId')
            ->andWhere("e.email_type = 'list'")
            ->setParameter('listId', $listId)
            ->fetchFirstColumn();

        return array_values(array_unique(array_map(intval(...), [...$includedIds, ...$excludedIds])));
    }

    private function getExcludedListQuery(int $emailId): ?QueryBuilder
    {
        $connection = $this->getEntityManager()
            ->getConnection();
        $excludedListIds = $connection->createQueryBuilder()
            ->select('eel.leadlist_id')
            ->from(MAUTIC_TABLE_PREFIX.'email_list_excluded', 'eel')
            ->where('eel.email_id = :emailId')
            ->setParameter('emailId', $emailId)
            ->executeQuery()
            ->fetchFirstColumn();

        if (!$excludedListIds) {
            return null;
        }

        $queryBuilder = $connection->createQueryBuilder();
        $queryBuilder->select('ll.lead_id')
            /**
             * Uses FORCE INDEX to ensure the PRIMARY key (leadlist_id, lead_id) is used,
             * preventing full table scans on large lead_lists_leads tables.
             */
            ->from(MAUTIC_TABLE_PREFIX.'lead_lists_leads ll FORCE INDEX (`PRIMARY`)')
            ->where($queryBuilder->expr()->in('ll.leadlist_id', ':excludedListIds'))
            ->setParameter('excludedListIds', $excludedListIds, ArrayParameterType::INTEGER);

        return $queryBuilder;
    }

    /**
     * Gets emails with published variants.
     *
     * @return array<Email>
     */
    public function getPublishedEmailsWithVariant(): array
    {
        $qb   = $this->getEntityManager()->createQueryBuilder();
        $expr = $this->getPublishedByDateOrmExpression($qb, $this->getTableAlias());

        $qb->select($this->getTableAlias())
            ->from(Email::class, $this->getTableAlias())
            ->innerJoin(Email::class, 'v', Expr\Join::WITH, $qb->expr()->andX(
                $qb->expr()->eq($this->getTableAlias(), 'v.variantParent'),
                $qb->expr()->eq('v.isPublished', true)
            ))
            ->where($expr);

        return $qb->getQuery()->getResult();
    }

    /**
     * @param \Doctrine\ORM\QueryBuilder|QueryBuilder $query
     *
     * @return array<mixed>
     */
    private function dispatchAddSearchCommandWhereClause($query, object $filter): array
    {
        $searchQueryEvent = new SearchQueryEvent($filter, $query, $this->getTableAlias(), 'email');
        $this->dispatcher->dispatch($searchQueryEvent);

        return [$searchQueryEvent->getExpr(), $searchQueryEvent->getParameters()];
    }

    /**
     * @param \DateTimeInterface $maxDate
     * @param int[]|null         $listIds
     */
    private function emailPendingSegmentMembershipViaJoin(QueryBuilder $q, $listIds = null, $maxDate = null, ?\DateTimeInterface $sendStopDate = null): void
    {
        $q->join('l', MAUTIC_TABLE_PREFIX.'lead_lists_leads', 'll', $q->expr()->and(
            $q->expr()->eq('l.id', 'll.lead_id'),
            $q->expr()->in('ll.leadlist_id', ':listIds'),
            $q->expr()->eq('ll.manually_removed', '0')
        ));

        $this->emailPendingSegmentMembershipQueryApplyParameters($q, $listIds, $maxDate, $sendStopDate);
    }

    /**
     * @param \DateTimeInterface $maxDate
     * @param int[]|null         $listIds
     */
    private function emailPendingSegmentMembershipViaSubQuery(QueryBuilder $q, $listIds = null, $maxDate = null, ?\DateTimeInterface $sendStopDate = null): void
    {
        $subQuery = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $subQuery->select('ll.lead_id')
            ->from(MAUTIC_TABLE_PREFIX.'lead_lists_leads', 'll')
            ->where(
                $subQuery->expr()->and(
                    $subQuery->expr()->eq('ll.lead_id', 'l.id'),
                    $subQuery->expr()->in('ll.leadlist_id', ':listIds'),
                    $subQuery->expr()->eq('ll.manually_removed', '0')
                )
            );

        $this->emailPendingSegmentMembershipQueryApplyParameters($subQuery, $listIds, $maxDate, $sendStopDate);

        $q->andWhere(sprintf('l.id IN (%s)', $subQuery->getSQL()));

        $this->copyParams($subQuery, $q);
    }

    /**
     * @param \DateTimeInterface $maxDate
     * @param int[]|null         $listIds
     */
    private function emailPendingSegmentMembershipQueryApplyParameters(QueryBuilder $q, $listIds = null, $maxDate = null, ?\DateTimeInterface $sendStopDate = null): void
    {
        $q->setParameter('listIds', $listIds, ArrayParameterType::INTEGER);

        if (null !== $maxDate) {
            $q->andWhere($q->expr()->lte('ll.date_added', ':max_date'))
                ->setParameter('max_date', $maxDate, Types::DATETIME_MUTABLE);
        }

        if ($sendStopDate) {
            $q->andWhere($q->expr()->lt('ll.date_added', ':sendStopDate'))
                ->setParameter('sendStopDate', (new DateTimeHelper($sendStopDate))->toUtcString());
        }
    }
}
