<?php

namespace Mautic\LeadBundle\Helper;

use Mautic\CoreBundle\Helper\Serializer;

/**
 * Helper class custom field operations.
 */
final class CustomFieldValueHelper
{
    public const string TYPE_BOOLEAN     = 'boolean';

    public const string TYPE_SELECT      = 'select';

    public const string TYPE_MULTISELECT = 'multiselect';

    public static function normalizeValues(array $customFields): array
    {
        if (isset($customFields['core'])) {
            foreach ($customFields as $group => $fields) {
                foreach ($fields as $alias => $field) {
                    if (is_array($field)) {
                        $customFields[$group][$alias]['normalizedValue'] = self::normalizeValue($field);
                    }
                }
            }
        } else {
            foreach ($customFields as $alias => &$field) {
                if (is_array($field)) {
                    $customFields[$alias]['normalizedValue'] = self::normalizeValue($field);
                }
            }
        }

        return $customFields;
    }

    /**
     * @param array<string, mixed> $field
     *
     * @return mixed
     */
    public static function normalizeValue(array $field)
    {
        $value      = $field['value'] ?? '';
        $type       = $field['type'] ?? null;
        $properties = $field['properties'] ?? null;

        return self::normalize($value, $type, $properties);
    }

    /**
     * @param string|null          $value
     * @param array<string, mixed> $properties
     *
     * @return string
     */
    public static function setValueFromPropertiesList(array $properties, $value)
    {
        if (isset($properties['list']) && is_array($properties['list'])) {
            $list = $properties['list'];
            if (!is_array($list)) {
                return $value;
            }
            foreach ($list as $property) {
                // a null value is looked up as '', as PHP did before null array offsets were deprecated
                if (isset($property[$value ?? ''])) {
                    return $property[$value ?? ''];
                }
                if (isset($property['value']) && $property['value'] == $value) {
                    return $property['label'];
                }
            }
        }

        return $value;
    }

    /**
     * @param \DateTimeInterface|mixed[]|string|int|float|bool|null $value
     * @param string|array<int, string>|null                        $properties
     *
     * @return mixed|string
     */
    public static function normalize(\DateTimeInterface|array|string|int|float|bool|null $value, ?string $type, $properties)
    {
        if ('' !== $value && $type && $properties) {
            if (!is_array($properties)) {
                $properties = Serializer::decode($properties);
            }
            switch ($type) {
                case self::TYPE_BOOLEAN:
                    foreach ($properties as $key => $property) {
                        if ('yes' === $key && !isset($properties[1])) {
                            $properties[1] = $property;
                        } elseif ('no' === $key && !isset($properties[0])) {
                            $properties[0] = $property;
                        }
                    }
                    if (isset($properties[$value ?? ''])) {
                        $value = $properties[$value ?? ''];
                    }
                    break;
                case self::TYPE_SELECT:
                    $value = self::setValueFromPropertiesList($properties, $value);
                    break;
                case self::TYPE_MULTISELECT:
                    $values = explode('|', $value);
                    foreach ($values as &$val) {
                        $val = self::setValueFromPropertiesList($properties, $val);
                    }
                    $value = implode('|', $values);
                    break;
            }
        }

        return $value;
    }
}
