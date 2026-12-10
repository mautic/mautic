<?php

namespace Mautic\StageBundle\Entity;

use Doctrine\ORM\QueryBuilder;
use Mautic\CoreBundle\Entity\CommonRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\ProjectBundle\Entity\ProjectRepositoryTrait;

/**
 * @extends CommonRepository<Stage>
 */
class StageRepository extends CommonRepository
{
    use ProjectRepositoryTrait;

    public function getEntities(array $args = []): iterable
    {
        $q = $this
            ->createQueryBuilder($this->getTableAlias())
            ->leftJoin($this->getTableAlias().'.category', 'c');

        if (!empty($args['withContactCount'])) {
            // Use a subquery so the main stage list query stays safe for pagination and sorting.
            $sq = $this->getEntityManager()->createQueryBuilder()
                ->select('count(l.id)')
                ->from(Lead::class, 'l')
                ->where('l.stage = s');

            $q->addSelect('('.$sq->getDql().') as contactCount');
            unset($args['withContactCount']);
        }

        $args['qb'] = $q;

        return parent::getEntities($args);
    }

    public function getTableAlias(): string
    {
        return 's';
    }

    /**
     * @return array<int, array{0: Stage, contactCount: int}>
     */
    public function getPublishedWithContactCounts(\DateTimeInterface $now): array
    {
        $sq = $this->getEntityManager()->createQueryBuilder()
            ->select('count(l.id)')
            ->from(Lead::class, 'l')
            ->where('l.stage = s');

        $q = $this->createQueryBuilder('s')
            ->select('s', '('.$sq->getDql().') as contactCount')
            ->orderBy('s.weight', 'ASC');

        $expr = $this->getPublishedByDateOrmExpression($q, null, false);
        $q->setParameter('now', $now);

        $q->where($expr);

        return $q->getQuery()->getResult();
    }

    /**
     * @return array<int, array{id: int, name: string, weight: int}>
     */
    public function getStageWeights(): array
    {
        return $this->createQueryBuilder('s')
            ->select('s.id, s.name, s.weight')
            ->orderBy('s.weight', 'ASC')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * Get array of published actions based on type.
     */
    public function getPublishedByType(string $type): array
    {
        $q = $this->createQueryBuilder('s')
            ->select('partial s.{id, name}')
            ->setParameter('type', $type);

        // make sure the published up and down dates are good
        $expr = $this->getPublishedByDateOrmExpression($q);

        $q->where($expr);

        return $q->getQuery()->getResult();
    }

    /**
     * @param string $type
     * @param int    $leadId
     */
    public function getCompletedLeadActions($type, $leadId): array
    {
        $q = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('s.*')
            ->from(MAUTIC_TABLE_PREFIX.'stage_lead_action_log', 'x')
            ->innerJoin('x', MAUTIC_TABLE_PREFIX.'stages', 's', 'x.stage_id = s.id');

        // make sure the published up and down dates are good
        $q->where(
            $q->expr()->and(
                $q->expr()->eq('x.lead_id', (string) ((int) $leadId))
            )
        );

        $results = $q->executeQuery()->fetchAllAssociative();

        $return = [];

        foreach ($results as $r) {
            $return[$r['id']] = $r;
        }

        return $return;
    }

    protected function addCatchAllWhereClause(QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $queryBuilder, \stdClass $filter): array
    {
        return $this->addStandardCatchAllWhereClause($queryBuilder, $filter, [
            's.name',
            's.description',
        ]);
    }

    protected function addSearchCommandWhereClause(QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $queryBuilder, \stdClass $filter): array
    {
        return match ($filter->command) {
            $this->translator->trans('mautic.project.searchcommand.name'), $this->translator->trans('mautic.project.searchcommand.name', [], null, 'en_US') => $this->handleProjectFilter(
                $this->getEntityManager()->getConnection()->createQueryBuilder(),
                'stage_id',
                'stage_projects_xref',
                $this->getTableAlias(),
                $filter->string,
                $filter->not
            ),
            default => $this->addStandardSearchCommandWhereClause($queryBuilder, $filter),
        };
    }

    /**
     * @return string[]
     */
    public function getSearchCommands(): array
    {
        return array_merge(['mautic.project.searchcommand.name'], $this->getStandardSearchCommands());
    }

    /**
     * Get a list of lists.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getStages(object|bool $user = false, string $id = ''): array
    {
        if (is_object($user)) {
            $user = $user->getId();
        }

        $q = $this->createQueryBuilder('s', 's.id');

        $q->select('partial s.{id, name}')
            ->andWhere($q->expr()->eq('s.isPublished', ':true'))
            ->setParameter('true', true, 'boolean');

        if (!empty($user)) {
            $q->orWhere('s.createdBy = :user');
            $q->setParameter('user', $user);
        }

        if (!empty($id)) {
            $q->andWhere(
                $q->expr()->neq('s.id', $id)
            );
        }

        $q->orderBy('s.name');

        return $q->getQuery()->getArrayResult();
    }

    public function getStageByName(string $stageName): ?Stage
    {
        if (!$stageName) {
            return null;
        }

        $q = $this->createQueryBuilder('s', 's.id');

        $q->select('partial s.{id, name}')
            ->andWhere($q->expr()->eq('s.isPublished', ':true'))
            ->setParameter('true', true, 'boolean');
        $q->andWhere('s.name = :stage')
            ->setParameter('stage', $stageName);

        $result = $q->getQuery()->getResult();

        if ($result) {
            $key = array_keys($result);

            return $result[$key[0]];
        }

        return null;
    }

    public function findByIdOrName(string|int $value): ?Stage
    {
        $qb = $this->createQueryBuilder('s');

        if (is_numeric($value)) {
            // This is numeric value so check id and name
            $qb->where('s.id = :value');
        } else {
            // This is string, no need to check IDs
            $qb->where('s.name = :value');
        }

        return $qb
            ->setParameter('value', $value)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
