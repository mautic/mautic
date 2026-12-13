<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Doctrine\QueryFormatter;

/**
 * Help generate SQL statements to format column data.
 */
final class MysqlFormatter extends AbstractFormatter
{
    /**
     * Format field to datetime.
     *
     * @param string $format
     */
    public function toDateTime(string $field, $format = '%Y-%m-%d %k:%i:%s'): string
    {
        return "STR_TO_DATE({$field}, '{$format}')";
    }

    /**
     * Format field to date.
     *
     * @param string $format
     */
    public function toDate(string $field, $format = '%Y-%m-%d'): string
    {
        return "STR_TO_DATE({$field}, '{$format}')";
    }

    /**
     * Format field to time.
     *
     * @param string $format
     */
    public function toTime(string $field, $format = '%k:%i:%s'): string
    {
        return "STR_TO_DATE({$field}, '{$format}')";
    }

    /**
     * Format field to a numeric.
     *
     * @return mixed
     */
    public function toNumeric(string $field)
    {
        return $field;
    }
}
