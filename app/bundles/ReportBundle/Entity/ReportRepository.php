<?php

namespace Mautic\ReportBundle\Entity;

use Doctrine\ORM\QueryBuilder;
use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<Report>
 */
final class ReportRepository extends CommonRepository
{
    public const string SEARCH_COMMAND_SOURCE = 'mautic.report.report.searchcommand.source';

    public function getEntities(array $args = []): iterable
    {
        $q = $this
            ->createQueryBuilder('r')
            ->select('r');

        $args['qb'] = $q;

        return parent::getEntities($args);
    }

    protected function addCatchAllWhereClause(QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $queryBuilder, \stdClass $filter): array
    {
        return $this->addStandardCatchAllWhereClause(
            $queryBuilder,
            $filter,
            [
                'r.name',
            ]
        );
    }

    protected function addSearchCommandWhereClause(QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $queryBuilder, \stdClass $filter): array
    {
        $command                 = $filter->command;
        $unique                  = $this->generateRandomParameterName();
        [$expr, $parameters]     = parent::addSearchCommandWhereClause($queryBuilder, $filter);

        switch ($command) {
            case $this->translator->trans('mautic.core.searchcommand.ispublished'):
            case $this->translator->trans('mautic.core.searchcommand.ispublished', [], null, 'en_US'):
                $expr            = $queryBuilder->expr()->eq('r.isPublished', ":{$unique}");
                $forceParameters = [$unique => true];

                break;
            case $this->translator->trans('mautic.core.searchcommand.isunpublished'):
            case $this->translator->trans('mautic.core.searchcommand.isunpublished', [], null, 'en_US'):
                $expr            = $queryBuilder->expr()->eq('r.isPublished', ":{$unique}");
                $forceParameters = [$unique => false];

                break;
            case $this->translator->trans('mautic.core.searchcommand.ismine'):
            case $this->translator->trans('mautic.core.searchcommand.ismine', [], null, 'en_US'):
                $expr = $queryBuilder->expr()->eq('r.createdBy', $this->currentUser->getId());
                break;
            case $this->translator->trans('mautic.report.report.searchcommand.isscheduled'):
            case $this->translator->trans('mautic.report.report.searchcommand.isscheduled', [], null, 'en_US'):
                $expr            = $queryBuilder->expr()->eq('r.isScheduled', ":{$unique}");
                $forceParameters = [$unique => true];
                break;
            case $this->translator->trans(self::SEARCH_COMMAND_SOURCE):
            case $this->translator->trans(self::SEARCH_COMMAND_SOURCE, [], null, 'en_US'):
                $expr            = $queryBuilder->expr()->eq('r.source', ":{$unique}");
                $forceParameters = [$unique => $filter->string];
                break;
        }

        if ($expr && $filter->not) {
            $expr = $queryBuilder->expr()->not($expr);
        }

        if (!empty($forceParameters)) {
            $parameters = $forceParameters;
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
            'mautic.core.searchcommand.ismine',
            'mautic.report.report.searchcommand.isscheduled',
            self::SEARCH_COMMAND_SOURCE,
        ];

        return array_merge($commands, parent::getSearchCommands());
    }

    protected function getDefaultOrder(): array
    {
        return [
            ['r.name', 'ASC'],
        ];
    }

    public function getTableAlias(): string
    {
        return 'r';
    }

    /**
     * @return mixed[]
     */
    public function findReportsWithGraphs(?int $ownedBy = null): array
    {
        $qb = $this->getEntityManager()->getConnection()->createQueryBuilder();

        $qb->select('r.id, r.name, r.graphs')
            ->from(MAUTIC_TABLE_PREFIX.'reports', 'r')
            ->where(
                $qb->expr()->and(
                    $qb->expr()->isNotNull('r.graphs'),
                    $qb->expr()->neq('r.graphs', $qb->expr()->literal('a:0:{}')),
                    $qb->expr()->eq('r.is_published', ':true')
                )
            );
        $qb->setParameter('true', true, 'boolean');

        if ($ownedBy) {
            $qb->andWhere(
                $qb->expr()->eq('r.created_by', (string) ((int) $ownedBy))
            );
        }

        $qb->orderBy('r.name');

        return $qb->executeQuery()->fetchAllAssociative();
    }
}
