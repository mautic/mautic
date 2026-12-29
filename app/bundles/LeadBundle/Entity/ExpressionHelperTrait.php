<?php

namespace Mautic\LeadBundle\Entity;

use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Doctrine\DBAL\Query\QueryBuilder;

trait ExpressionHelperTrait
{
    /**
     * @param QueryBuilder|\Doctrine\ORM\QueryBuilder $q
     * @param string|mixed[]                          $parameter
     * @param bool|null                               $includeIsNull null to auto determine based on operator
     *
     * @return mixed
     */
    public function generateFilterExpression($q, string $column, string $operator, string|array $parameter, $includeIsNull, ?CompositeExpression $appendTo = null)
    {
        // in/notIn for dbal will use a raw array
        if (!is_array($parameter) && !str_starts_with($parameter, ':')) {
            $parameter = ":{$parameter}";
        }

        $includeIsNull ??= in_array($operator, ['neq', 'notLike', 'notIn'], true);

        if ($includeIsNull) {
            $expr = $q->expr()->or(
                $q->expr()->{$operator}($column, $parameter),
                $q->expr()->isNull($column)
            );
        } else {
            $expr = $q->expr()->{$operator}($column, $parameter);
        }

        if ($appendTo) {
            return $appendTo->with($expr);
        }

        return $expr;
    }
}
