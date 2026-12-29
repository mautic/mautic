<?php

namespace Mautic\LeadBundle\Segment\Query\Expression;

use Doctrine\DBAL\Query\Expression\ExpressionBuilder as BaseExpressionBuilder;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\LeadBundle\Segment\Exception\SegmentQueryException;

final class ExpressionBuilder extends BaseExpressionBuilder
{
    public const string REGEXP   = 'REGEXP';

    public const string BETWEEN  = 'BETWEEN';

    private const string IN_LAST = 'inLast';

    private const string IN_NEXT = 'inNext';

    /**
     * DBAL 4 types the comparison operands as string; DBAL 3 accepted any scalar and
     * cast it while building the SQL. Segment filters still pass ints and floats
     * (contact ids, counts, timestamps), so they are cast here rather than at every
     * call site.
     */
    public function eq(string|int|float $x, string|int|float $y): string
    {
        return parent::eq((string) $x, (string) $y);
    }

    public function neq(string|int|float $x, string|int|float $y): string
    {
        return parent::neq((string) $x, (string) $y);
    }

    public function lt(string|int|float $x, string|int|float $y): string
    {
        return parent::lt((string) $x, (string) $y);
    }

    public function lte(string|int|float $x, string|int|float $y): string
    {
        return parent::lte((string) $x, (string) $y);
    }

    public function gt(string|int|float $x, string|int|float $y): string
    {
        return parent::gt((string) $x, (string) $y);
    }

    public function gte(string|int|float $x, string|int|float $y): string
    {
        return parent::gte((string) $x, (string) $y);
    }

    /**
     * Creates a between comparison expression.
     *
     * @throws SegmentQueryException
     */
    public function between(string $x, array $arr): string
    {
        if (2 !== count($arr)) {
            throw new SegmentQueryException('Between expression expects second argument to be an array with exactly two elements');
        }

        return $x.' '.self::BETWEEN.' '.$this->comparison($arr[0], 'AND', $arr[1]);
    }

    /**
     * Creates a not between comparison expression.
     *
     * First argument is considered the left expression and the second is the right expression.
     * When converted to string, it will generated a <left expr> = <right expr>. Example:
     *
     *     [php]
     *     // u.id = ?
     *     $expr->eq('u.id', '?');
     *
     * @throws SegmentQueryException
     */
    public function notBetween(string $x, array $arr): string
    {
        return 'NOT '.$this->between($x, $arr);
    }

    /**
     * Creates an equality comparison expression with the given arguments.
     *
     * First argument is considered the left expression and the second is the right expression.
     * When converted to string, it will generated a <left expr> = <right expr>. Example:
     *
     *     [php]
     *     // u.id = ?
     *     $expr->eq('u.id', '?');
     */
    public function regexp(string $x, string $y): string
    {
        return $this->comparison($x, self::REGEXP, $y);
    }

    /**
     * Creates an equality comparison expression with the given arguments.
     *
     * First argument is considered the left expression and the second is the right expression.
     * When converted to string, it will generated a <left expr> = <right expr>. Example:
     *
     *     [php]
     *     // u.id = ?
     *     $expr->eq('u.id', '?');
     */
    public function notRegexp(string $x, string $y): string
    {
        return 'NOT '.$this->comparison($x, self::REGEXP, $y);
    }

    /**
     * Puts argument into EXISTS mysql function.
     */
    public function exists(string $input): string
    {
        return $this->func('EXISTS', $input);
    }

    /**
     * Puts argument into NOT EXISTS mysql function.
     */
    public function notExists(string $input): string
    {
        return $this->func('NOT EXISTS', $input);
    }

    /**
     * Creates a functional expression.
     *
     * @param string           $func any function to be applied on $x
     * @param string           $x    the left expression
     * @param string|int|array $y    the placeholder or the array of values to be used by IN() comparison
     */
    public function func(string $func, string $x, $y = null): string
    {
        $functionArguments = func_get_args();
        $additionArguments = array_splice($functionArguments, 2);

        foreach ($additionArguments as $k=> $v) {
            $additionArguments[$k] = is_numeric($v) && intval($v) === $v ? $v : $this->literal($v);
        }

        return $func.'('.$x.(count($additionArguments) ? ', ' : '').implode(',', $additionArguments).')';
    }

    /**
     * Creates a between comparison expression for inTheLast operator.
     */
    public function inLast(string $x, string $y): string
    {
        return $this->between($x, [$y, $this->getCurrentDate(self::IN_LAST)]);
    }

    /**
     * Creates a between comparison expression for inTheNext operator.
     */
    public function inNext(string $x, string $y): string
    {
        return $this->between($x, [$this->getCurrentDate(self::IN_NEXT), $y]);
    }

    private function getCurrentDate(string $operator): string
    {
        $timeStamps = [
            self::IN_LAST => ' 23:59:59',
            self::IN_NEXT => ' 00:00:00',
        ];

        return $this->literal(new DateTimeHelper()->toUtcString('Y-m-d').$timeStamps[$operator]);
    }
}
