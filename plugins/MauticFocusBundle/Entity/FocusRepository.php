<?php

namespace MauticPlugin\MauticFocusBundle\Entity;

use Doctrine\ORM\QueryBuilder;
use Mautic\CoreBundle\Entity\CommonRepository;
use Mautic\ProjectBundle\Entity\ProjectRepositoryTrait;

/**
 * @extends CommonRepository<Focus>
 */
final class FocusRepository extends CommonRepository
{
    use ProjectRepositoryTrait;

    private const array STYLE_COMMANDS = [
        'mautic.focus.focus.searchcommand.stylebar'          => 'bar',
        'mautic.focus.focus.searchcommand.stylemodal'        => 'modal',
        'mautic.focus.focus.searchcommand.stylenotification' => 'notification',
        'mautic.focus.focus.searchcommand.stylefullpage'     => 'page',
    ];

    public function findByForm(int $formId): array
    {
        return $this->findBy(
            [
                'form' => $formId,
            ]
        );
    }

    public function getEntities(array $args = []): iterable
    {
        $alias = $this->getTableAlias();

        $q = $this->createQueryBuilder($alias, $alias.'.id');

        if (empty($args['iterable_mode'])) {
            $q->leftJoin($alias.'.category', 'c');
        }

        $args['qb'] = $q;

        return parent::getEntities($args);
    }

    protected function addCatchAllWhereClause(QueryBuilder|\Doctrine\DBAL\Query\QueryBuilder $queryBuilder, \stdClass $filter): array
    {
        return $this->addStandardCatchAllWhereClause($queryBuilder, $filter, ['f.name', 'f.website']);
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
        $forceParameters = [];

        $styleValue = $this->getStyleValueFromCommand($command);
        if (null !== $styleValue) {
            $expr = $queryBuilder->expr()->eq('f.style', ":{$unique}");
            if ($filter->not) {
                $expr = $queryBuilder->expr()->not($expr);
            }
            $forceParameters = [$unique => $styleValue];
        } elseif ($this->isTranslatedCommand($command, ['mautic.project.searchcommand.name'])) {
            return $this->handleProjectFilter(
                $this->getEntityManager()->getConnection()->createQueryBuilder(),
                'focus_id',
                'focus_projects_xref',
                $this->getTableAlias(),
                $filter->string,
                $filter->not
            );
        }

        if ([] !== $forceParameters) {
            $parameters = $forceParameters;
        }

        return [
            $expr,
            $parameters,
        ];
    }

    /**
     * Check if a command matches any of the given translation keys (including fallback to en_US).
     *
     * @param array<string> $translationKeys
     */
    private function isTranslatedCommand(string $command, array $translationKeys): bool
    {
        return array_any($translationKeys, fn(string $key): bool => $command === $this->translator->trans($key)
            || $command === $this->translator->trans($key, [], null, 'en_US'));
    }

    private function getStyleValueFromCommand(string $command): ?string
    {
        foreach (self::STYLE_COMMANDS as $key => $value) {
            if ($command === $this->translator->trans($key)
                || $command === $this->translator->trans($key, [], null, 'en_US')) {
                return $value;
            }
        }

        return null;
    }

    /**
     * @return string[]
     */
    public function getSearchCommands(): array
    {
        return array_merge(
            ['mautic.project.searchcommand.name'],
            array_keys(self::STYLE_COMMANDS),
            $this->getStandardSearchCommands()
        );
    }

    /**
     * @return array<array<string>>
     */
    protected function getDefaultOrder(): array
    {
        return [
            [$this->getTableAlias().'.name', 'ASC'],
        ];
    }

    public function getTableAlias(): string
    {
        return 'f';
    }

    public function getFocusList(): array
    {
        $q = $this->createQueryBuilder('f');
        $q->select('partial f.{id, name, description}')->orderBy('f.name');

        return $q->getQuery()->getArrayResult();
    }
}
