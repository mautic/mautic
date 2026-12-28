<?php

namespace Mautic\PluginBundle\Helper;

use DateTime;

final class Cleaner
{
    public const string FIELD_TYPE_STRING   = 'string';

    public const string FIELD_TYPE_BOOL     = 'boolean';

    public const string FIELD_TYPE_NUMBER   = 'number';

    public const string FIELD_TYPE_DATETIME = 'datetime';

    public const string FIELD_TYPE_DATE     = 'date';

    public static function clean(string|int|float|bool|null $value, string $fieldType = self::FIELD_TYPE_STRING): bool|float|string
    {
        $clean = strip_tags(html_entity_decode($value, ENT_QUOTES));
        switch ($fieldType) {
            case self::FIELD_TYPE_BOOL:
                return (bool) $clean;
            case self::FIELD_TYPE_NUMBER:
                return (float) $clean;
            case self::FIELD_TYPE_DATETIME:
                $dateTimeValue = new DateTime($value);

                return (!empty($clean)) ? $dateTimeValue->format('c') : '';
            case self::FIELD_TYPE_DATE:
                $dateTimeValue = new DateTime($value);

                return (!empty($clean)) ? $dateTimeValue->format('Y-m-d') : '';
            default:
                return $clean;
        }
    }
}
