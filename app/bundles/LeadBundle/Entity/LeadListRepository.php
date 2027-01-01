<?php

namespace Mautic\LeadBundle\Entity;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Query\ResultSetMapping;
use Mautic\CoreBundle\Entity\CommonRepository;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\CoreBundle\Helper\Serializer;
use Mautic\ProjectBundle\Entity\ProjectRepositoryTrait;
use Mautic\UserBundle\Entity\User;

/**
 * @extends CommonRepository<LeadList>
 */
final class LeadListRepository extends CommonRepository
{
    use ExpressionHelperTrait;
    use RegexTrait;
    use ProjectRepositoryTrait;

    public function getEntities(array $args = []): iterable
    {
        if (!isset($args['qb'])) {
            $q = $this->createQueryBuilder($this->getTableAlias(), $this->getTableAlias().'.id');
            $q->select($this->getTableAlias().', cat')
                ->leftJoin($this->getTableAlias().'.category', 'cat');
            $args['qb'] = $q;
        }

        return parent::getEntities($args);
    }

    private function getSingleEntity(int $id, bool $ignoreDeleted = true): ?LeadList
    {
        try {
            $q = $this
                ->createQueryBuilder('l');
            $q->where('l.id = :listId');
            if ($ignoreDeleted) {
                $q->andWhere($q->expr()->isNull($this->getTableAlias().'.deleted'));
            }

            return $q->setParameter('listId', $id)
                ->getQuery()
                ->getSingleResult();
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param int $id
     */
    public function getEntity($id = 0): ?LeadList
    {
        return $this->getSingleEntity($id);
    }

    public function getSoftDeletedEntity(int $id): ?LeadList
    {
        return $this->getSingleEntity($id, false);
    }

    /**
     * Get a list of lists.
     *
     * @param bool   $justPublished if false, returns all published and unpublished segments
     */
    public function getLists(?User $user = null, string $alias = '', string|int|null $id = '', bool $justPublished = true): array
    {
        $q = $this->createQueryBuilder('l', 'l.id');

        $q->select('partial l.{id, name, alias}');

        if ($justPublished) {
            $q->andWhere($q->expr()->eq('l.isPublished', ':true'))
                ->setParameter('true', true, 'boolean');
        }

        if ($user) {
            $q->andWhere($q->expr()->eq('l.isGlobal', ':true'));
            $q->orWhere('l.createdBy = :user');
            $q->setParameter('user', $user->getId());
        }

        if (!empty($alias)) {
            $q->andWhere('l.alias = :alias');
            $q->setParameter('alias', $alias);
        }

        if (!empty($id)) {
            $q->andWhere(
                $q->expr()->neq('l.id', $id)
            );
        }

        $q->andWhere($q->expr()->isNull($this->getTableAlias().'.deleted'));

        $q->orderBy('l.name');

        return $q->getQuery()->getArrayResult();
    }

    /**
     * Get lists for a specific lead.
     *
     * @param int|Lead[] $lead Lead ID or array of Leads
     * @return ($singleArrayHydration is true ? array<int, array<string, mixed>> : array<int, LeadList>)
     */
    public function getLeadLists($lead, bool $forList = false, bool $singleArrayHydration = false, bool $isPublic = false, bool $isPreferenceCenter = false): array
    {
        if (is_array($lead)) {
            $q = $this->createQueryBuilder('l', 'l.id');

            if ($forList) {
                $q->select('partial l.{id, alias, name}, partial il.{lead, list, dateAdded, manuallyAdded, manuallyRemoved}');
            } else {
                $q->select('l, partial lead.{id}');
            }

            $q->leftJoin('l.leads', 'il')
                ->leftJoin('il.lead', 'lead');

            $q->where(
                $q->expr()->andX(
                    $q->expr()->in('lead.id', ':leads'),
                    $q->expr()->in('il.manuallyRemoved', ':false')
                )
            )
                ->setParameter('leads', $lead)
                ->setParameter('false', false, 'boolean');

            if ($isPublic) {
                $q->andWhere($q->expr()->eq('l.isGlobal', ':isPublic'))
                    ->setParameter('isPublic', true, 'boolean');
            }
            if ($isPreferenceCenter) {
                $q->andWhere($q->expr()->eq('l.isPreferenceCenter', ':isPreferenceCenter'))
                    ->setParameter('isPreferenceCenter', true, 'boolean');
            }
            $result = $q->getQuery()->getArrayResult();
            $return = [];
            foreach ($result as $r) {
                foreach ($r['leads'] as $l) {
                    $return[$l['lead_id']][$r['id']] = $r;
                }
            }

            return $return;
        }
        $q = $this->createQueryBuilder('l', 'l.id');

        if ($forList) {
            $q->select('partial l.{id, alias, name}, partial il.{lead, list, dateAdded, manuallyAdded, manuallyRemoved}');
        } else {
            $q->select('l');
        }

        $q->leftJoin('l.leads', 'il');

        $q->where(
            $q->expr()->andX(
                $q->expr()->eq('IDENTITY(il.lead)', (int) $lead),
                $q->expr()->in('il.manuallyRemoved', ':false')
            )
        )
            ->setParameter('false', false, 'boolean');

        if ($isPublic) {
            $q->andWhere($q->expr()->eq('l.isGlobal', ':isPublic'))
                ->setParameter('isPublic', true, 'boolean');
        }

        if ($isPreferenceCenter) {
            $q->andWhere($q->expr()->eq('l.isPreferenceCenter', ':isPreferenceCenter'))
                ->setParameter('isPreferenceCenter', true, 'boolean');
        }

        return ($singleArrayHydration) ? $q->getQuery()->getArrayResult() : $q->getQuery()->getResult();
    }

    /**
     * @param int[]|null $ids
     */
    public function checkLeadSegmentsByIds(Lead $lead, ?array $ids): bool
    {
        if (empty($ids)) {
            return false;
        }

        $qb = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $qb->select('ll.leadlist_id')
            ->from(MAUTIC_TABLE_PREFIX.'lead_lists_leads', 'll')
            ->where(
                $qb->expr()->and(
                    $qb->expr()->in('ll.leadlist_id', ':ids'),
                    $qb->expr()->eq('ll.lead_id', ':leadId'),
                    $qb->expr()->eq('ll.manually_removed', '0')
                )
            )
            ->setParameter('leadId', $lead->getId())
            ->setParameter('ids', $ids, ArrayParameterType::INTEGER);

        return (bool) $qb->executeQuery()->fetchOne();
    }

    /**
     * Return a list of global lists.
     */
    public function getGlobalLists(): array
    {
        $q = $this->createQueryBuilder('l', 'l.id');

        $q->select('partial l.{id, name, alias}')
            ->where($q->expr()->eq('l.isPublished', 'true'))
            ->setParameter('true', true, 'boolean')
            ->andWhere($q->expr()->eq('l.isGlobal', ':true'))
            ->orderBy('l.name');

        return $q->getQuery()->getArrayResult();
    }

    /**
     * Return a list of global lists.
     *
     * @return array<int, array{
     *     id: int,
     *     name: string,
     *     publicName: string,
     *     alias: string
     *  }>
     */
    public function getPreferenceCenterList(): array
    {
        $q = $this->createQueryBuilder('l', 'l.id');

        $q->select('l.id, l.name, l.publicName, l.alias')
            ->where($q->expr()->eq('l.isPublished', ':published'))
            ->andWhere($q->expr()->eq('l.isPreferenceCenter', ':preferenceCenter'))
            ->setParameter('published', true)
            ->setParameter('preferenceCenter', true)
            ->orderBy('l.publicName')
            ->addOrderBy('l.id', 'ASC');

        return $q->getQuery()->getArrayResult();
    }

    /**
     * Get a count of leads that belong to the list.
     *
     * @param int|int[] $listIds
     *
     * @throws \Exception
     */
    public function getLeadCount($listIds): int|array
    {
        if (!is_array($listIds)) {
            $listIds = [$listIds];
        }

        $countListIds = count($listIds);

        // The index hint has to be folded into the alias as the FROM is built: DBAL 4
        // removed the query-part API that previously allowed rewriting it afterwards.
        $fromAlias = 1 === $countListIds
            ? sprintf('l USE INDEX (%s)', MAUTIC_TABLE_PREFIX.'manually_removed')
            : 'l';

        $q = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $q->select('count(l.lead_id) as thecount, l.leadlist_id')
            ->from(MAUTIC_TABLE_PREFIX.'lead_lists_leads', $fromAlias);

        if (1 === $countListIds) {
            $expression = $q->expr()->eq('l.leadlist_id', (string) $listIds[0]);
        } else {
            $expression = $q->expr()->in('l.leadlist_id', ':listIds');
            $q->setParameter('listIds', $listIds, ArrayParameterType::INTEGER);
        }

        $q->where(
            $expression,
            $q->expr()->eq('l.manually_removed', ':false')
        )
            ->setParameter('false', false, 'boolean')
            ->groupBy('l.leadlist_id');

        $result = $q->executeQuery()->fetchAllAssociative();

        $return = [];
        foreach ($result as $r) {
            $return[$r['leadlist_id']] = (int) $r['thecount'];
        }

        // Ensure lists without leads have a value
        foreach ($listIds as $l) {
            $return[$l] ??= 0;
        }

        return (1 === $countListIds) ? $return[$listIds[0]] : $return;
    }

    /**
     * @return array{total: int, manuallyAdded: int, filterAdded: int|null, manuallyRemoved: int}
     */
    public function getSegmentStatistics(int $listId, bool $includeFilterAdded): array
    {
        $queryBuilder = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $queryBuilder->select(
            'COUNT(l.lead_id) AS total_count',
            'COALESCE(SUM(CASE WHEN l.manually_added = :true THEN 1 ELSE 0 END), 0) AS manually_added_count'
        )
            ->from(MAUTIC_TABLE_PREFIX.'lead_lists_leads', 'l');

        if ($includeFilterAdded) {
            $queryBuilder->addSelect('COALESCE(SUM(CASE WHEN l.manually_added = :false THEN 1 ELSE 0 END), 0) AS filter_added_count');
        }

        $stats = $queryBuilder->where(
            $queryBuilder->expr()->eq('l.leadlist_id', ':listId'),
            $queryBuilder->expr()->eq('l.manually_removed', ':false')
        )
            ->setParameter('listId', $listId)
            ->setParameter('false', false, 'boolean')
            ->setParameter('true', true, 'boolean')
            ->executeQuery()
            ->fetchAssociative() ?: [];

        $removedQueryBuilder = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $manuallyRemoved     = (int) $removedQueryBuilder
            ->select('COUNT(l.lead_id)')
            ->from(MAUTIC_TABLE_PREFIX.'lead_lists_leads', 'l')
            ->where(
                $removedQueryBuilder->expr()->eq('l.leadlist_id', ':listId'),
                $removedQueryBuilder->expr()->eq('l.manually_removed', ':true')
            )
            ->setParameter('listId', $listId)
            ->setParameter('true', true, 'boolean')
            ->executeQuery()
            ->fetchOne();

        return [
            'total'           => (int) ($stats['total_count'] ?? 0),
            'manuallyAdded'   => (int) ($stats['manually_added_count'] ?? 0),
            'filterAdded'     => $includeFilterAdded ? (int) ($stats['filter_added_count'] ?? 0) : null,
            'manuallyRemoved' => $manuallyRemoved,
        ];
    }

    /**
     * @param mixed[] $filters
     */
    public function arrangeFilters(array $filters): array
    {
        $objectFilters = [];
        if ($filters === []) {
            $objectFilters['lead'][] = $filters;
        }
        foreach ($filters as $filter) {
            $object = $filter['object'] ?? 'lead';
            switch ($object) {
                case 'company':
                    $objectFilters['company'][] = $filter;
                    break;
                default:
                    $objectFilters['lead'][] = $filter;
                    break;
            }
        }

        return $objectFilters;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    protected function createFilterExpressionSubQuery(string $table, ?string $alias, ?string $column, mixed $value, array &$parameters, int|string|null $leadId = null, array $subQueryFilters = []): QueryBuilder
    {
        $subQb   = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $subExpr = [];

        foreach ($subQueryFilters as $subColumn => $subParameter) {
            $subExpr[] = $subQb->expr()->eq($subColumn, ":{$subParameter}");
        }

        if ('leads' !== $table) {
            $subExpr[] = $subQb->expr()->eq($alias.'.lead_id', 'l.id');
        }

        // Specific lead
        if (!empty($leadId)) {
            $columnName = ('leads' === $table) ? 'id' : 'lead_id';
            $subExpr[]  = $subQb->expr()->eq($alias.'.'.$columnName, $leadId);
        }

        if (null !== $value && !empty($column)) {
            $subFilterParamter = $this->generateRandomParameterName();
            $subFunc           = 'eq';
            if (is_array($value)) {
                $subFunc                        = 'in';
                $subExpr[]                      = $subQb->expr()->in(sprintf('%s.%s', $alias, $column), ":{$subFilterParamter}");
                $parameters[$subFilterParamter] = ['value' => $value, 'type' => ArrayParameterType::STRING];
            } else {
                $parameters[$subFilterParamter] = $value;
            }

            $subExpr = $subQb->expr()->{$subFunc}(sprintf('%s.%s', $alias, $column), ":{$subFilterParamter}");
        }

        $subQb->expr()->and(...$subExpr);

        $subQb->select('null')
            ->from(MAUTIC_TABLE_PREFIX.$table, $alias)
            ->where($subExpr);

        return $subQb;
    }

    protected function addCatchAllWhereClause(\Doctrine\ORM\QueryBuilder|QueryBuilder $queryBuilder, \stdClass $filter): array
    {
        return $this->addStandardCatchAllWhereClause(
            $queryBuilder,
            $filter,
            [
                'l.name',
                'l.alias',
            ]
        );
    }

    protected function addSearchCommandWhereClause(\Doctrine\ORM\QueryBuilder|QueryBuilder $queryBuilder, \stdClass $filter): array
    {
        [$expr, $parameters] = parent::addStandardSearchCommandWhereClause($queryBuilder, $filter);
        if ($expr) {
            return [$expr, $parameters];
        }

        $command         = $filter->command;
        $unique          = $this->generateRandomParameterName();
        $returnParameter = false; // returning a parameter that is not used will lead to a Doctrine error
        $forceParameters = [];

        switch ($command) {
            case $this->translator->trans('mautic.lead.list.searchcommand.isglobal'):
            case $this->translator->trans('mautic.lead.list.searchcommand.isglobal', [], null, 'en_US'):
                $expr            = $queryBuilder->expr()->eq('l.isGlobal', ":{$unique}");
                $forceParameters = [$unique => true];
                break;
            case $this->translator->trans('mautic.lead.list.searchcommand.dynamic'):
            case $this->translator->trans('mautic.lead.list.searchcommand.dynamic', [], null, 'en_US'):
                [$staticExpr, $forceParameters] = $this->getStaticSegmentExpression($queryBuilder);
                $expr                           = ($filter->not) ? $staticExpr : $this->negateExpression($queryBuilder, $staticExpr);
                break;
            case $this->translator->trans('mautic.lead.list.searchcommand.static'):
            case $this->translator->trans('mautic.lead.list.searchcommand.static', [], null, 'en_US'):
                [$expr, $forceParameters] = $this->getStaticSegmentExpression($queryBuilder);
                if ($filter->not) {
                    $expr = $this->negateExpression($queryBuilder, $expr);
                }
                break;
            case $this->translator->trans('mautic.lead.list.searchcommand.ispreference'):
            case $this->translator->trans('mautic.lead.list.searchcommand.ispreference', [], null, 'en_US'):
                $column          = $queryBuilder instanceof \Doctrine\ORM\QueryBuilder ? 'l.isPreferenceCenter' : 'l.is_preference_center';
                $expr            = $queryBuilder->expr()->eq($column, ":{$unique}");
                $forceParameters = [$unique => !$filter->not];
                break;
            case $this->translator->trans('mautic.core.searchcommand.name'):
            case $this->translator->trans('mautic.core.searchcommand.name', [], null, 'en_US'):
                $expr            = $queryBuilder->expr()->like('l.name', ':'.$unique);
                $returnParameter = true;
                break;
            case $this->translator->trans('mautic.lead.list.searchcommand.filters_field'):
            case $this->translator->trans('mautic.lead.list.searchcommand.filters_field', [], null, 'en_US'):
                $pattern         = sprintf('%%s:5:"field";s:%d:"%s"%%', strlen($filter->string), $filter->string);
                $expr            = $queryBuilder->expr()->like('l.filters', ':'.$unique);
                $forceParameters = [$unique => $pattern];
                break;
            case $this->translator->trans('mautic.project.searchcommand.name'):
            case $this->translator->trans('mautic.project.searchcommand.name', [], null, 'en_US'):
                return $this->handleProjectFilter(
                    $this->getEntityManager()->getConnection()->createQueryBuilder(),
                    'leadlist_id',
                    'lead_list_projects_xref',
                    'l',
                    $filter->string,
                    $filter->not
                );
        }

        if (!empty($forceParameters)) {
            $parameters = $forceParameters;
        } elseif ($returnParameter) {
            $string     = ($filter->strict) ? $filter->string : "%{$filter->string}%";
            $parameters = ["{$unique}" => $string];
        }

        return [
            $expr,
            $parameters,
        ];
    }

    private function negateExpression(\Doctrine\ORM\QueryBuilder|QueryBuilder $q, object|string $expr): object|string
    {
        if ($q instanceof \Doctrine\ORM\QueryBuilder) {
            return $q->expr()->not($expr);
        }

        return sprintf('NOT(%s)', (string) $expr);
    }

    /**
     * @return array{mixed, array<string, string>}
     */
    private function getStaticSegmentExpression(\Doctrine\ORM\QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $q): array
    {
        $column         = sprintf('%s.filters', $this->getTableAlias());
        $emptyParameter = $this->generateRandomParameterName();
        $nullParameter  = $this->generateRandomParameterName();

        if ($q instanceof \Doctrine\ORM\QueryBuilder) {
            $expr = $q->expr()->orX(
                $q->expr()->isNull($column),
                $q->expr()->eq($column, ":{$emptyParameter}"),
                $q->expr()->eq($column, ":{$nullParameter}")
            );
        } else {
            $expr = $q->expr()->or(
                $q->expr()->isNull($column),
                $q->expr()->eq($column, ":{$emptyParameter}"),
                $q->expr()->eq($column, ":{$nullParameter}")
            );
        }

        return [
            $expr,
            [
                $emptyParameter => serialize([]),
                $nullParameter  => serialize(null),
            ],
        ];
    }

    /**
     * @return string[]
     */
    public function getSearchCommands(): array
    {
        $commands = [
            'mautic.lead.list.searchcommand.isglobal',
            'mautic.lead.list.searchcommand.dynamic',
            'mautic.lead.list.searchcommand.static',
            'mautic.lead.list.searchcommand.ispreference',
            'mautic.core.searchcommand.ispublished',
            'mautic.core.searchcommand.isunpublished',
            'mautic.core.searchcommand.name',
            'mautic.core.searchcommand.ismine',
            'mautic.core.searchcommand.category',
            'mautic.lead.list.searchcommand.filters_field',
            'mautic.project.searchcommand.name',
        ];

        return array_merge($commands, parent::getSearchCommands());
    }

    public function getRelativeDateStrings(): array
    {
        $keys = self::getRelativeDateTranslationKeys();

        $strings = [];
        foreach ($keys as $key) {
            $strings[$key] = $this->translator->trans($key);
        }

        return $strings;
    }

    /**
     * @return array<int, string>
     */
    public static function getRelativeDateTranslationKeys(): array
    {
        return [
            'mautic.lead.list.month_last',
            'mautic.lead.list.month_next',
            'mautic.lead.list.month_this',
            'mautic.lead.list.today',
            'mautic.lead.list.tomorrow',
            'mautic.lead.list.yesterday',
            'mautic.lead.list.week_last',
            'mautic.lead.list.week_next',
            'mautic.lead.list.week_this',
            'mautic.lead.list.year_last',
            'mautic.lead.list.year_next',
            'mautic.lead.list.year_this',
            'mautic.lead.list.anniversary',
        ];
    }

    /**
     * @return array<array<string>>
     */
    protected function getDefaultOrder(): array
    {
        return [
            ['l.name', 'ASC'],
        ];
    }

    public function getTableAlias(): string
    {
        return 'l';
    }

    public function leadListExists(int $id): bool
    {
        $tableName = MAUTIC_TABLE_PREFIX.'lead_lists';
        $result    = (int) $this->getEntityManager()->getConnection()
            ->executeQuery("SELECT EXISTS(SELECT 1 FROM {$tableName} WHERE id = {$id})")
            ->fetchOne();

        return 1 === $result;
    }

    /**
     * Returns array of campaigns related to this segment.
     *
     * @return array<int, string>
     */
    public function getSegmentCampaigns(int $segmentId): array
    {
        $q = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('clx.campaign_id, c.name')
            ->distinct()
            ->from(MAUTIC_TABLE_PREFIX.'campaign_leadlist_xref', 'clx')
            ->join('clx', MAUTIC_TABLE_PREFIX.'campaigns', 'c', 'c.id = clx.campaign_id');
        $q->where(
            $q->expr()->eq('clx.leadlist_id', (string) $segmentId)
        );

        $lists   = [];
        $results = $q->executeQuery()->fetchAllAssociative();

        foreach ($results as $row) {
            $lists[$row['campaign_id']] = $row['name'];
        }

        return $lists;
    }

    public function isContactInAnySegment(int $contactId): bool
    {
        $tableName = MAUTIC_TABLE_PREFIX.'lead_lists_leads';

        $sql = <<<SQL
            SELECT leadlist_id 
            FROM {$tableName}
            WHERE lead_id = ?
                AND manually_removed = 0
            LIMIT 1
SQL;

        $segmentIds = $this->getEntityManager()->getConnection()
            ->executeQuery(
                $sql,
                [$contactId],
                [ParameterType::INTEGER]
            )
            ->fetchFirstColumn();

        return $segmentIds !== [];
    }

    public function isNotContactInAnySegment(int $contactId): bool
    {
        return !$this->isContactInAnySegment($contactId);
    }

    /**
     * @param int[] $expectedSegmentIds
     */
    public function isContactInSegments(int $contactId, array $expectedSegmentIds): bool
    {
        $segmentIds = $this->fetchContactToSegmentIdsRelationships($contactId, $expectedSegmentIds);

        return [] !== $segmentIds;
    }

    /**
     * @param int[] $expectedSegmentIds
     */
    public function isNotContactInSegments(int $contactId, array $expectedSegmentIds): bool
    {
        $segmentIds = $this->fetchContactToSegmentIdsRelationships($contactId, $expectedSegmentIds);

        if ([] === $segmentIds) {
            return true; // Contact is not associated wit any segment
        }

        return array_all($expectedSegmentIds, fn (int $expectedSegmentId): bool => !in_array($expectedSegmentId, $segmentIds));
    }

    /**
     * @param int[] $expectedSegmentIds
     */
    public function isContactInAllSegments(int $contactId, array $expectedSegmentIds): bool
    {
        $segmentIds = $this->fetchContactToSegmentIdsRelationships($contactId, $expectedSegmentIds);

        return count($segmentIds) === count($expectedSegmentIds);
    }

    /**
     * @param int[] $expectedSegmentIds
     */
    public function isNotContactInAllSegments(int $contactId, array $expectedSegmentIds): bool
    {
        $segmentIds = $this->fetchContactToSegmentIdsRelationships($contactId, $expectedSegmentIds);

        return [] === $segmentIds;
    }

    /**
     * @param int[] $expectedSegmentIds
     *
     * @return int[]
     */
    private function fetchContactToSegmentIdsRelationships(int $contactId, array $expectedSegmentIds): array
    {
        $tableName = MAUTIC_TABLE_PREFIX.'lead_lists_leads';

        $sql = <<<SQL
            SELECT leadlist_id 
            FROM {$tableName}
            WHERE lead_id = ?
                AND leadlist_id IN (?)
                AND manually_removed = 0
SQL;

        return $this->getEntityManager()->getConnection()
            ->executeQuery(
                $sql,
                [$contactId, $expectedSegmentIds],
                [
                    ParameterType::INTEGER,
                    ArrayParameterType::INTEGER,
                ]
            )
            ->fetchFirstColumn();
    }

    public function setSegmentAsDeleted(int $leadListId): void
    {
        $dateTime = new \DateTimeImmutable()->format(DateTimeHelper::FORMAT_DB);

        $this->getEntityManager()->getConnection()->update(
            MAUTIC_TABLE_PREFIX.LeadList::TABLE_NAME,
            ['deleted'   => $dateTime, 'is_published' => 0],
            ['id'        => $leadListId]
        );
    }

    /**
     * Stores when a rebuild of the segment starts. Returns false, and stores nothing, when another run started one since
     * the segment was loaded. The segment is loaded again in both cases, so it shows what another run left, and a later
     * save of it does not write this start over an edit made during the rebuild.
     */
    public function saveRebuildStartDate(LeadList $segment, \DateTime $startDate): bool
    {
        $loadedStartDate = $segment->getLastRebuildStartDate();

        $q = $this->createQueryBuilder('l');
        $q->update()
            ->set('l.lastRebuildStartDate', ':startDate')
            ->where('l.id = :segmentId')
            ->setParameter('startDate', $startDate, Types::DATETIME_MUTABLE)
            ->setParameter('segmentId', $segment->getId());

        if (null === $loadedStartDate) {
            $q->andWhere('l.lastRebuildStartDate IS NULL');
        } else {
            $q->andWhere('l.lastRebuildStartDate = :loadedStartDate')
                ->setParameter('loadedStartDate', $loadedStartDate, Types::DATETIME_MUTABLE);
        }

        $isStored = 1 === $q->getQuery()->execute();
        $this->refreshSegment($segment);

        return $isStored;
    }

    /**
     * Loads the segment again, so it shows what other runs stored since it was loaded.
     */
    public function refreshSegment(LeadList $segment): void
    {
        $this->getEntityManager()->refresh($segment);
    }

    /**
     * @return mixed[]
     */
    public function getAllSegments(): array
    {
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('title', 'title');
        $rsm->addScalarResult('item_id', 'item_id');
        $rsm->addScalarResult('is_published', 'is_published');
        $query = $this->getEntityManager()->createNativeQuery('SELECT 
            ll.name as title, 
            ll.id as item_id,
            ll.is_published as is_published
            FROM '.MAUTIC_TABLE_PREFIX.'lead_lists ll', $rsm);

        return $query->getResult();
    }

    /**
     * @return mixed[]
     */
    public function getCampaignEntryPoints(): array
    {
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('item_id', 'item_id');

        $query = $this->getEntityManager()->createNativeQuery('SELECT 
            leadlist_id as item_id
        FROM '.MAUTIC_TABLE_PREFIX.'campaign_leadlist_xref
            GROUP BY leadlist_id', $rsm);

        return $query->getResult();
    }

    /**
     * @return mixed[]
     */
    public function getEmailIncludeExcludeList(): array
    {
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('item_id', 'item_id');

        $query = $this->getEntityManager()->createNativeQuery('SELECT 
            leadlist_id as item_id
        FROM '.MAUTIC_TABLE_PREFIX.'email_list_xref 
            GROUP BY leadlist_id', $rsm);

        $included = $query->getResult();

        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('item_id', 'item_id');

        $query = $this->getEntityManager()->createNativeQuery('SELECT 
            leadlist_id as item_id
        FROM '.MAUTIC_TABLE_PREFIX.'email_list_excluded 
            GROUP BY leadlist_id', $rsm);

        $excluded = $query->getResult();

        return array_merge($included, $excluded);
    }

    /**
     * @return mixed[]
     */
    public function getCampaignChangeSegmentAction(): array
    {
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('properties', 'properties');

        $query = $this->getEntityManager()->createNativeQuery('SELECT 
            properties 
        FROM '.MAUTIC_TABLE_PREFIX.'campaign_events ce 
        WHERE ce.type = \'lead.changelist\'', $rsm);

        $segmentIds = [];
        foreach ($query->getResult() as $property) {
            $property       = Serializer::decode($property['properties']);
            $segmentIds     = array_merge($property['addToLists'], $property['removeFromLists'], $segmentIds);
        }

        return array_map(fn ($segment): array => ['item_id' => (string) $segment], $segmentIds);
    }

    /**
     * @return mixed[]
     */
    public function getFilterSegmentsAction(): array
    {
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('filters', 'filters');

        $query = $this->getEntityManager()->createNativeQuery('SELECT 
            filters 
        FROM '.MAUTIC_TABLE_PREFIX.'lead_lists', $rsm);

        $childSegmentIds = [];

        foreach ($query->getResult() as $rowFilters) {
            $segmentMembershipFilters = array_filter(
                Serializer::decode($rowFilters['filters']),
                fn (array $filter): bool => 'leadlist' === $filter['type']
            );

            foreach ($segmentMembershipFilters as $filter) {
                if (is_array($filter['properties']['filter'])) {
                    foreach ($filter['properties']['filter'] as $childSegmentId) {
                        $childSegmentIds[] = ['item_id' => (string) $childSegmentId];
                    }
                }
            }
        }

        return $childSegmentIds;
    }

    /**
     * @return mixed[]
     */
    public function getLeadListLeads(): array
    {
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('item_id', 'item_id');

        $query = $this->getEntityManager()->createNativeQuery('SELECT 
            leadlist_id as item_id
        FROM '.MAUTIC_TABLE_PREFIX.'lead_lists_leads
            GROUP BY leadlist_id', $rsm);

        return $query->getResult();
    }

    /**
     * @return mixed[]
     */
    public function getNotificationIncludedList(): array
    {
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('item_id', 'item_id');

        $query = $this->getEntityManager()->createNativeQuery('SELECT 
            leadlist_id as item_id
        FROM '.MAUTIC_TABLE_PREFIX.'push_notification_list_xref
            GROUP BY leadlist_id', $rsm);

        return $query->getResult();
    }

    /**
     * @return mixed[]
     */
    public function getSMSIncludedList(): array
    {
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('item_id', 'item_id');

        $query = $this->getEntityManager()->createNativeQuery('SELECT 
            leadlist_id as item_id
        FROM '.MAUTIC_TABLE_PREFIX.'sms_message_list_xref
            GROUP BY leadlist_id', $rsm);

        return $query->getResult();
    }

    /**
     * @return mixed[]
     */
    public function getFormAction(): array
    {
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('properties', 'properties');

        $query = $this->getEntityManager()->createNativeQuery('SELECT 
            properties 
        FROM '.MAUTIC_TABLE_PREFIX.'form_actions fa 
        WHERE fa.type = \'lead.changelist\'', $rsm);

        $segmentIds = [];
        foreach ($query->getResult() as $property) {
            $property       = Serializer::decode($property['properties']);
            $segmentIds     = array_merge($property['addToLists'], $property['removeFromLists'], $segmentIds);
        }

        return array_map(fn ($segment): array => ['item_id' => (string) $segment], $segmentIds);
    }

    /**
     * @return int[]
     */
    public function getLeadSegmentIds(int $leadId): array
    {
        $qb = $this->createQueryBuilder('ll');
        $qb->select('ll.id')
            ->innerJoin('ll.leads', 'l')
            ->where(
                $qb->expr()->eq('l.lead', ':leadId')
            )
            ->setParameter('leadId', $leadId);
        $result = $qb->getQuery()->getArrayResult();

        return array_column($result, 'id');
    }

    /**
     * Get segment IDs for a contact.
     *
     * @param string $contactId Contact ID (supports BIGINT UNSIGNED)
     *
     * @return int[]
     */
    public function getContactSegmentIds(string $contactId): array
    {
        $result = $this->getEntityManager()
            ->getConnection()
            ->createQueryBuilder()
            ->select('ll.leadlist_id')
            ->from(MAUTIC_TABLE_PREFIX.'lead_lists_leads', 'll')
            ->innerJoin('ll', MAUTIC_TABLE_PREFIX.'lead_lists', 'l', 'll.leadlist_id = l.id')
            ->where('ll.lead_id = :contactId')
            ->andWhere('ll.manually_removed = 0')
            ->andWhere('l.is_published = 1')
            ->setParameter('contactId', $contactId)
            ->orderBy('ll.leadlist_id', 'ASC')
            ->executeQuery()
            ->fetchAllNumeric();

        return array_map(fn (array $row): int => (int) $row[0], $result);
    }
}
