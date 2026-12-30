<?php

namespace Mautic\ReportBundle\Builder;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Mautic\ChannelBundle\Helper\ChannelListHelper;
use Mautic\CoreBundle\Doctrine\Query\QueryBuilder as TrackingQueryBuilder;
use Mautic\CoreBundle\Helper\InputHelper;
use Mautic\ReportBundle\Entity\Report;
use Mautic\ReportBundle\Event\ReportFilterConditionEvent;
use Mautic\ReportBundle\Event\ReportGeneratorEvent;
use Mautic\ReportBundle\Helper\RelativeDateHelper;
use Mautic\ReportBundle\Helper\SortExpressionHelper;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class MauticReportBuilder implements ReportBuilderInterface
{
    public const array OPERATORS = [
        'default' => [
            'eq'         => 'mautic.core.operator.equals',
            'gt'         => 'mautic.core.operator.greaterthan',
            'gte'        => 'mautic.core.operator.greaterthanequals',
            'lt'         => 'mautic.core.operator.lessthan',
            'lte'        => 'mautic.core.operator.lessthanequals',
            'neq'        => 'mautic.core.operator.notequals',
            'like'       => 'mautic.core.operator.islike',
            'notLike'    => 'mautic.core.operator.isnotlike',
            'empty'      => 'mautic.core.operator.isempty',
            'notEmpty'   => 'mautic.core.operator.isnotempty',
            'contains'   => 'mautic.core.operator.contains',
            'startsWith' => 'mautic.core.operator.starts.with',
            'endsWith'   => 'mautic.core.operator.ends.with',
        ],
        'bool' => [
            'eq'  => 'mautic.core.operator.equals',
            'neq' => 'mautic.core.operator.notequals',
        ],
        'int' => [
            'eq'  => 'mautic.core.operator.equals',
            'gt'  => 'mautic.core.operator.greaterthan',
            'gte' => 'mautic.core.operator.greaterthanequals',
            'lt'  => 'mautic.core.operator.lessthan',
            'lte' => 'mautic.core.operator.lessthanequals',
            'neq' => 'mautic.core.operator.notequals',
        ],
        'multiselect' => [
            'in'    => 'mautic.core.operator.in',
            'notIn' => 'mautic.core.operator.notin',
        ],
        'select' => [
            'eq'  => 'mautic.core.operator.equals',
            'neq' => 'mautic.core.operator.notequals',
        ],
        'text' => [
            'eq'         => 'mautic.core.operator.equals',
            'neq'        => 'mautic.core.operator.notequals',
            'empty'      => 'mautic.core.operator.isempty',
            'notEmpty'   => 'mautic.core.operator.isnotempty',
            'like'       => 'mautic.core.operator.islike',
            'notLike'    => 'mautic.core.operator.isnotlike',
            'contains'   => 'mautic.core.operator.contains',
            'startsWith' => 'mautic.core.operator.starts.with',
            'endsWith'   => 'mautic.core.operator.ends.with',
        ],
    ];

    /**
     * Standard Channel Columns.
     */
    public const string CHANNEL_COLUMN_CATEGORY_ID     = 'channel.category_id';

    public const string CHANNEL_COLUMN_NAME            = 'channel.name';

    public const string CHANNEL_COLUMN_DESCRIPTION     = 'channel.description';

    public const string CHANNEL_COLUMN_DATE_ADDED      = 'channel.date_added';

    public const string CHANNEL_COLUMN_CREATED_BY      = 'channel.created_by';

    public const string CHANNEL_COLUMN_CREATED_BY_USER = 'channel.created_by_user';

    /**
     * SQL tokens that may appear inside report expressions but are never column
     * references; used by extractBaseColumns(). Function names are already
     * excluded by the not-followed-by-parenthesis check.
     */
    private const array SQL_KEYWORD_TOKENS = [
        'SELECT', 'FROM', 'WHERE', 'CASE', 'WHEN', 'THEN', 'ELSE', 'END', 'AND',
        'OR', 'NOT', 'NULL', 'IS', 'IN', 'LIKE', 'BETWEEN', 'EXISTS', 'DISTINCT',
        'AS', 'ASC', 'DESC', 'INTERVAL', 'DAY', 'DAYOFWEEK', 'DAYOFMONTH',
        'DAYOFYEAR', 'HOUR', 'MINUTE', 'SECOND', 'WEEK', 'MONTH', 'QUARTER',
        'YEAR', 'TRUE', 'FALSE', 'FOR', 'BOTH', 'LEADING', 'TRAILING', 'OVER',
        'PARTITION', 'BY', 'ORDER', 'ROWS', 'RANGE', 'UNBOUNDED', 'PRECEDING',
        'FOLLOWING', 'CURRENT', 'ROW', 'CURRENT_DATE', 'CURRENT_TIME',
        'CURRENT_TIMESTAMP', 'LOCALTIME', 'LOCALTIMESTAMP',
        'YEAR_MONTH', 'DAY_HOUR', 'DAY_MINUTE', 'DAY_SECOND',
        'HOUR_MINUTE', 'HOUR_SECOND', 'MINUTE_SECOND',
    ];

    /**
     * Aggregate functions whose arguments never need to appear in GROUP BY.
     */
    private const array AGGREGATE_FUNCTIONS = [
        'COUNT', 'SUM', 'AVG', 'MIN', 'MAX', 'GROUP_CONCAT', 'BIT_AND',
        'BIT_OR', 'BIT_XOR', 'JSON_ARRAYAGG', 'JSON_OBJECTAGG', 'STD',
        'STDDEV', 'VARIANCE',
    ];

    private ?string $contentTemplate = null;

    /**
     * Sort mapping built while configuring the query: normalized sort
     * expression (column, alias, formula or aggregator header) to the SQL
     * expression a sort on it must order by. ReportModel reuses this map
     * instead of rebuilding its own, so a listener alias or a grouped date
     * resolves exactly as the builder rewrote it.
     *
     * @var array<string, string>
     */
    private array $sortTargets = [];

    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        private readonly Connection $db,
        private readonly Report $entity,
        private readonly ChannelListHelper $channelListHelper,
    ) {
    }

    /**
     * @throws InvalidReportQueryException
     */
    public function getQuery(array $options): TrackingQueryBuilder
    {
        // A failed call must not leave the previous call's mapping behind
        // for a caller reusing this builder to sanitize sorts against.
        $this->sortTargets = [];

        try {
            $queryBuilder = $this->configureBuilder($options);

            if (!array_key_exists('select', $queryBuilder->getQueryParts())) {
                throw new InvalidReportQueryException('Only SELECT statements are valid');
            }
        } catch (\Throwable $exception) {
            $this->sortTargets = [];

            throw $exception;
        }

        return $queryBuilder;
    }

    /**
     * Gets the getContentTemplate path.
     */
    public function getContentTemplate(): ?string
    {
        return $this->contentTemplate;
    }

    /**
     * The sort mapping from the last getQuery() call.
     *
     * @return array<string, string>
     */
    public function getSortTargets(): array
    {
        return $this->sortTargets;
    }

    /**
     * This method configures the ReportBuilder. It has to return a configured Doctrine DBAL QueryBuilder.
     *
     * @param array<string, mixed> $options
     */
    private function configureBuilder(array $options): TrackingQueryBuilder
    {
        $event = new ReportGeneratorEvent($this->entity, $options, $this->db->createQueryBuilder(), $this->channelListHelper);

        // Trigger the ReportGeneratorEvent to initialize the QueryBuilder
        $this->dispatcher->dispatch($event);

        // Build the QUERY
        $queryBuilder = $event->getQueryBuilder();

        // Set Content Template
        $this->contentTemplate = $event->getContentTemplate();
        $standardFilters       = $this->entity->getFilters();

        // Setup filters
        if (isset($options['dynamicFilters'])) {
            $dynamicFilters = $options['dynamicFilters'];

            foreach ($dynamicFilters as $key => $dynamicFilter) {
                foreach ($standardFilters as $i => $filter) {
                    if ($filter['column'] === $key && $filter['dynamic']) {
                        $value     = $dynamicFilter['value'];
                        $condition = $filter['condition'];

                        switch ($condition) {
                            case 'startsWith':
                                $value .= '%';
                                break;
                            case 'endsWith':
                                $value = '%'.$value;
                                break;
                            case 'like':
                            case 'notLike':
                            case 'contains':
                                if ('notLike' === $condition) {
                                    $dynamicFilter['expr'] = 'notLike';
                                }

                                $value = '%'.$value.'%';
                                break;
                        }

                        $dynamicFilter['value'] = $value;

                        // Overwrite the standard filter with the dynamic
                        $standardFilters[$i] = array_merge($filter, $dynamicFilter);
                    }
                }
            }
        }

        // Build WHERE clause
        if ($standardFilters !== []) {
            if (!$filterExpr = $event->getFilterExpression()) {
                $this->applyFilters($standardFilters, $queryBuilder, $options['filters']);
            } else {
                $queryBuilder->andWhere($filterExpr);
            }
        }

        // Build ORDER BY clause. Accepted shapes: a single expression string
        // (possibly several comma-separated sorts), a ['column' =>, 'direction' =>]
        // pair, a flat [column, direction] pair, a list of expression strings, or
        // a list of [column, direction] pairs. Directions are normalized so a
        // malformed saved order can neither warn nor inject SQL.
        if (!empty($options['order'])) {
            $firstOrder = true;
            foreach ($this->normalizeOrderOptions($options['order']) as [$orderColumn, $orderDirection]) {
                if ($firstOrder) {
                    $queryBuilder->orderBy($orderColumn, $orderDirection);
                    $firstOrder = false;
                } else {
                    $queryBuilder->addOrderBy($orderColumn, $orderDirection);
                }
            }
        } elseif ($order = $this->entity->getTableOrder()) {
            foreach ($order as $o) {
                if (!is_array($o) || empty($o['column']) || !is_string($o['column'])) {
                    continue;
                }
                if (in_array($o['column'], $this->entity->getGroupBy() ?: [], true)
                    && !isset($options['columns'][$o['column']])) {
                    // Saved sort on a grouping field that has since been
                    // removed: skip it like the grouping itself below,
                    // instead of failing on the unknown column.
                    continue;
                }
                $direction = $this->normalizeOrderDirection($o['direction'] ?? null);
                if (!empty($options['columns'][$o['column']]['formula']) && is_string($options['columns'][$o['column']]['formula'])) {
                    $queryBuilder->addOrderBy($options['columns'][$o['column']]['formula'], $direction);
                } else {
                    $queryBuilder->addOrderBy($o['column'], $direction);
                }
            }
        }

        // Build GROUP BY
        if ($groupByOptions = $this->entity->getGroupBy()) {
            $groupByColumns = [];

            foreach ($groupByOptions as $groupBy) {
                if (!is_string($groupBy) || '' === $groupBy) {
                    continue;
                }
                $fieldOptions = $options['columns'][$groupBy] ?? null;
                if (!is_array($fieldOptions)) {
                    // The grouping field no longer exists (e.g. removed
                    // after the report was saved): skip it and keep the
                    // valid groups instead of failing the whole report
                    // on an unknown column.
                    continue;
                }
                if (isset($fieldOptions['groupByFormula']) && is_string($fieldOptions['groupByFormula'])) {
                    $groupByColumns[] = $fieldOptions['groupByFormula'];
                } elseif (array_key_exists('channelData', $fieldOptions) && is_array($fieldOptions['channelData'])) {
                    // channel.* is virtual; group by the CASE expression that
                    // resolves it, never by the unknown channel column itself.
                    $groupByColumns[] = trim(SortExpressionHelper::buildChannelCaseSelect($fieldOptions['channelData']));
                } elseif (isset($fieldOptions['formula']) && is_string($fieldOptions['formula'])
                    && !$this->hasOuterAggregate($fieldOptions['formula'])) {
                    $groupByColumns[] = $fieldOptions['formula'];
                } else {
                    // A formula that already aggregates (MAX(fs.name)) cannot
                    // be a GROUP BY expression; group by the underlying field.
                    $groupByColumns[] = $groupBy;
                }
            }

            if ([] !== $groupByColumns) {
                $queryBuilder->addGroupBy(...$groupByColumns);
            }
        } elseif (!empty($options['groupby'])) {
            $queryBuilder->addGroupBy(...array_values((array) $options['groupby']));
        }

        // Build LIMIT clause
        if (!empty($options['limit'])) {
            $queryBuilder->setFirstResult($options['start'])
                ->setMaxResults($options['limit']);
        }

        if (!empty($options['having'])) {
            if (is_array($options['having'])) {
                foreach ($options['having'] as $having) {
                    $queryBuilder->andHaving($having);
                }
            } else {
                $queryBuilder->having($options['having']);
            }
        }

        $selectColumns            = [];
        $aggregators              = array_values(array_filter(
            $this->entity->getAggregators(),
            static fn (mixed $aggregator): bool => is_array($aggregator)
                && isset($aggregator['function'], $aggregator['column'])
                && is_string($aggregator['column']) && '' !== $aggregator['column']
                && in_array(strtoupper((string) $aggregator['function']), ['COUNT', 'AVG', 'SUM', 'MIN', 'MAX'], true)
        ));
        $groupByColumns           = $queryBuilder->getQueryPart('groupBy') ?? [];
        $groupByColumnsKeys       = array_flip($groupByColumns);
        $aggregatorFieldKeys      = $groupByOptions && $aggregators
            ? array_flip(array_column($aggregators, 'column'))
            : [];
        $ungroupedSelectColumns   = [];
        $expressionSelectColumns  = [];
        $aggregateSafeExpressions = [];
        $aggregateSafeSortTargets = [];
        $fields                   = [];
        $listenerSelectColumns    = $event->getSelectColumns();

        // Build SELECT clause
        if (!$listenerSelectColumns) {
            foreach ($this->entity->getColumns() as $field) {
                if (!is_string($field) || !isset($options['columns'][$field]) || !is_array($options['columns'][$field])) {
                    // Not actually displayed (no definition): leave it out of
                    // $fields so a sort on it is treated as hidden below.
                    continue;
                }
                $fields[]     = $field;
                $fieldOptions = $options['columns'][$field];
                $alias        = isset($fieldOptions['alias']) && is_string($fieldOptions['alias']) ? $fieldOptions['alias'] : null;
                $prefix       = isset($fieldOptions['prefix']) && is_scalar($fieldOptions['prefix']) ? (string) $fieldOptions['prefix'] : '';
                $suffix       = isset($fieldOptions['suffix']) && is_scalar($fieldOptions['suffix']) ? (string) $fieldOptions['suffix'] : '';

                // A displayed column that is also an aggregator target (e.g.
                // e.id shown next to COUNT(e.id), or the Unique clicks formula
                // shown next to its count) must not be dropped from SELECT, or
                // the template loses the alias it renders (e_id) and grouped
                // reports crash. It also must not join GROUP BY, directly or
                // through a formula's base columns, or the aggregate's
                // grouping level changes (COUNT would count per id / per
                // click value). Selecting it aggregate-safe keeps the alias
                // present and the query ONLY_FULL_GROUP_BY-safe without
                // touching grouping or the aggregate result. The value is
                // shown only when the group holds a single distinct one;
                // with several, the cell is empty instead of picking one.
                $isGroupedField = in_array($field, $groupByOptions ?: [], true)
                    || isset($groupByColumnsKeys[$field])
                    || (isset($fieldOptions['formula']) && isset($groupByColumnsKeys[$fieldOptions['formula']]))
                    || (isset($fieldOptions['groupByFormula']) && isset($groupByColumnsKeys[$fieldOptions['groupByFormula']]));

                $aggregateSafeExpression = null;
                $sortTargetExpression    = null;
                $sortBaseExpression      = null;

                if (array_key_exists('channelData', $fieldOptions) && is_array($fieldOptions['channelData'])) {
                    $selectText     = trim(SortExpressionHelper::buildChannelCaseSelect($fieldOptions['channelData']));
                    $isGroupedField = $isGroupedField || isset($groupByColumnsKeys[$selectText]);

                    if (isset($aggregatorFieldKeys[$field]) && !$isGroupedField) {
                        $aggregateSafeExpressions[] = $selectText;
                        $aggregateSafeExpression    = $selectText;
                        $selectText                 = $this->buildAggregateSafeSelect($selectText);
                    } elseif ($isGroupedField) {
                        // Already the grouping expression: completing GROUP BY
                        // with its base columns would split the channel groups.
                        $sortTargetExpression = $selectText;
                    } else {
                        $expressionSelectColumns[] = $selectText;
                        // channel.* is virtual: a sort on the field itself
                        // must resolve to the selected alias / CASE, never
                        // the unknown channel column.
                        $sortTargetExpression = $selectText;
                        $sortBaseExpression   = $selectText;
                    }
                } elseif (isset($fieldOptions['groupByFormula']) && is_string($fieldOptions['groupByFormula'])
                    && isset($groupByColumnsKeys[$fieldOptions['groupByFormula']])) {
                    $selectText           = $fieldOptions['groupByFormula'];
                    $sortTargetExpression = $selectText;
                } elseif (isset($fieldOptions['formula']) && is_string($fieldOptions['formula'])) {
                    $selectText = $fieldOptions['formula'];

                    if (isset($aggregatorFieldKeys[$field]) && !$isGroupedField && $this->canWrapAggregateSafe($selectText)) {
                        $aggregateSafeExpressions[] = $selectText;
                        $aggregateSafeExpression    = $selectText;
                        $selectText                 = $this->buildAggregateSafeSelect($selectText);
                    } elseif ($isGroupedField && isset($groupByColumnsKeys[$selectText])) {
                        // Grouped by this very formula: its base columns must
                        // not refine the grouping (NULL vs 0 would split).
                        $sortTargetExpression = $selectText;
                    } else {
                        // The expression itself is not a groupable column; the
                        // completion pass below groups its base columns instead.
                        // An aggregator target whose formula cannot be wrapped
                        // (it already aggregates) also lands here; extraction
                        // skips aggregate arguments, so grouping is untouched.
                        $expressionSelectColumns[] = $selectText;
                        if (isset($aggregatorFieldKeys[$field]) && !$isGroupedField) {
                            $sortTargetExpression = $selectText;
                            $sortBaseExpression   = $selectText;
                        }
                    }
                } elseif (isset($aggregatorFieldKeys[$field]) && !$isGroupedField) {
                    $aggregateSafeExpression = $this->sanitizeColumnName($field);
                    $selectText              = $this->buildAggregateSafeSelect($aggregateSafeExpression);
                } else {
                    $selectText               = $this->sanitizeColumnName($field);
                    $ungroupedSelectColumns[] = $field;
                }

                if (null !== $aggregateSafeExpression || null !== $sortTargetExpression) {
                    // A saved sort on this column must order by the selected
                    // alias (or the aggregate-safe/grouping expression when
                    // there is no alias), not the raw expression: the raw
                    // formula is not grouped, so MySQL rejects it under
                    // ONLY_FULL_GROUP_BY, and grouping by it would split the
                    // aggregate. With a prefix/suffix the alias is display
                    // text ('9%' sorts after '10%'), so order numerically by
                    // the underlying value instead.
                    $sortExpression = $aggregateSafeExpression ?? $sortTargetExpression;
                    $sortBase       = $sortBaseExpression ?? $sortExpression;
                    $sortTarget     = $alias
                        ?? (null !== $aggregateSafeExpression
                            ? $this->buildAggregateSafeSelect($aggregateSafeExpression)
                            : $sortTargetExpression);
                    if ('' !== $prefix || '' !== $suffix) {
                        $sortTarget = (null !== $aggregateSafeExpression
                            ? $this->buildAggregateSafeSelect($sortBase)
                            : $sortBase).' + 0';
                    }

                    $aggregateSafeSortTargets[SortExpressionHelper::normalize($field)]          = $sortTarget;
                    $aggregateSafeSortTargets[SortExpressionHelper::normalize($sortExpression)] = $sortTarget;
                    if (isset($fieldOptions['formula']) && is_string($fieldOptions['formula'])) {
                        $aggregateSafeSortTargets[SortExpressionHelper::normalize($fieldOptions['formula'])] = $sortTarget;
                    }
                    if (isset($fieldOptions['groupByFormula']) && is_string($fieldOptions['groupByFormula'])) {
                        $aggregateSafeSortTargets[SortExpressionHelper::normalize($fieldOptions['groupByFormula'])] = $sortTarget;
                    }
                    if (null !== $alias) {
                        $aggregateSafeSortTargets[SortExpressionHelper::normalize($alias)] = $sortTarget;
                    }
                } elseif (null !== $alias || (isset($fieldOptions['formula']) && is_string($fieldOptions['formula']))) {
                    // Sorting by a plain displayed alias must not pull the
                    // alias into GROUP BY (grouping by the displayed value,
                    // or an invalid group function for aggregate formulas).
                    // A saved table order on a formula column reaches the
                    // sanitizer as the formula text itself, so the formula
                    // (and the virtual field name) must resolve too, or the
                    // sort is dropped; the SELECT completion below already
                    // groups the formula's base columns.
                    $sortTarget = $alias ?? $fieldOptions['formula'];
                    if ('' !== $prefix || '' !== $suffix) {
                        $sortTarget = $this->baseExpression($field, $fieldOptions).' + 0';
                    }
                    if (null !== $alias) {
                        $aggregateSafeSortTargets[SortExpressionHelper::normalize($alias)] ??= $sortTarget;
                    }
                    if (isset($fieldOptions['formula']) && is_string($fieldOptions['formula'])) {
                        $aggregateSafeSortTargets[SortExpressionHelper::normalize($field)]                 ??= $sortTarget;
                        $aggregateSafeSortTargets[SortExpressionHelper::normalize($fieldOptions['formula'])] ??= $sortTarget;
                    }
                }

                // support for prefix and suffix to value in query
                if ('' !== $prefix || '' !== $suffix) {
                    $selectText = "CONCAT('".$prefix."', ".$selectText.",'".$suffix."')";
                }

                if (null !== $alias) {
                    $selectText .= ' AS '.$alias;
                }

                $selectColumns[] = $selectText;
            }
        }

        if ($listenerSelectColumns) {
            // A listener supplied its own SELECT columns, so the displayed
            // fields are the listener's, not the report entity's. Derive them
            // (field name from the key, the expression, or its alias) so the
            // hidden-sort pass below does not treat displayed columns as
            // hidden, and $fields is always initialized either way.
            foreach ($listenerSelectColumns as $listenerKey => $listenerColumn) {
                if (!is_string($listenerColumn)) {
                    continue;
                }
                $listenerExpression = trim($listenerColumn);
                $listenerAlias      = null;
                if (preg_match('/^(.*\S)\s+AS\s+(?:`([^`]+)`|\'([^\']+)\'|"([^"]+)"|(\w+))$/i', $listenerExpression, $matches)) {
                    $listenerExpression = trim($matches[1]);
                    $listenerAlias      = '' !== ($matches[2] ?? '') ? $matches[2]
                        : ('' !== ($matches[3] ?? '') ? $matches[3]
                        : ('' !== ($matches[4] ?? '') ? $matches[4] : $matches[5]));
                } elseif (preg_match('/^([\w.`]+)\s+(?:`([^`]+)`|(\w+))$/', $listenerExpression, $matches)) {
                    $listenerExpression = $matches[1];
                    $listenerAlias      = '' !== ($matches[2] ?? '') ? $matches[2] : $matches[3];
                }
                $listenerField = is_string($listenerKey) ? $listenerKey : null;
                if (null === $listenerField) {
                    $normalizedExpression = SortExpressionHelper::normalize(SortExpressionHelper::unwrapParentheses($listenerExpression));
                    foreach ($options['columns'] ?? [] as $optionField => $optionDefinition) {
                        if (!is_array($optionDefinition)) {
                            continue;
                        }
                        // A missing alias must never match: null === null would
                        // pin the column to the first alias-less definition.
                        if (SortExpressionHelper::normalize((string) $optionField) === $normalizedExpression
                            || (null !== $listenerAlias && ($optionDefinition['alias'] ?? null) === $listenerAlias)
                            || (isset($optionDefinition['formula']) && is_string($optionDefinition['formula']) && SortExpressionHelper::normalize($optionDefinition['formula']) === $normalizedExpression)
                            || (isset($optionDefinition['groupByFormula']) && is_string($optionDefinition['groupByFormula']) && SortExpressionHelper::normalize($optionDefinition['groupByFormula']) === $normalizedExpression)
                            || (isset($optionDefinition['channelData']) && is_array($optionDefinition['channelData'])
                                && SortExpressionHelper::normalize(trim(SortExpressionHelper::buildChannelCaseSelect($optionDefinition['channelData']))) === $normalizedExpression)) {
                            $listenerField = $optionField;
                            break;
                        }
                    }
                }
                if (null === $listenerField) {
                    continue;
                }
                $fields[]   = $listenerField;
                $definition = $options['columns'][$listenerField] ?? [];
                if (!is_array($definition)) {
                    $definition = [];
                }
                $isAggregatorTarget = isset($aggregatorFieldKeys[$listenerField]);
                $isGroupedField     = in_array($listenerField, $groupByOptions ?: [], true);
                $isChannelField     = isset($definition['channelData']) && is_array($definition['channelData']);
                $hasFormula         = isset($definition['formula']) && is_string($definition['formula']);
                $definitionAlias    = isset($definition['alias']) && is_string($definition['alias']) ? $definition['alias'] : null;
                $hasAffix           = !empty($definition['prefix']) || !empty($definition['suffix']);
                // The value actually selected: when the listener expression
                // differs from the definition's base (DATE(es.date_sent)
                // for a date column), sorting must follow the listener
                // expression, not the raw underlying column.
                $listenerBase = SortExpressionHelper::normalize(SortExpressionHelper::unwrapParentheses($listenerExpression))
                    === SortExpressionHelper::normalize($listenerField)
                    ? $this->baseExpression($listenerField, $definition)
                    : $listenerExpression;

                if (!$isAggregatorTarget && !$isGroupedField && !isset($definition['groupByFormula'])) {
                    // Plain listener column. A differing listener alias is
                    // still a selected alias: without a mapping entry the
                    // sanitizer drops a sort on it (or on the definition
                    // alias) and the GROUP BY completion groups by that
                    // unknown alias. The plain field itself keeps the
                    // completion/model path, except for virtual channel
                    // and formula fields, which must never reach the SQL.
                    if (null !== $listenerAlias) {
                        $sortTarget = $hasAffix
                            ? $this->baseExpression($listenerField, $definition).' + 0'
                            : (preg_match('/^\w+$/', $listenerAlias)
                                ? $listenerAlias
                                : '`'.str_replace('`', '``', $listenerAlias).'`');
                        $aggregateSafeSortTargets[SortExpressionHelper::normalize($listenerAlias)] ??= $sortTarget;
                        if (null !== $definitionAlias) {
                            $aggregateSafeSortTargets[SortExpressionHelper::normalize($definitionAlias)] ??= $sortTarget;
                        }
                        if ($isChannelField || $hasFormula) {
                            $aggregateSafeSortTargets[SortExpressionHelper::normalize($listenerField)]      = $sortTarget;
                            $aggregateSafeSortTargets[SortExpressionHelper::normalize($listenerExpression)] = $sortTarget;
                            if ($hasFormula) {
                                $aggregateSafeSortTargets[SortExpressionHelper::normalize($definition['formula'])] = $sortTarget;
                            }
                        }
                    } elseif ($isChannelField || $hasFormula) {
                        $base       = $isChannelField
                            ? trim(SortExpressionHelper::buildChannelCaseSelect($definition['channelData']))
                            : $definition['formula'];
                        $sortTarget = $groupByColumns && $this->canWrapAggregateSafe($base)
                            ? $this->buildAggregateSafeSelect($base)
                            : $base;
                        if ($hasAffix) {
                            $sortTarget .= ' + 0';
                        }
                        $aggregateSafeSortTargets[SortExpressionHelper::normalize($listenerField)] = $sortTarget;
                        $aggregateSafeSortTargets[SortExpressionHelper::normalize($base)]          = $sortTarget;
                        if (null !== $definitionAlias) {
                            $aggregateSafeSortTargets[SortExpressionHelper::normalize($definitionAlias)] = $sortTarget;
                        }
                    }
                    continue;
                }
                // A listener alias is a selected alias, so sorting by it is
                // valid even when it differs from the definition's alias;
                // ReportModel reuses this mapping, so it recognizes it too.
                // With no alias at all, sort by the aggregate-safe/grouping
                // expression instead.
                if (null !== $listenerAlias) {
                    $sortTarget = preg_match('/^\w+$/', $listenerAlias)
                        ? $listenerAlias
                        : '`'.str_replace('`', '``', $listenerAlias).'`';
                } elseif ($isGroupedField) {
                    $sortTarget = $this->groupingExpression($listenerField, $definition);
                } else {
                    $sortTarget = $this->canWrapAggregateSafe($listenerBase)
                        ? $this->buildAggregateSafeSelect($listenerBase)
                        : $listenerBase;
                }
                if ($hasAffix) {
                    $base       = $isGroupedField
                        ? $this->groupingExpression($listenerField, $definition)
                        : $listenerBase;
                    $sortTarget = ($isGroupedField || !$this->canWrapAggregateSafe($base)
                        ? $base
                        : $this->buildAggregateSafeSelect($base)).' + 0';
                }
                $aggregateSafeSortTargets[SortExpressionHelper::normalize($listenerField)]      = $sortTarget;
                $aggregateSafeSortTargets[SortExpressionHelper::normalize($listenerExpression)] = $sortTarget;
                if (null !== $listenerAlias) {
                    $aggregateSafeSortTargets[SortExpressionHelper::normalize($listenerAlias)] = $sortTarget;
                }
                if (null !== $definitionAlias) {
                    $aggregateSafeSortTargets[SortExpressionHelper::normalize($definitionAlias)] = $sortTarget;
                }
                if ($hasFormula) {
                    $aggregateSafeSortTargets[SortExpressionHelper::normalize($definition['formula'])] = $sortTarget;
                }
                if (isset($definition['groupByFormula']) && is_string($definition['groupByFormula'])) {
                    $aggregateSafeSortTargets[SortExpressionHelper::normalize($definition['groupByFormula'])] = $sortTarget;
                }
            }
            $fields = array_values(array_unique($fields));
        }

        // Saved sorts may target columns that are not displayed: an ungrouped
        // aggregator target sorts by its aggregate-safe expression, and a
        // grouped groupByFormula column by the grouping expression, instead
        // of the raw column (ONLY_FULL_GROUP_BY / defeated DATE grouping).
        foreach (array_keys($aggregatorFieldKeys) as $aggregatorField) {
            if (!is_string($aggregatorField) || in_array($aggregatorField, $fields, true)
                || in_array($aggregatorField, $groupByOptions ?: [], true)) {
                continue;
            }
            $definition = $options['columns'][$aggregatorField] ?? [];
            if (!is_array($definition)) {
                $definition = [];
            }
            // No definition is fine: a plain hidden aggregator target (e.g.
            // ph.id ordered while grouping by ph.url) still sorts by its
            // aggregate-safe expression, never the raw column. A formula that
            // already aggregates sorts by itself; wrapping it would nest
            // aggregate functions.
            $expression = $this->baseExpression($aggregatorField, $definition);
            $target     = $this->canWrapAggregateSafe($expression)
                ? $this->buildAggregateSafeSelect($expression)
                : $expression;
            if (!empty($definition['prefix']) || !empty($definition['suffix'])) {
                $target .= ' + 0';
            }
            $aggregateSafeSortTargets[SortExpressionHelper::normalize($aggregatorField)] = $target;
            $aggregateSafeSortTargets[SortExpressionHelper::normalize($expression)]      = $target;
            if (isset($definition['alias']) && is_string($definition['alias'])) {
                $aggregateSafeSortTargets[SortExpressionHelper::normalize($definition['alias'])] = $target;
            }
            if (isset($definition['groupByFormula']) && is_string($definition['groupByFormula'])) {
                $aggregateSafeSortTargets[SortExpressionHelper::normalize($definition['groupByFormula'])] = $target;
            }
        }
        foreach ($groupByOptions ?: [] as $groupedField) {
            if (!is_string($groupedField) || in_array($groupedField, $fields, true)) {
                continue;
            }
            $definition = $options['columns'][$groupedField] ?? [];
            if (!is_array($definition)) {
                $definition = [];
            }
            // Hidden grouped column: sort by its grouping expression (DATE()
            // for date columns, the CASE for channel columns, the formula
            // for formula columns), never the raw column.
            $target = $this->groupingExpression($groupedField, $definition);
            if (!empty($definition['prefix']) || !empty($definition['suffix'])) {
                $target .= ' + 0';
            }
            $aggregateSafeSortTargets[SortExpressionHelper::normalize($groupedField)] = $target;
            $aggregateSafeSortTargets[SortExpressionHelper::normalize($target)]       = $target;
            if (isset($definition['alias']) && is_string($definition['alias'])) {
                $aggregateSafeSortTargets[SortExpressionHelper::normalize($definition['alias'])] = $target;
            }
            if (isset($definition['formula']) && is_string($definition['formula'])) {
                $aggregateSafeSortTargets[SortExpressionHelper::normalize($definition['formula'])] = $target;
            }
            if (isset($definition['groupByFormula']) && is_string($definition['groupByFormula'])) {
                $aggregateSafeSortTargets[SortExpressionHelper::normalize($definition['groupByFormula'])] = $target;
            }
        }
        // Hidden channel columns are virtual even when neither grouped nor
        // aggregated: a sort on one resolves to its CASE expression (wrapped
        // aggregate-safe when the report is grouped), never channel.* itself.
        foreach ($options['columns'] ?? [] as $channelField => $definition) {
            if (!is_string($channelField) || !is_array($definition)
                || !isset($definition['channelData']) || !is_array($definition['channelData'])
                || in_array($channelField, $fields, true)
                || isset($aggregateSafeSortTargets[SortExpressionHelper::normalize($channelField)])) {
                continue;
            }
            $expression = trim(SortExpressionHelper::buildChannelCaseSelect($definition['channelData']));
            $target     = $groupByColumns ? $this->buildAggregateSafeSelect($expression) : $expression;
            if (!empty($definition['prefix']) || !empty($definition['suffix'])) {
                $target .= ' + 0';
            }
            $aggregateSafeSortTargets[SortExpressionHelper::normalize($channelField)] = $target;
            $aggregateSafeSortTargets[SortExpressionHelper::normalize($expression)]   = $target;
            if (isset($definition['alias']) && is_string($definition['alias'])) {
                $aggregateSafeSortTargets[SortExpressionHelper::normalize($definition['alias'])] = $target;
            }
        }

        // A saved table order may target a column that is not displayed:
        // for a formula column it reaches the sanitizer as the formula
        // text, and a stale session sort may still name its alias. Neither
        // is an allowed column name, so without a mapping entry the sort
        // is dropped and the GROUP BY completion groups by the unknown
        // alias/formula base columns. Resolve both to the underlying value
        // (aggregate-safe when grouped, so the aggregate grouping level
        // does not change), without hijacking a displayed sort or a sort
        // naming another column.
        $definitionFieldKeys = [];
        foreach ($options['columns'] ?? [] as $definitionField => $definition) {
            if (is_string($definitionField)) {
                $definitionFieldKeys[SortExpressionHelper::normalize($definitionField)] = true;
            }
        }
        foreach ($options['columns'] ?? [] as $hiddenField => $definition) {
            if (!is_string($hiddenField) || !is_array($definition)
                || in_array($hiddenField, $fields, true)) {
                continue;
            }
            $hiddenAlias   = isset($definition['alias']) && is_string($definition['alias']) ? $definition['alias'] : null;
            $hiddenFormula = isset($definition['formula']) && is_string($definition['formula']) ? $definition['formula'] : null;
            if (null === $hiddenAlias && null === $hiddenFormula) {
                continue;
            }
            $base = $this->baseExpression($hiddenField, $definition);
            if (!$groupByColumns && $this->hasOuterAggregate($base)) {
                // Ordering an ungrouped report by a hidden aggregate would
                // collapse it to a single aggregate row; leave that sort
                // to be dropped instead.
                continue;
            }
            $target = $groupByColumns && $this->canWrapAggregateSafe($base)
                ? $this->buildAggregateSafeSelect($base)
                : $base;
            if (!empty($definition['prefix']) || !empty($definition['suffix'])) {
                $target .= ' + 0';
            }
            if (null !== $hiddenFormula) {
                $aggregateSafeSortTargets[SortExpressionHelper::normalize($hiddenFormula)] ??= $target;
            }
            if (null !== $hiddenAlias
                && SortExpressionHelper::normalize($hiddenAlias) !== SortExpressionHelper::normalize($hiddenField)
                && !isset($definitionFieldKeys[SortExpressionHelper::normalize($hiddenAlias)])) {
                $aggregateSafeSortTargets[SortExpressionHelper::normalize($hiddenAlias)] ??= $target;
            }
        }

        // Sorting by an aggregator header ('COUNT e.id') orders by the
        // selected aggregate alias; register it in the same mapping. Only
        // when the aggregate select below is actually added (aggregators
        // plus an entity group-by): a listener-supplied GROUP BY alone
        // selects no such alias, so ordering by it would fail, and an
        // entity group-by whose entries are all unusable still selects it.
        if ($aggregators && $groupByOptions) {
            foreach ($aggregators as $aggregator) {
                $header = strtoupper((string) $aggregator['function']).' '.$aggregator['column'];
                $aggregateSafeSortTargets[SortExpressionHelper::normalize($header)] = '`'.$header.'`';
            }
        }

        // Expose the mapping (plus each target as its own key, so the
        // rewritten form is recognized too) for ReportModel to reuse.
        $this->sortTargets = $aggregateSafeSortTargets;
        foreach ($aggregateSafeSortTargets as $target) {
            $this->sortTargets[SortExpressionHelper::normalize($target)] ??= $target;
        }

        // Rewrite a sort on an aggregate-safe column to its selected alias (see
        // above), and keep it out of the GROUP BY completion below: ordering by
        // the alias neither needs nor may add the raw column to the grouping,
        // or the aggregate would split into one row per sorted value.
        $orderByParts   = $queryBuilder->getQueryPart('orderBy') ?? [];
        $orderByColumns = [];
        foreach ($orderByParts as $orderByPart) {
            if (!is_string($orderByPart)) {
                continue;
            }
            foreach (SortExpressionHelper::split($orderByPart) as $orderExpression) {
                $expression = trim($orderExpression);
                if (preg_match('/^(.*\S)\s+(ASC|DESC)$/i', $expression, $matches)) {
                    $expression = $matches[1];
                }
                if ('' !== $expression) {
                    $orderByColumns[] = $expression;
                }
            }
        }

        if ([] !== $aggregateSafeSortTargets) {
            $rewritten = [];

            foreach ($orderByParts as $orderByPart) {
                if (!is_string($orderByPart)) {
                    continue;
                }
                foreach (SortExpressionHelper::split($orderByPart) as $orderExpression) {
                    $expression = trim($orderExpression);
                    $direction  = '';

                    if (preg_match('/^(.*\S)\s+(ASC|DESC)$/i', $expression, $matches)) {
                        $expression = $matches[1];
                        $direction  = ' '.strtoupper($matches[2]);
                    }

                    $sortTarget = $aggregateSafeSortTargets[SortExpressionHelper::normalize($expression)]
                        ?? $aggregateSafeSortTargets[SortExpressionHelper::normalize(SortExpressionHelper::unwrapParentheses($expression))]
                        ?? $expression;
                    // Keep the original spelling when the target is the same
                    // expression (e.g. a quoted variant of the grouped column).
                    if (SortExpressionHelper::normalize($sortTarget) === SortExpressionHelper::normalize($expression)) {
                        $sortTarget = $expression;
                    }
                    $rewritten[] = $sortTarget.$direction;
                }
            }

            if ($rewritten !== $orderByParts) {
                $queryBuilder->setQueryPart('orderBy', $rewritten);
            }

            $orderByColumns = array_values(array_filter(
                $orderByColumns,
                fn (string $column): bool => !isset($aggregateSafeSortTargets[SortExpressionHelper::normalize($column)])
                    && !isset($aggregateSafeSortTargets[SortExpressionHelper::normalize(SortExpressionHelper::unwrapParentheses($column))])
            ));
        }

        // Complete GROUP BY with every non-aggregated column that ends up in SELECT or
        // ORDER BY, so grouped reports stay valid under ONLY_FULL_GROUP_BY (and on
        // engines without functional-dependency detection) without silently dropping
        // columns the user asked for. Aggregator targets are deliberately excluded:
        // they appear in SELECT only as the aggregate expression. The GROUP BY part is
        // rebuilt from a normalized, deduplicated list so columns pre-registered by a
        // listener are merged in rather than appended a second time.
        if ($groupByColumns) {
            $normalizedAggregatorKeys = array_flip(array_map(
                SortExpressionHelper::normalize(...),
                array_keys($aggregatorFieldKeys)
            ));
            // Selected aggregate aliases (e.g. `COUNT e.id` from an aggregator
            // header sort) are already aggregated: never extract grouping
            // columns from them, or a bare COUNT lands in GROUP BY.
            $selectedAggregateAliases = [];
            foreach ($aggregators as $aggregator) {
                if (isset($aggregator['function'], $aggregator['column'])) {
                    $selectedAggregateAliases[] = SortExpressionHelper::normalize($aggregator['function'].' '.$aggregator['column']);
                }
            }
            $normalizedGroupBy = [];
            $dedupedGroupBy    = [];

            // Existing part entries (options, listeners) are already valid GROUP BY
            // expressions; deduplicate them as-is. Only the new completion candidates
            // go through base-column extraction.
            foreach ($groupByColumns as $column) {
                $normalized = SortExpressionHelper::normalize($column);

                if ('' === $normalized || in_array($normalized, $normalizedGroupBy, true)) {
                    continue;
                }

                $normalizedGroupBy[] = $normalized;
                $dedupedGroupBy[]    = $column;
            }

            foreach ([...$ungroupedSelectColumns, ...$expressionSelectColumns, ...$orderByColumns] as $column) {
                if (str_contains($column, '{{count}}') || in_array($column, $aggregateSafeExpressions, true)
                    || in_array(SortExpressionHelper::normalize(SortExpressionHelper::unwrapParentheses($column)), $selectedAggregateAliases, true)) {
                    continue;
                }

                foreach ($this->extractBaseColumns($column) as $baseColumn) {
                    $normalized = SortExpressionHelper::normalize($baseColumn);

                    if ('' === $normalized
                        || in_array($normalized, $normalizedGroupBy, true)
                        || isset($normalizedAggregatorKeys[$normalized])
                    ) {
                        continue;
                    }

                    $normalizedGroupBy[] = $normalized;
                    $dedupedGroupBy[]    = $baseColumn;
                }
            }

            if ($dedupedGroupBy !== $groupByColumns) {
                $queryBuilder->resetQueryPart('groupBy');
                $queryBuilder->addGroupBy(...$dedupedGroupBy);
            }
        }

        // Generate a count query in case a formula needs total number. It is
        // a scalar total over the filtered rows, so grouping, ordering and
        // having from the report query must not leak into it (a grouped
        // count would return one row per group).
        $countQuery = clone $queryBuilder;
        $countQuery->resetQueryPart('groupBy');
        $countQuery->resetQueryPart('orderBy');
        $countQuery->resetQueryPart('having');
        $countQuery->select('COUNT(*) as count');

        $countSql = sprintf('(%s)', $countQuery->getSQL());

        // Replace {{count}} with the count query
        array_walk($selectColumns, function (&$columnValue, $columnIndex) use ($countSql): void {
            if (str_contains($columnValue, '{{count}}')) {
                $columnValue = str_replace('{{count}}', $countSql, $columnValue);
            }
        });
        $orderByParts = $queryBuilder->getQueryPart('orderBy') ?? [];
        foreach ($orderByParts as $index => $orderByPart) {
            if (is_string($orderByPart) && str_contains($orderByPart, '{{count}}')) {
                $orderByParts[$index] = str_replace('{{count}}', $countSql, $orderByPart);
            }
        }
        $queryBuilder->setQueryPart('orderBy', $orderByParts);

        // DBAL 4 requires at least one expression, so an empty list is skipped
        if ([] !== $selectColumns) {
            $queryBuilder->addSelect(...$selectColumns);
        }

        // Add Aggregators
        $aggregatorSelect = [];

        if ($aggregators && $groupByOptions) {
            foreach ($aggregators as $aggregator) {
                if (!is_array($aggregator) || !isset($aggregator['function'], $aggregator['column'])
                    || !is_string($aggregator['column']) || '' === $aggregator['column']
                    || !in_array(strtoupper((string) $aggregator['function']), ['COUNT', 'AVG', 'SUM', 'MIN', 'MAX'], true)) {
                    continue;
                }
                $function   = strtoupper((string) $aggregator['function']);
                $definition = $options['columns'][$aggregator['column']] ?? [];
                if (!is_array($definition)) {
                    $definition = [];
                }
                if (isset($definition['channelData']) && is_array($definition['channelData'])) {
                    $columnSelect = trim(SortExpressionHelper::buildChannelCaseSelect($definition['channelData']));
                } elseif (isset($definition['formula']) && is_string($definition['formula'])
                    && !$this->hasOuterAggregate($definition['formula'])) {
                    $columnSelect = $definition['formula'];
                } else {
                    // Plain column, or a formula that already aggregates
                    // (COUNT(MAX(fs.id)) would nest aggregate functions):
                    // aggregate the underlying field.
                    $columnSelect = $aggregator['column'];
                }
                $columnSelect = str_replace('{{count}}', $countSql, $columnSelect);

                $aggregatorSelect[] = sprintf("%s(%s) AS '%s %s'", $function, $columnSelect, $function, $aggregator['column']);
            }

            if ([] !== $aggregatorSelect) {
                $queryBuilder->addSelect(...$aggregatorSelect);
            }
        }

        return $queryBuilder;
    }

    /**
     * Wraps a displayed aggregator target so it can stay in SELECT without
     * joining GROUP BY: the single distinct value in the group, or NULL when
     * the group holds several (an id cell must not silently pick one).
     */
    private function buildAggregateSafeSelect(string $expression): string
    {
        return sprintf('CASE WHEN COUNT(DISTINCT %s) = 1 AND COUNT(*) = COUNT(%s) THEN MAX(%s) END', $expression, $expression, $expression);
    }

    /**
     * Aggregate functions and subqueries cannot be nested inside the
     * COUNT(DISTINCT ...) / MAX(...) wrapper, so formulas already containing
     * them keep the plain expression path.
     */
    private function canWrapAggregateSafe(string $expression): bool
    {
        // String literals may contain aggregate-looking text ('MAX('); they
        // must not block wrapping.
        $expression = preg_replace("/'(?:\\\\.|[^'\\\\])*'/", "''", $expression) ?? '';
        $expression = preg_replace('/"(?:\\\\.|[^"\\\\])*"/', '""', $expression) ?? '';

        if (str_contains($expression, '{{count}}') || preg_match('/\bSELECT\b/i', $expression)) {
            return false;
        }

        return !preg_match('/\b(?:'.implode('|', self::AGGREGATE_FUNCTIONS).')\s*\(/i', $expression);
    }

    /**
     * Whether the expression contains an aggregate function at its own level
     * (aggregates inside a subquery belong to that subquery's scope). Such a
     * formula cannot be grouped by, nor aggregated again.
     */
    private function hasOuterAggregate(string $expression): bool
    {
        $expression = preg_replace("/'(?:\\\\.|[^'\\\\])*'/", "''", $expression) ?? '';
        $expression = preg_replace('/"(?:\\\\.|[^"\\\\])*"/', '""', $expression) ?? '';
        $expression = $this->removeSubqueries($expression);

        return (bool) preg_match('/\b(?:'.implode('|', self::AGGREGATE_FUNCTIONS).')\s*\(/i', $expression);
    }

    /**
     * The expression a column's value comes from: the channel CASE, its
     * formula, or the quoted plain column.
     *
     * @param array<string, mixed> $definition
     */
    private function baseExpression(string $field, array $definition): string
    {
        if (isset($definition['channelData']) && is_array($definition['channelData'])) {
            return trim(SortExpressionHelper::buildChannelCaseSelect($definition['channelData']));
        }
        if (isset($definition['formula']) && is_string($definition['formula'])) {
            return $definition['formula'];
        }

        return $this->sanitizeColumnName($field);
    }

    /**
     * The expression a grouped column groups by.
     *
     * @param array<string, mixed> $definition
     */
    private function groupingExpression(string $field, array $definition): string
    {
        if (isset($definition['groupByFormula']) && is_string($definition['groupByFormula'])) {
            return $definition['groupByFormula'];
        }
        if (isset($definition['channelData']) && is_array($definition['channelData'])) {
            return trim(SortExpressionHelper::buildChannelCaseSelect($definition['channelData']));
        }
        if (isset($definition['formula']) && is_string($definition['formula'])
            && !$this->hasOuterAggregate($definition['formula'])) {
            return $definition['formula'];
        }

        return $field;
    }

    private function normalizeOrderDirection(mixed $direction): string
    {
        return is_string($direction) && 'DESC' === strtoupper(trim($direction)) ? 'DESC' : 'ASC';
    }

    /**
     * @return array<int, array{0: string, 1: string}> [column, direction] pairs
     */
    private function normalizeOrderOptions(mixed $order): array
    {
        $pairs = [];
        $add   = function (mixed $column, mixed $direction = null) use (&$pairs): void {
            if (!is_string($column) || '' === trim($column)) {
                return;
            }
            $column = trim($column);
            // A string may carry its own direction and/or several sorts.
            foreach (SortExpressionHelper::split($column) as $part) {
                $part      = trim($part);
                $partDir   = $direction;
                if (preg_match('/^(.*\S)\s+(ASC|DESC)$/i', $part, $matches)) {
                    $part    = $matches[1];
                    $partDir = $matches[2];
                }
                if ('' !== $part) {
                    $pairs[] = [$part, $this->normalizeOrderDirection($partDir)];
                }
            }
        };

        if (is_string($order)) {
            $add($order);
        } elseif (is_array($order)) {
            if (isset($order['column'])) {
                $add($order['column'], $order['direction'] ?? null);
            } elseif (2 === count($order) && isset($order[0], $order[1]) && is_string($order[0]) && is_string($order[1])
                && !preg_match('/\s+(ASC|DESC)$/i', trim($order[0]))
                && (in_array(strtoupper(trim($order[1])), ['ASC', 'DESC'], true)
                    || preg_match('/^(ASC|DESC)\b/i', trim($order[1]))
                    || preg_match('/^[A-Za-z]+$/', trim($order[1])))) {
                // Flat [column, direction] pair; a malformed direction
                // normalizes to ASC instead of becoming a sort expression.
                $add($order[0], $order[1]);
            } else {
                foreach ($order as $entry) {
                    if (is_string($entry)) {
                        $add($entry);
                    } elseif (is_array($entry) && isset($entry['column'])) {
                        $add($entry['column'], $entry['direction'] ?? null);
                    } elseif (is_array($entry) && isset($entry[0])) {
                        $add($entry[0], $entry[1] ?? null);
                    }
                }
            }
        }

        return $pairs;
    }

    /**
     * Returns the outer-level column references contained in a SELECT/ORDER BY
     * expression (e.g. ph.date_hit inside DATE(ph.date_hit)), so the GROUP BY
     * completion can group them individually instead of appending the whole
     * expression as an opaque string.
     *
     * String literals, aggregate-function arguments and subquery contents are
     * skipped: those identifiers are aggregated or belong to another query scope
     * and must never be pulled into the outer GROUP BY.
     *
     * @return string[]
     */
    private function extractBaseColumns(string $expression): array
    {
        // Strip string literals so their contents are never scanned. MySQL
        // treats both single- and double-quoted strings as literals (FocusBundle
        // and several channel subscribers write conditions like fs.type = "view").
        // A doubled-quote alternative in the pattern would let one match span
        // from a literal's closing quote to the next literal's opening quote,
        // swallowing everything between them (including subquery parens), so
        // escapes are handled by the \\. branch instead.
        $expression = preg_replace("/'(?:\\\\.|[^'\\\\])*'/", "''", $expression) ?? '';
        $expression = preg_replace('/"(?:\\\\.|[^"\\\\])*"/', '""', $expression) ?? '';

        // Remove subqueries and aggregate-function calls, arguments included:
        // those identifiers are aggregated or belong to another query scope.
        // Each pass may reveal new candidates, hence the loop.
        $previous = null;
        while ($previous !== $expression) {
            $previous   = $expression;
            $expression = $this->removeSubqueries($expression);
            $expression = $this->removeAggregateCalls($expression);
        }

        // CAST/CONVERT target types and collation names are not columns:
        // CAST(x AS CHAR), CONVERT(x, SIGNED), x COLLATE utf8mb4_bin.
        $expression = (string) preg_replace(
            '/\bAS\s+(?:CHAR|SIGNED|UNSIGNED|BINARY|DATE|DATETIME|TIME|TIMESTAMP|JSON|DECIMAL|INTEGER|INT|FLOAT|DOUBLE|REAL)\b/i',
            ' ',
            $expression
        );
        $expression = (string) preg_replace('/\bCOLLATE\s+`?[A-Za-z0-9_]+`?/i', ' ', $expression);
        $expression = (string) preg_replace('/\bCHARACTER\s+SET\s+`?[A-Za-z0-9_]+`?/i', ' ', $expression);

        // Remove the names of the remaining scalar function calls (DATE, CONCAT, …)
        // so only their arguments are scanned for column references.
        $expression = (string) preg_replace('/\b[A-Za-z_][A-Za-z0-9_]*\s*(?=\()/', ' ', $expression);

        // Match optionally qualified identifiers. Backtick-quoted parts may
        // start with a digit (auto-generated aliases like `8e296a06`) or
        // contain spaces; unquoted parts follow the usual identifier rules.
        $identifier = '(?:`([^`]+)`|([A-Za-z_][A-Za-z0-9_$]*))';
        if (!preg_match_all('/'.$identifier.'(?:\.'.$identifier.')?/', $expression, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $columns = [];
        foreach ($matches[0] as $index => [$match, $offset]) {
            $first  = '' !== $matches[1][$index][0] ? $matches[1][$index][0] : $matches[2][$index][0];
            $second = '' !== ($matches[3][$index][0] ?? '') ? $matches[3][$index][0] : ($matches[4][$index][0] ?? '');

            if (in_array(strtoupper($first), self::SQL_KEYWORD_TOKENS, true)) {
                continue;
            }
            if (in_array(strtoupper($first), self::AGGREGATE_FUNCTIONS, true) && '' === $second) {
                // A bare aggregate name followed by another identifier is an
                // aggregate alias ('COUNT e.id'), not a column; followed by
                // an operator or the end it is a column named e.g. count.
                $rest = ltrim(substr($expression, $offset + strlen($match)));
                if ('' !== $rest && preg_match('/^[A-Za-z_`]/', $rest)) {
                    continue;
                }
            }

            $quotePart = static fn (string $part): string => preg_match('/^[A-Za-z_][A-Za-z0-9_$]*$/', $part)
                ? $part
                : '`'.str_replace('`', '``', $part).'`';
            $columns[] = '' !== $second
                ? $quotePart($first).'.'.$quotePart($second)
                : $quotePart($first);
        }

        return array_values(array_unique($columns));
    }

    /**
     * Removes every parenthesized group whose content starts with SELECT
     * (subqueries at any nesting depth); identifiers inside them belong to the
     * subquery's own scope, not to the outer GROUP BY.
     */
    private function removeSubqueries(string $expression): string
    {
        $pos = 0;
        while (false !== ($open = strpos($expression, '(', $pos))) {
            $close = $this->findMatchingParenthesis($expression, $open);
            if (-1 === $close) {
                break;
            }

            if (preg_match('/^\s*SELECT\b/i', substr($expression, $open + 1, $close - $open - 1))) {
                $expression = substr($expression, 0, $open).' '.substr($expression, $close + 1);
                $pos        = $open;
            } else {
                $pos = $open + 1;
            }
        }

        return $expression;
    }

    /**
     * Removes aggregate-function calls together with their arguments.
     */
    private function removeAggregateCalls(string $expression): string
    {
        $pattern = '/\b(?:'.implode('|', self::AGGREGATE_FUNCTIONS).')\s*\(/i';
        if (!preg_match_all($pattern, $expression, $matches, PREG_OFFSET_CAPTURE)) {
            return $expression;
        }

        // Remove from rightmost to leftmost so the offsets stay valid.
        foreach (array_reverse($matches[0]) as [$call, $offset]) {
            $open  = $offset + strlen($call) - 1;
            $close = $this->findMatchingParenthesis($expression, $open);
            if (-1 !== $close) {
                $expression = substr($expression, 0, $offset).' '.substr($expression, $close + 1);
            }
        }

        return $expression;
    }

    /**
     * Returns the index of the closing parenthesis matching the one at $open,
     * or -1 when unbalanced.
     */
    private function findMatchingParenthesis(string $expression, int $open): int
    {
        $length = strlen($expression);
        $depth  = 0;
        for ($i = $open; $i < $length; ++$i) {
            if ('(' === $expression[$i]) {
                ++$depth;
            } elseif (')' === $expression[$i]) {
                --$depth;
                if (0 === $depth) {
                    return $i;
                }
            }
        }

        return -1;
    }

    private function applyFilters(array $filters, TrackingQueryBuilder $queryBuilder, array $filterDefinitions): void
    {
        $expr     = $queryBuilder->expr();
        $orGroups = [];
        $andGroup = [];

        if (count($filters)) {
            foreach ($filters as $i => $filter) {
                $exprFunction = $filter['expr'] ?? $filter['condition'];
                $paramName    = sprintf('i%dc%s', $i, InputHelper::alphanum($filter['column']));

                if (!$this->isEmptyValueSupportedCondition($exprFunction) && !is_array($filter['value']) && '' === trim((string) $filter['value'])) {
                    // Ignore empty values before applying glue so they do not create empty OR groups.
                    continue;
                }

                if (array_key_exists('glue', $filter) && 'or' === $filter['glue']) {
                    if ([] !== $andGroup) {
                        $orGroups[] = CompositeExpression::and(...$andGroup);
                        $andGroup   = [];
                    }
                }

                $filterDefinition = $filterDefinitions[$filter['column']] ?? [];

                $conditionEvent = new ReportFilterConditionEvent($this->entity, $filter, $filterDefinition, $queryBuilder);
                $this->dispatcher->dispatch($conditionEvent);
                if (null !== $conditionEvent->getCondition()) {
                    $andGroup[] = $conditionEvent->getCondition();
                    continue;
                }

                $tagCondition = $this->getTagCondition($filter);
                if ($tagCondition) {
                    $andGroup[] = $tagCondition;
                    continue;
                }

                $dncCondition = $this->getDncCondition($filter);
                if ($dncCondition) {
                    $andGroup[] = $dncCondition;
                    continue;
                }

                $type            = $filterDefinition['type'] ?? null;
                $isRelativeDate   = in_array($type, ['date', 'datetime', DateType::class, DateTimeType::class], true)
                    && !in_array($exprFunction, ['like', 'notLike', 'startsWith', 'endsWith', 'contains'], true)
                    && RelativeDateHelper::isRelative($filter['value']);
                if ($isRelativeDate) {
                    if (isset($filterDefinition['formula'])) {
                        $filter['column'] = $filterDefinition['formula'];
                    }
                    if (RelativeDateHelper::isAnniversary($filter['value'])) {
                        if (!in_array($exprFunction, ['empty', 'notEmpty'], true)) {
                            $filter['column'] = sprintf("DATE_FORMAT(%s, '%%m-%%d')", $filter['column']);
                            $filter['value']  = RelativeDateHelper::resolveAnniversary($filter['value']);
                        }
                    } else {
                        $range = RelativeDateHelper::resolveRange($filter['value'], in_array($type, ['date', DateType::class], true));
                        if (in_array($exprFunction, ['eq', 'neq'], true)) {
                            $startParam = $paramName.'Start';
                            $endParam   = $paramName.'End';
                            $queryBuilder->setParameter($startParam, $range['start']);
                            $queryBuilder->setParameter($endParam, $range['end']);
                            $rangeExpression = 'eq' === $exprFunction
                                ? CompositeExpression::and($expr->gte($filter['column'], ':'.$startParam), $expr->lte($filter['column'], ':'.$endParam))
                                : CompositeExpression::or($expr->isNull($filter['column']), $expr->lt($filter['column'], ':'.$startParam), $expr->gt($filter['column'], ':'.$endParam));
                            $andGroup[] = $rangeExpression;

                            continue;
                        }

                        $filter['value'] = RelativeDateHelper::isCalendarPeriod($filter['value']) || in_array($type, ['date', DateType::class], true)
                            ? (in_array($exprFunction, ['gt', 'lte'], true) ? $range['end'] : $range['start'])
                            : RelativeDateHelper::resolveInstant($filter['value'], false);
                    }
                }

                switch ($exprFunction) {
                    case 'notEmpty':
                        $andGroup[] = $expr->isNotNull($filter['column']);
                        if ($this->doesColumnSupportEmptyValue($filter, $filterDefinitions)) {
                            $andGroup[] = $expr->neq($filter['column'], $expr->literal(''));
                        }
                        break;
                    case 'empty':
                        $expression = $queryBuilder->expr()->or(
                            $queryBuilder->expr()->isNull($filter['column'])
                        );
                        if ($this->doesColumnSupportEmptyValue($filter, $filterDefinitions)) {
                            $expression = $expression->with(
                                $queryBuilder->expr()->eq($filter['column'], $expr->literal(''))
                            );
                        }

                        $andGroup[] = $expression;
                        break;
                    case 'neq':
                        $columnValue = ":{$paramName}";
                        $expression  = $queryBuilder->expr()->or(
                            $queryBuilder->expr()->isNull($filter['column']),
                            $queryBuilder->expr()->{$exprFunction}($filter['column'], $columnValue)
                        );
                        $queryBuilder->setParameter($paramName, $filter['value']);
                        $andGroup[] = $expression;
                        break;
                    default:
                        $columnValue = ":{$paramName}";
                        if (!$isRelativeDate && isset($filterDefinition['formula'])) {
                            $filter['column'] = $filterDefinition['formula'];
                        }
                        switch ($type) {
                            case 'bool':
                            case 'boolean':
                                if ((int) $filter['value'] > 1) {
                                    // Ignore the "reset" value of "2"
                                    break 2;
                                }

                                $queryBuilder->setParameter($paramName, $filter['value'], 'boolean');
                                break;

                            case 'float':
                                $columnValue = (float) $filter['value'];
                                break;

                            case 'int':
                            case 'integer':
                                $columnValue = (int) $filter['value'];
                                break;

                            case 'text':
                            case 'string':
                            case 'email':
                            case 'url':
                            case 'datetime':
                                switch ($exprFunction) {
                                    case 'like':
                                    case 'notLike':
                                        $filter['value'] = !str_contains($filter['value'], '%') ? '%'.$filter['value'].'%' : $filter['value'];
                                        break;
                                    case 'startsWith':
                                        $exprFunction    = 'like';
                                        $filter['value'] .= '%';
                                        break;
                                    case 'endsWith':
                                        $exprFunction    = 'like';
                                        $filter['value'] = '%'.$filter['value'];
                                        break;
                                    case 'contains':
                                        $exprFunction    = 'like';
                                        $filter['value'] = '%'.$filter['value'].'%';
                                        break;
                                }

                                $queryBuilder->setParameter($paramName, $filter['value']);
                                break;

                            default:
                                $queryBuilder->setParameter($paramName, $filter['value']);
                        }
                        $andGroup[] = $expr->{$exprFunction}($filter['column'], $columnValue);
                }
            }
        }

        if ([] !== $orGroups) {
            // Add the remaining $andGroup to the rest of the $orGroups if exists so we don't miss it.
            if ([] !== $andGroup) {
                $orGroups[] = CompositeExpression::and(...$andGroup);
            }

            if (1 === count($orGroups)) {
                $queryBuilder->andWhere($orGroups[0]);
            } else {
                $queryBuilder->andWhere(CompositeExpression::or(...$orGroups));
            }
        } elseif ([] !== $andGroup) {
            $queryBuilder->andWhere(CompositeExpression::and(...$andGroup));
        }
    }

    /**
     * @param array<string, mixed> $filter
     */
    public function getTagCondition(array $filter): ?string
    {
        if ('tag' !== $filter['column']) {
            return null;
        }

        $tagSubQuery = $this->db->createQueryBuilder();
        $tagSubQuery->select('DISTINCT lead_id')
            ->from(MAUTIC_TABLE_PREFIX.'lead_tags_xref', 'ltx');

        if (in_array($filter['condition'], ['in', 'notIn']) && !empty($filter['value'])) {
            // Cast every tag id to an integer so the inlined IN list can never carry SQL.
            $tagIds = array_map(static fn ($value): string => (string) (int) $value, (array) $filter['value']);
            $tagSubQuery->where($tagSubQuery->expr()->in('ltx.tag_id', $tagIds));
        }

        if (in_array($filter['condition'], ['in', 'notEmpty'])) {
            return $tagSubQuery->expr()->in('l.id', $tagSubQuery->getSQL());
        }
        if (in_array($filter['condition'], ['notIn', 'empty'])) {
            return $tagSubQuery->expr()->notIn('l.id', $tagSubQuery->getSQL());
        }

        return null;
    }

    /**
     * Get the Do Not Contact (DNC) condition for a query based on the provided filter.
     *
     * @param array{
     *     column: string,
     *     condition: string,
     *     value: string[]
     * } $filter The filter array containing 'column', 'condition', and 'value' keys
     */
    public function getDncCondition(array $filter): ?string
    {
        if ('dnc_preferences' !== $filter['column']) {
            return null;
        }

        // Handle empty/notEmpty conditions early to avoid unnecessary processing
        if (in_array($filter['condition'], ['empty', 'notEmpty'], true)) {
            $operator = 'empty' === $filter['condition'] ? 'NOT IN' : 'IN';

            return sprintf(
                'l.id %s (SELECT DISTINCT lead_id FROM %slead_donotcontact)',
                $operator,
                MAUTIC_TABLE_PREFIX
            );
        }

        // Parse and validate filter values
        $conditions = array_map(
            function (string $item): array {
                $parts = explode(':', $item);
                if (2 !== count($parts)) {
                    throw new \InvalidArgumentException('Invalid DNC filter format');
                }

                return [
                    'channel' => $this->db->quote($parts[0]),
                    'reason'  => (int) $parts[1],
                ];
            },
            $filter['value']
        );

        if ([] === $conditions) {
            return null;
        }

        // Build the subquery
        $dncSubQuery = $this->db->createQueryBuilder()
            ->select('DISTINCT lead_id')
            ->from(MAUTIC_TABLE_PREFIX.'lead_donotcontact', 'ldnc')
            ->where(implode(' OR ', array_map(
                fn (array $condition): string => sprintf(
                    '(ldnc.channel = %s AND ldnc.reason = %d)',
                    $condition['channel'],
                    $condition['reason']
                ),
                $conditions
            )));

        // Generate final condition
        $operator = 'in' === $filter['condition'] ? 'IN' : 'NOT IN';

        return sprintf('l.id %s (%s)', $operator, $dncSubQuery->getSQL());
    }

    /**
     * We must sanitize the table aliases as they might be auto generated.
     * Aliases like "8e296a06" makes MySql to think it is a number.
     * Expects param in format "table_alias.column_name".
     */
    private function sanitizeColumnName(string $fullColumnName): string
    {
        // Quote every part; a column without a table prefix (unique_hits)
        // quotes as a single identifier instead of warning on a missing part.
        return implode('.', array_map(
            static fn (string $part): string => '`'.str_replace('`', '``', $part).'`',
            explode('.', $fullColumnName)
        ));
    }

    /**
     * @param array<string, mixed> $filter
     * @param mixed[]              $filterDefinitions
     */
    private function doesColumnSupportEmptyValue(array $filter, array $filterDefinitions): bool
    {
        $type = $filterDefinitions[$filter['column']]['type'] ?? null;

        return !in_array($type, ['date', 'datetime'], true);
    }

    private function isEmptyValueSupportedCondition(string $condition): bool
    {
        return in_array($condition, ['empty', 'notEmpty', 'neq'], true);
    }
}
