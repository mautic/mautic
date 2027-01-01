<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Helper;

use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\LeadBundle\Segment\OperatorOptions;

/**
 * Helper class custom field operations.
 */
final class CustomFieldHelper
{
    public const TYPE_BOOLEAN = 'boolean';

    public const TYPE_NUMBER  = 'number';

    public const TYPE_SELECT  = 'select';

    /**
     * Fixes value type for specific field types.
     *
     * @param string $type
     * @param mixed  $value
     *
     * @return mixed
     */
    public static function fixValueType($type, $value)
    {
        if (null === $value) {
            // do not transform null values
            return null;
        }

        return match ($type) {
            self::TYPE_NUMBER  => is_numeric($value) || '' === $value ? (float) $value : $value,
            self::TYPE_BOOLEAN => (bool) $value,
            self::TYPE_SELECT  => is_scalar($value) ? (string) $value : $value,
            default            => $value,
        };
    }

    /**
     * @deprecated use the correctly spelled `fieldValueTransformer` instead
     *
     * @param mixed $value This value can be at least array, string, null and maybe others
     *
     * @return mixed|string|null
     */
    public static function fieldValueTransfomer(array $field, $value, ?DateTimeHelper $dateTimeHelper = null): mixed
    {
        return self::fieldValueTransformer($field, $value, null, $dateTimeHelper);
    }

    /**
     * @param array<string, mixed> $field
     * @param mixed                $value This value can be at least array, string, null and maybe others
     *
     * @return mixed|string|null
     */
    public static function fieldValueTransformer(array $field, mixed $value, ?string $operator = null, ?DateTimeHelper $dateTimeHelper = null): mixed
    {
        $type = $field['type'];

        if (null === $value || is_array($value) || !in_array($type, ['datetime', 'date', 'time'])) {
            // Do not transform null, array, and non-date type values
            return $value;
        }

        if (is_string($value)) {
            $value = trim($value);
        }

        // Reject empty values and zero-date placeholders before date parsing.
        if ('' === $value || (is_string($value) && preg_match('/^0000-00-00(?:$|[ T])/', $value))) {
            return null;
        }

        if (!$value instanceof \DateTimeInterface && !is_string($value)) {
            throw new \InvalidArgumentException('Wrong type given. String or DateTimeInterface expected.');
        }

        if (OperatorOptions::IN_NEXT === $operator) {
            $type = OperatorOptions::IN_NEXT;
        } elseif (OperatorOptions::IN_LAST === $operator) {
            $type = OperatorOptions::IN_LAST;
        }

        // A calendar date has no instant to shift across a timezone transition.
        if ('date' === $type && is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $dateParts)) {
            return checkdate((int) $dateParts[2], (int) $dateParts[3], (int) $dateParts[1]) ? $value : null;
        }

        if ('time' === $type) {
            // Use the same parser as the fallback for every accepted offset
            // syntax. Timelib warnings identify silent date/clock rollover,
            // without narrowing valid offsets or relative expressions to a regex.
            if (is_string($value)) {
                $parsed = date_parse($value);
                if ($parsed['error_count'] > 0) {
                    return null;
                }
                $normalized = self::normalizeOrdinalDate($value, $parsed);
                if (null === $normalized) {
                    return null;
                }
                if ($normalized !== $value) {
                    $value = $normalized;
                    $parsed = date_parse($value);
                }
                if (self::hasInvalidDateOrClockBeforeReset($value)) {
                    return null;
                }
                if ($parsed['warning_count'] > 0) {
                    // A plain trailing weekday is a relative annotation. Keep
                    // the already completed date and clock before it instead
                    // of letting timelib's weekday adjustment erase them.
                    $weekdayPrefix = self::getValidClockPrefixBeforeWeekday($value);
                    if (null === $weekdayPrefix) {
                        return null;
                    }
                    $parsed = $weekdayPrefix;
                }
                if ($parsed['warning_count'] > 0 || $parsed['error_count'] > 0) {
                    return null;
                }
                $relative = $parsed['relative'] ?? [];
                $hasRelativeCalendar = array_filter(array_intersect_key($relative, array_flip(['year', 'month', 'day'])));
                $hasExplicitClock = (false !== $parsed['hour'] && ($parsed['hour'] || $parsed['minute'] || $parsed['second'] || $parsed['fraction']))
                    || preg_match('/\b(?:midnight|noon)\b|(?<!\d)\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?!\d)/i', $value)
                    || self::hasCompactMidnight($value);
                if (!$parsed['is_localtime'] && $hasRelativeCalendar && !$hasExplicitClock) {
                    return null;
                }
                if (!$parsed['is_localtime'] && false !== $parsed['hour'] && false !== $parsed['minute'] && !array_filter(array_intersect_key($relative, array_flip(['hour', 'minute', 'second'])))) {
                    // Calendar-relative components (including ISO week dates) do
                    // not shift a clock; genuine relative clock arithmetic still
                    // uses the fallback. A local clock has no instant to shift
                    // through a DST gap. Storage intentionally keeps seconds.
                    return sprintf('%02d:%02d:%02d', $parsed['hour'], $parsed['minute'], $parsed['second']);
                }
            }

            $normalizedTime = DateTimeHelper::normalizeTimeValue($value);
            // Reject invalid clock-shaped input instead of letting DateTime roll it over.
            // Relative expressions retain the existing fallback parser below.
            if (null !== $normalizedTime || (is_string($value) && preg_match('/^(?:\d{4}-\d{2}-\d{2}[ T])?\d{1,2}:\d{2}(?::\d{2})?$/D', $value))) {
                return $normalizedTime;
            }
        }

        $dtHelper = $dateTimeHelper ?: new DateTimeHelper($value, null, 'local');
        // Parse standalone dates and times in the configured local timezone.
        $dtHelper->setDateTime($value, in_array($type, ['date', 'time'], true) ? null : DateTimeHelper::FORMAT_DB);

        return match ($type) {
            'datetime'               => $dtHelper->toUtcString('Y-m-d H:i:s'),
            'date'                   => $dtHelper->toLocalString('Y-m-d'),
            'time'                   => $dtHelper->toLocalString('H:i:s'),
            OperatorOptions::IN_NEXT => $dtHelper->toUtcString('Y-m-d').' 23:59:59',
            OperatorOptions::IN_LAST => $dtHelper->toUtcString('Y-m-d').' 00:00:00',
            default                  => $value,
        };
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private static function normalizeOrdinalDate(string $value, array $parsed): ?string
    {
        // Timelib stores an ordinal as January plus its day number and
        // can warn about a valid date. Recognize that parsed date token,
        // independently of separators/position; never repair syntax errors
        // or reinterpret a relative numeric amount as a calendar date.
        preg_match_all('/(?<!\d)(\d{4})-?(\d{3})(?!\d)/', $value, $ordinals, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($ordinals as $ordinal) {
            if ((int) $parsed['year'] !== (int) $ordinal[1][0] || 1 !== $parsed['month'] || (int) $parsed['day'] !== (int) $ordinal[2][0]) {
                continue;
            }
            $year = (int) $ordinal[1][0];
            $day = (int) $ordinal[2][0];
            $daysInYear = checkdate(2, 29, $year) ? 366 : 365;
            if ($year < 1 || $day < 1) {
                return null;
            }
            $date = (new \DateTimeImmutable($ordinal[1][0].'-01-01', new \DateTimeZone('UTC')))->add(new \DateInterval('P'.($day - 1).'D'));
            $candidate = substr($value, 0, $ordinal[0][1]).$date->format('Y-m-d').substr($value, $ordinal[0][1] + strlen($ordinal[0][0]));
            $candidateParsed = date_parse($candidate);
            // A numeric relative amount can resemble year+ordinal and
            // coincide with the date elsewhere in the input. Rewriting
            // a date must preserve the complete relative specification.
            if (0 === $candidateParsed['error_count'] && ($candidateParsed['relative'] ?? []) === ($parsed['relative'] ?? [])) {
                if ($day > $daysInYear) {
                    return null;
                }

                return $candidate;
            }
        }

        return $value;
    }

    private static function hasInvalidDateOrClockBeforeReset(string $value): bool
    {
        // Inspect complete prefixes before a valid reset expression can erase
        // their date/clock warnings. A number consumed by a following relative
        // unit or month name is not an earlier standalone clock.
        preg_match_all('/[a-z]+|@/i', $value, $starts, PREG_OFFSET_CAPTURE);
        // A later timestamp/calendar reset can replace the final year. Keep
        // the first valid completed calendar context before such a reset,
        // rather than borrowing only the final parser result's year.
        $calendarYears = [];
        foreach ([...array_column($starts[0], 1), strlen($value)] as $end) {
            $context = date_parse(substr($value, 0, $end));
            if (0 === $context['error_count'] && 0 === $context['warning_count']
                && false !== $context['year'] && false !== $context['month'] && false !== $context['day']) {
                $calendarYears[$context['month'].'-'.$context['day']] ??= $context['year'];
            }
        }
        foreach ($starts[0] as [$word, $offset]) {
            $rawPrefix = substr($value, 0, $offset);
            $invalidBeforeAmount = false;
            if ('@' !== $word && preg_match('/(?:^|[\s,.])([+-]?\d+)\s*$/D', $rawPrefix, $amount, PREG_OFFSET_CAPTURE)) {
                // Probe this complete lexical context, not a bare number+unit.
                // After a dot the digits may be fractional clock seconds;
                // changing them does not change a relative quantity or date.
                $beforeAmount = substr($rawPrefix, 0, $amount[1][1]);
                $beforeValue = rtrim($beforeAmount, " \t\r\n,.");
                $normalizedBefore = self::normalizeOrdinalDate($beforeValue, date_parse($beforeValue));
                if (null === $normalizedBefore) {
                    $invalidBeforeAmount = true;
                } else {
                    $parsedBefore = date_parse($normalizedBefore);
                    // A following year may complete a yearless leap-day date.
                    // Complete explicit dates and all clock overflows still fail.
                    $invalidBeforeAmount = ($parsedBefore['warning_count'] > 0 && false !== $parsedBefore['year'])
                        || $parsedBefore['hour'] > 23 || $parsedBefore['minute'] > 59 || $parsedBefore['second'] > 59;
                    // Preserve the actual separator after normalizing a valid
                    // ordinal in the preceding context. Never hide its warnings.
                    $beforeAmount = $normalizedBefore.substr($beforeAmount, strlen($beforeValue));
                }
                $one = date_parse($beforeAmount.'1200 '.$word);
                $two = date_parse($beforeAmount.'1300 '.$word);
                $isNumericContext = 0 === $one['error_count'] && 0 === $two['error_count']
                    && 0 === $one['warning_count'] && 0 === $two['warning_count']
                    && (($one['relative'] ?? []) !== ($two['relative'] ?? [])
                        || array_intersect_key($one, array_flip(['year', 'month', 'day'])) !== array_intersect_key($two, array_flip(['year', 'month', 'day'])))
                    && $one['hour'] === $two['hour'] && $one['minute'] === $two['minute'] && $one['second'] === $two['second'];
                if ($isNumericContext && !$invalidBeforeAmount) {
                    continue;
                }
            }
            $prefix = date_parse($rawPrefix);
            $normalized = self::normalizeOrdinalDate($rawPrefix, $prefix);
            if (null !== $normalized && $normalized !== $rawPrefix) {
                $prefix = date_parse($normalized);
            }
            // A textual date can obtain its explicit year after the clock word.
            // Validate that incomplete date in its completed context's year without
            // altering explicit years, clocks or relative quantities.
            if ($prefix['warning_count'] > 0 && false === $prefix['year'] && isset($calendarYears[$prefix['month'].'-'.$prefix['day']])
                && false !== $prefix['month'] && false !== $prefix['day']) {
                $year = $calendarYears[$prefix['month'].'-'.$prefix['day']];
                $withYear = date_parse($rawPrefix.' '.$year);
                $preserved = array_flip(['month', 'day', 'hour', 'minute', 'second', 'fraction']);
                if (0 === $withYear['error_count'] && 0 === $withYear['warning_count'] && $withYear['year'] === $year
                    && array_intersect_key($withYear, $preserved) === array_intersect_key($prefix, $preserved)
                    && ($withYear['relative'] ?? []) === ($prefix['relative'] ?? [])) {
                    $prefix = $withYear;
                }
            }
            $invalid = $invalidBeforeAmount || null === $normalized || $prefix['warning_count'] > 0
                || $prefix['hour'] > 23 || $prefix['minute'] > 59 || $prefix['second'] > 59
                || ('@' === $word && '' !== trim($rawPrefix) && $prefix['error_count'] > 0);
            if (!$invalid) {
                continue;
            }
            $suffix = date_parse(substr($value, $offset));
            if (0 === $suffix['error_count'] && false !== $suffix['hour']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function getValidClockPrefixBeforeWeekday(string $value): ?array
    {
        preg_match_all('/[a-z]+|@/i', $value, $words, PREG_OFFSET_CAPTURE);
        foreach ($words[0] as [$word, $offset]) {
            $suffix = substr($value, $offset);
            if (1 !== preg_match('/^\s*[a-z]+\s*$/iD', $suffix)) {
                continue;
            }
            $suffixParsed = date_parse($suffix);
            if (!array_key_exists('weekday', $suffixParsed['relative'] ?? [])) {
                continue;
            }
            $prefix = date_parse(rtrim(substr($value, 0, $offset)));
            if (0 === $prefix['error_count'] && 0 === $prefix['warning_count']
                && false !== $prefix['year'] && false !== $prefix['month'] && false !== $prefix['day']
                && false !== $prefix['hour']) {
                return $prefix;
            }
        }

        return null;
    }

    private static function hasCompactMidnight(string $value): bool
    {
        return 1 === preg_match('/(?<!\d)0000(?!\d)(?!\s+days?\b)/i', $value);
    }

    /**
     * Request/bulk updates require an actual clock or relative clock component;
     * calendar-only input must not imply midnight and erase an existing time.
     */
    public static function normalizeExplicitTimeValue(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $parts = date_parse($value);
        $relativeClock = array_intersect_key($parts['relative'] ?? [], array_flip(['hour', 'minute', 'second']));
        if ($parts['error_count'] > 0) {
            return null;
        }
        // Calendar resets also supply zero components. Let the same parser
        // distinguish an already specified clock from an overridable reset:
        // Probe both orders: a trailing calendar reset can override the first
        // clock and hide a duplicate only in the appended-clock probe. It is a probe,
        // never replacement input. Named midnight is an explicit reset clock.
        $hasClock = false !== $parts['hour'] && ($parts['hour'] || $parts['minute'] || $parts['second'] || $parts['fraction']
            || preg_match('/\bmidnight\b/i', $value)
            || self::hasCompactMidnight($value)
            || date_parse($value.' 12:34:56')['error_count'] > 0
            || date_parse('12:34:56 '.$value)['error_count'] > 0);
        if (!$hasClock) {
            // A trailing reset can hide even a named clock from both duplicate
            // probes. Inspect actual parsed prefixes, without a clock-word list
            // and without turning calendar-only resets into explicit midnight.
            preg_match_all('/[a-z]+|@/i', $value, $words, PREG_OFFSET_CAPTURE);
            foreach ($words[0] as [$word, $offset]) {
                $prefix = date_parse(substr($value, 0, $offset + strlen($word)));
                if (0 === $prefix['error_count'] && false !== $prefix['hour']
                    && ($prefix['hour'] || $prefix['minute'] || $prefix['second'] || $prefix['fraction'])) {
                    $hasClock = true;
                    break;
                }
            }
        }
        if (!$hasClock && !array_filter($relativeClock)) {
            return null;
        }
        $normalized = self::fieldValueTransformer(['type' => 'time'], $value);

        return is_string($normalized) ? $normalized : null;
    }

    /**
     * Transform all fields values.
     *
     * @param mixed[] $fields
     * @param mixed[] $values
     *
     * @return mixed[]
     */
    public static function fieldsValuesTransformer(array $fields, array $values, ?DateTimeHelper $dateTimeHelper = null): array
    {
        foreach ($values as $alias => &$value) {
            if (!empty($fields[$alias]) && is_array($fields[$alias])) {
                $value = self::fieldValueTransfomer($fields[$alias], $value, $dateTimeHelper);
            }
        }

        return $values;
    }
}
