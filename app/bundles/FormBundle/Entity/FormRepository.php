<?php

namespace Mautic\FormBundle\Entity;

use Doctrine\DBAL\Exception;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Mautic\CoreBundle\Entity\CommonRepository;
use Mautic\CoreBundle\Event\GlobalSearchEvent;
use Mautic\ProjectBundle\Entity\ProjectRepositoryTrait;

/**
 * @extends CommonRepository<Form>
 */
final class FormRepository extends CommonRepository
{
    use ProjectRepositoryTrait;

    public function getEntities(array $args = []): iterable
    {
        $q = $this->createQueryBuilder('f');
        $q->select('f');

        // use a subquery to get a count of submissions otherwise doctrine will not pull all of the results
        $sq = $this->getEntityManager()->createQueryBuilder()
            ->select('count(fs.id)')
            ->from(Submission::class, 'fs')
            ->where('fs.form = f');

        $q->addSelect('('.$sq->getDql().') as submission_count');
        $q->leftJoin('f.category', 'c');

        $args['qb'] = $q;

        return parent::getEntities($args);
    }

    /**
     * @param array<string, string|array<int, array<int|string, int|string|bool|null>>> $filter
     */
    public function getEntitiesForGlobalSearch(array $filter): Paginator
    {
        $q = $this->createQueryBuilder('f');
        $q->select('f');

        $args = [
            'qb'               => $q,
            'filter'           => $filter,
            'start'            => 0,
            'limit'            => GlobalSearchEvent::RESULTS_LIMIT,
            'ignore_paginator' => false,
        ];

        return parent::getEntities($args);
    }

    public function getFormList(string $search = '', int $limit = 10, int $start = 0, bool $viewOther = false): array
    {
        $q = $this->createQueryBuilder('f');
        $q->select('partial f.{id, name, alias}');

        if (!empty($search)) {
            $q->andWhere($q->expr()->like('f.name', ':search'))
                ->setParameter('search', "{$search}%");
        }

        if (!$viewOther) {
            $q->andWhere($q->expr()->eq('f.createdBy', ':id'))
                ->setParameter('id', $this->currentUser->getId());
        }

        $q->orderBy('f.name');

        if (!empty($limit)) {
            $q->setFirstResult($start)
                ->setMaxResults($limit);
        }

        return $q->getQuery()->getArrayResult();
    }

    protected function addCatchAllWhereClause(QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $queryBuilder, \stdClass $filter): array
    {
        return $this->addStandardCatchAllWhereClause($queryBuilder, $filter, [
            'f.name',
            'f.description',
        ]);
    }

    protected function addSearchCommandWhereClause(QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $queryBuilder, \stdClass $filter): array
    {
        [$expr, $standardSearchParameters] = $this->addStandardSearchCommandWhereClause($queryBuilder, $filter);
        if ($expr) {
            return [$expr, $standardSearchParameters];
        }

        $command         = $filter->command;
        $unique          = $this->generateRandomParameterName();
        $parameters      = [];
        $returnParameter = false; // returning a parameter that is not used will lead to a Doctrine error

        switch ($command) {
            case $this->translator->trans('mautic.form.form.searchcommand.isexpired'):
            case $this->translator->trans('mautic.form.form.searchcommand.isexpired', [], null, 'en_US'):
                $conditions = [
                    $queryBuilder->expr()->eq('f.isPublished', ":{$unique}"),
                    $queryBuilder->expr()->isNotNull('f.publishDown'),
                    $queryBuilder->expr()->lt('f.publishDown', 'CURRENT_TIMESTAMP()'),
                ];
                $expr = $queryBuilder instanceof QueryBuilder ? $queryBuilder->expr()->andX(...$conditions) : $queryBuilder->expr()->and(...$conditions);
                $forceParameters = [$unique => true];
                break;
            case $this->translator->trans('mautic.form.form.searchcommand.ispending'):
            case $this->translator->trans('mautic.form.form.searchcommand.ispending', [], null, 'en_US'):
                $conditions = [
                    $queryBuilder->expr()->eq('f.isPublished', ":{$unique}"),
                    $queryBuilder->expr()->isNotNull('f.publishUp'),
                    $queryBuilder->expr()->gt('f.publishUp', 'CURRENT_TIMESTAMP()'),
                ];
                $expr = $queryBuilder instanceof QueryBuilder ? $queryBuilder->expr()->andX(...$conditions) : $queryBuilder->expr()->and(...$conditions);
                $forceParameters = [$unique => true];
                break;
            case $this->translator->trans('mautic.form.form.searchcommand.hasresults'):
            case $this->translator->trans('mautic.form.form.searchcommand.hasresults', [], null, 'en_US'):
                $sq       = $this->getEntityManager()->createQueryBuilder();
                $subquery = $sq->select('count(s.id)')
                    ->from(Submission::class, 's')
                    ->leftJoin(
                        Form::class,
                        'f2',
                        Join::WITH,
                        $sq->expr()->eq('s.form', 'f2')
                    )
                    ->where(
                        $queryBuilder->expr()->eq('s.form', 'f')
                    )
                    ->getDql();
                $expr = $queryBuilder->expr()->gt(sprintf('(%s)', $subquery), 0);
                break;
            case $this->translator->trans('mautic.form.form.searchcommand.hasactions'):
            case $this->translator->trans('mautic.form.form.searchcommand.hasactions', [], null, 'en_US'):
                $sq       = $this->getEntityManager()->createQueryBuilder();
                $alias    = 'a'.$unique;
                $subquery = $sq->select($alias.'.id')
                    ->from(Action::class, $alias)
                    ->where(
                        $queryBuilder->expr()->eq($alias.'.form', 'f')
                    )
                    ->getDql();
                $expr = $queryBuilder->expr()->exists($subquery);
                break;
            case $this->translator->trans('mautic.core.searchcommand.name'):
            case $this->translator->trans('mautic.core.searchcommand.name', [], null, 'en_US'):
                $expr            = $queryBuilder->expr()->like('f.name', ':'.$unique);
                $returnParameter = true;
                break;
            case $this->translator->trans('mautic.project.searchcommand.name'):
            case $this->translator->trans('mautic.project.searchcommand.name', [], null, 'en_US'):
                return $this->handleProjectFilter(
                    $this->getEntityManager()->getConnection()->createQueryBuilder(),
                    'form_id',
                    'form_projects_xref',
                    $this->getTableAlias(),
                    $filter->string,
                    $filter->not
                );
        }

        if ($expr && $filter->not) {
            $expr = $queryBuilder->expr()->not($expr);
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

    /**
     * Fetch the form results.
     *
     * @param array<string, mixed> $options
     *
     * @throws NoResultException
     * @throws NonUniqueResultException
     */
    public function getFormResults(Form $form, array $options = []): array
    {
        $query = $this->getEntityManager()->getConnection()->createQueryBuilder();

        $query->from(MAUTIC_TABLE_PREFIX.'form_submissions', 'fs')
            ->select('fr.*')
            ->leftJoin('fs', $this->getResultsTableName($form->getId(), $form->getAlias()), 'fr', 'fr.submission_id = fs.id')
            ->where('fs.form_id = :formId')
            ->setParameter('formId', $form->getId());

        if (!empty($options['leadId'])) {
            $query->andWhere('fs.lead_id = :leadId')
                ->setParameter('leadId', $options['leadId']);
        }

        if (!empty($options['formId'])) {
            $query->andWhere($query->expr()->eq('fs.form_id', ':id'))
            ->setParameter('id', $options['formId']);
        }

        if (!empty($options['limit'])) {
            $query->setMaxResults((int) $options['limit']);
        }

        return $query->executeQuery()->fetchAllAssociative();
    }

    /**
     * @return array<int, array<string,string>>
     *
     * @throws Exception
     */
    public function getValidFormResultsTable(): array
    {
        return $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select("CONCAT('".MAUTIC_TABLE_PREFIX."','form_results_', t.id, '_', t.alias) as validFormTable")
            ->from(MAUTIC_TABLE_PREFIX.'forms', 't')
            ->executeQuery()
            ->fetchAllAssociative();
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

    public function getFormTableIdViaResults(string $resultsTableName): ?string
    {
        $regexp = '/.*'.MAUTIC_TABLE_PREFIX.'form_results_([0-9]+)_(.*)/i';
        preg_match($regexp, $resultsTableName, $matches);

        return $matches[1] ?? null;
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
            'mautic.form.form.searchcommand.isexpired',
            'mautic.form.form.searchcommand.ispending',
            'mautic.form.form.searchcommand.hasresults',
            'mautic.form.form.searchcommand.hasactions',
            'mautic.core.searchcommand.category',
            'mautic.core.searchcommand.name',
            'mautic.project.searchcommand.name',
        ];

        return array_merge($commands, parent::getSearchCommands());
    }

    protected function getDefaultOrder(): array
    {
        return [
            ['f.name', 'ASC'],
        ];
    }

    public function getTableAlias(): string
    {
        return 'f';
    }

    /**
     * Atomically increment the submission count for a form.
     */
    public function incrementSubmissionCount(int $formId): void
    {
        $qb = $this->createQueryBuilder('f');
        $qb->update()
            ->set('f.submissionCount', 'f.submissionCount + 1')
            ->where('f.id = :id')
            ->setParameter('id', $formId)
            ->getQuery()
            ->execute();
    }

    /**
     * Atomically decrement the submission count for a form.
     */
    public function decrementSubmissionCount(int $formId): void
    {
        $qb = $this->createQueryBuilder('f');
        $qb->update()
            ->set('f.submissionCount', 'CASE WHEN f.submissionCount > 0 THEN f.submissionCount - 1 ELSE 0 END')
            ->where('f.id = :id')
            ->setParameter('id', $formId)
            ->getQuery()
            ->execute();
    }
}
