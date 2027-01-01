<?php

declare(strict_types=1);

namespace Mautic\ReportBundle\Helper;

/**
 * Shared sort-expression handling for the report builder and model, so the
 * sort mapping the builder produces is keyed and split exactly the way the
 * model looks sorts up in it.
 */
final class SortExpressionHelper
{
    /**
     * Reduces a column reference to a comparable key: quoting, whitespace and
     * letter case are ignored, so `ph`.`url` matches ph.URL.
     */
    public static function normalize(string $column): string
    {
        return strtolower((string) preg_replace('/[`"\s]+/', '', $column));
    }

    /**
     * Splits an ORDER BY part on top-level commas, so a part carrying several
     * sorts ('e.id DESC, e.name ASC') is handled sort by sort. Commas inside
     * parentheses or string literals belong to the expression.
     *
     * @return string[]
     */
    public static function split(string $orderBy): array
    {
        $parts  = [];
        $depth  = 0;
        $quote  = null;
        $start  = 0;
        $length = strlen($orderBy);

        for ($i = 0; $i < $length; ++$i) {
            $char = $orderBy[$i];

            if (null !== $quote) {
                if ('\\' === $char) {
                    ++$i;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ("'" === $char || '"' === $char || '`' === $char) {
                $quote = $char;
            } elseif ('(' === $char) {
                ++$depth;
            } elseif (')' === $char) {
                --$depth;
            } elseif (',' === $char && 0 === $depth) {
                $parts[] = substr($orderBy, $start, $i - $start);
                $start   = $i + 1;
            }
        }

        $parts[] = substr($orderBy, $start);

        return $parts;
    }

    /**
     * Removes parentheses wrapping the whole expression, so a sort written as
     * (IFNULL(tr.unique_hits, 0)) still matches the displayed formula.
     */
    public static function unwrapParentheses(string $expression): string
    {
        $expression = trim($expression);

        while (str_starts_with($expression, '(')
            && self::findMatchingParenthesis($expression, 0) === strlen($expression) - 1) {
            $expression = trim(substr($expression, 1, -1));
        }

        return $expression;
    }

    /**
     * Builds the CASE expression resolving a virtual channel.* field, shared
     * by the builder (SELECT/GROUP BY/sort mapping) and the model (saved
     * sort) so both order by exactly the expression that is selected.
     *
     * @param array<mixed> $channelData ['channelName' => ['prefix' => XX, 'column' => 'XX.XX']]
     */
    public static function buildChannelCaseSelect(array $channelData): string
    {
        $case = 'CASE';

        foreach ($channelData as $data) {
            if (is_array($data) && isset($data['column']) && is_string($data['column']) && '' !== $data['column']) {
                $case .= ' WHEN '.$data['column'].' IS NOT NULL THEN '.$data['column'];
            }
        }

        return $case.' ELSE NULL END';
    }

    /**
     * Returns the index of the closing parenthesis matching the one at $open,
     * or -1 when unbalanced.
     */
    private static function findMatchingParenthesis(string $expression, int $open): int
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
}
