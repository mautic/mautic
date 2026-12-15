<?php

declare(strict_types=1);

namespace Mautic\ProjectBundle\Entity;

use Doctrine\DBAL\Query\QueryBuilder as DbalQueryBuilder;
use Doctrine\ORM\QueryBuilder;
use Mautic\AssetBundle\Entity\Asset;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CoreBundle\Doctrine\Query\QueryBuilder as TrackingQueryBuilder;
use Mautic\CoreBundle\Entity\CommonRepository;
use Mautic\EmailBundle\Entity\Email;
use Mautic\PageBundle\Entity\Page;

final class ProjectRepository extends CommonRepository
{
    /**
     * @var array<string, array{xrefTable: string, entityClass: class-string, entityTable?: string, xrefEntityColumn?: string}>
     */
    private const array ASSOCIATION_FILTERS = [
        'mautic.project.searchcommand.hasemails'    => ['entityClass' => Email::class, 'xrefTable' => 'email_projects_xref'],
        'mautic.project.searchcommand.hascampaigns' => ['entityClass' => Campaign::class, 'xrefTable' => 'campaign_projects_xref', 'entityTable' => Campaign::TABLE_NAME, 'xrefEntityColumn' => 'campaign_id'],
        'mautic.project.searchcommand.haspages'      => ['entityClass' => Page::class, 'xrefTable' => 'page_projects_xref'],
        'mautic.project.searchcommand.hasassets'     => ['entityClass' => Asset::class, 'xrefTable' => 'asset_projects_xref'],
    ];

    protected function addSearchCommandWhereClause(QueryBuilder|TrackingQueryBuilder $queryBuilder, \stdClass $filter): array
    {
        [$expr, $parameters] = parent::addSearchCommandWhereClause($queryBuilder, $filter);
        if ($expr) {
            return [$expr, $parameters];
        }

        foreach (self::ASSOCIATION_FILTERS as $translationKey => $association) {
            if ($filter->command === $this->translator->trans($translationKey) || $filter->command === $this->translator->trans($translationKey, [], null, 'en_US')) {
                return $this->buildAssociationExpression($queryBuilder, $association, (bool) $filter->not);
            }
        }

        return $this->addStandardSearchCommandWhereClause($queryBuilder, $filter);
    }

    /**
     * @param array{xrefTable: string, entityClass: class-string, entityTable?: string, xrefEntityColumn?: string} $association
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildAssociationExpression(QueryBuilder|DbalQueryBuilder $q, array $association, bool $negation): array
    {
        $field = sprintf('%s.id', $this->getTableAlias());

        if ($q instanceof QueryBuilder) {
            $alias    = $this->generateRandomParameterName();
            $subQuery = $this->getEntityManager()->createQueryBuilder()
                ->select($alias.'.id')
                ->from($association['entityClass'], $alias)
                ->innerJoin($alias.'.projects', $alias.'Project')
                ->where($alias.'Project.id = '.$field);

            if (isset($association['entityTable'])) {
                $subQuery->andWhere($alias.'.deleted IS NULL');
            }

            $expr = $q->expr()->exists($subQuery->getDQL());
            if ($negation) {
                $expr = $q->expr()->not($expr);
            }

            return [(string) $expr, []];
        }

        $associatedAlias = $this->generateRandomParameterName();
        $subQuery = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('projectxref.project_id')
            ->from(MAUTIC_TABLE_PREFIX.$association['xrefTable'], 'projectxref');

        if (isset($association['entityTable'], $association['xrefEntityColumn'])) {
            $subQuery
                ->innerJoin('projectxref', MAUTIC_TABLE_PREFIX.$association['entityTable'], $associatedAlias, sprintf('%s.id = projectxref.%s', $associatedAlias, $association['xrefEntityColumn']))
                ->where(sprintf('%s.deleted IS NULL', $associatedAlias));
        }

        $expr = $negation
            ? $q->expr()->notIn($field, $subQuery->getSQL())
            : $q->expr()->in($field, $subQuery->getSQL());

        return [$expr, []];
    }

    /**
     * @return string[]
     */
    public function getSearchCommands(): array
    {
        return array_merge(
            array_keys(self::ASSOCIATION_FILTERS),
            ['mautic.core.searchcommand.ismine'],
            parent::getSearchCommands()
        );
    }

    /**
     * @return array<string[]>
     */
    protected function getDefaultOrder(): array
    {
        return [
            ['p.dateModified', 'ASC'],
        ];
    }

    public function getTableAlias(): string
    {
        return 'p';
    }

    public function checkProjectNameExists(string $name, ?int $ignoredId = null): bool
    {
        $q = $this->createQueryBuilder($this->getTableAlias());
        $q->select('1');
        $q->where($this->getTableAlias().'.name = :name');
        $q->setParameter('name', $name);
        $q->setMaxResults(1);

        if (null !== $ignoredId) {
            $q->andWhere($q->expr()->neq($this->getTableAlias().'.id', ':ignoredId'));
            $q->setParameter('ignoredId', $ignoredId);
        }

        return !empty($q->getQuery()->getResult());
    }
}
