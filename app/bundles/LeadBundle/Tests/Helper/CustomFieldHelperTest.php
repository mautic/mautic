<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Helper;

use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\LeadBundle\Helper\CustomFieldHelper;
use Mautic\LeadBundle\Segment\OperatorOptions;
use PHPUnit\Framework\TestCase;

final class CustomFieldHelperTest extends TestCase
{
    public function testFixValueTypeForBooleans(): void
    {
        $this->assertNull(CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_BOOLEAN, null));
        $this->assertTrue(CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_BOOLEAN, 1));
        $this->assertTrue(CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_BOOLEAN, true));
        $this->assertTrue(CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_BOOLEAN, '1'));
        $this->assertFalse(CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_BOOLEAN, '0'));
        $this->assertFalse(CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_BOOLEAN, ''));
        $this->assertFalse(CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_BOOLEAN, false));
        $this->assertFalse(CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_BOOLEAN, 0));
    }

    public function testFixValueTypeForNumbers(): void
    {
        $this->assertNull(CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_NUMBER, null));
        $this->assertEquals(1, CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_NUMBER, 1));
        $this->assertEquals(1, CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_NUMBER, true));
        $this->assertEquals(0, CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_NUMBER, false));
        $this->assertEquals(5, CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_NUMBER, '5'));
        $this->assertEquals(0, CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_NUMBER, ''));
        $this->assertEquals(0, CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_NUMBER, '0'));
    }

    public function testFixValueTypeForSelect(): void
    {
        $this->assertNull(CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_SELECT, null));
        $this->assertEquals('1', CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_SELECT, true));
        $this->assertEquals('', CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_SELECT, false));
        $this->assertEquals('1', CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_SELECT, 1));
        $this->assertEquals('1', CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_SELECT, '1'));
        $this->assertEquals('one', CustomFieldHelper::fixValueType(CustomFieldHelper::TYPE_SELECT, 'one'));
    }

    public function testFieldsValuesTransformerWithoutRelativesDates(): void
    {
        $values = [
            'customdate'         => '2020-11-01',
            'customdatetime'     => '2020-11-02 23:59:00',
            'customtime'         => '23:59:00',
            'customnulldatetime' => null,
        ];

        $fields = [
            'customdate'         => [
                'type' => 'date',
            ],
            'customdatetime'     => [
                'type' => 'datetime',
            ],
            'customtime'         => [
                'type' => 'time',
            ],
            'customnulldatetime' => [
                'type' => 'datetime',
            ],
        ];

        $this->assertSame($values, CustomFieldHelper::fieldsValuesTransformer($fields, $values));
    }

    public function testFieldsValuesTransformerWithRelativesDates(): void
    {
        $values = [
            'customdate'         => '-1 day',
            'customdatetime'     => '-1 day',
            'customtime'         => '-20 minutes',
            'customnulldatetime' => null,
        ];

        $fields = [
            'customdate'         => [
                'type' => 'date',
            ],
            'customdatetime'     => [
                'type' => 'datetime',
            ],
            'customtime'         => [
                'type' => 'time',
            ],
            'customnulldatetime' => [
                'type' => 'datetime',
            ],
        ];

        $expected = [
            'customdate'         => (new DateTimeHelper('-1 day'))->toUtcString('Y-m-d'),
            'customdatetime'     => (new DateTimeHelper('-1 day'))->toUtcString('Y-m-d H:i:s'),
            'customtime'         => (new DateTimeHelper('-20 minutes'))->toUtcString('H:i:s'),
            'customnulldatetime' => null,
        ];

        $this->assertSame($expected, CustomFieldHelper::fieldsValuesTransformer($fields, $values));
    }

    public function testFieldsValuesWithNullsOrEmptyStringsAreNotTransformedToRelativesDates(): void
    {
        $values = [
            'customdate'        => null,
            'customdatetime'    => null,
            'customtime'        => null,
            'customemptystring' => '',
        ];

        $fields = [
            'customdate'        => [
                'type' => 'date',
            ],
            'customdatetime'    => [
                'type' => 'datetime',
            ],
            'customtime'        => [
                'type' => 'time',
            ],
            'customemptystring' => [
                'type' => 'datetime',
            ],
        ];

        $expected = [
            'customdate'        => null,
            'customdatetime'    => null,
            'customtime'        => null,
            'customemptystring' => null,
        ];

        $this->assertSame($expected, CustomFieldHelper::fieldsValuesTransformer($fields, $values));
    }

    public function testFieldsValuesTransformerForDifferingValueTypes(): void
    {
        $fields = [
            'select'      => [
                'type' => 'select',
            ],
            'multiselect' => [
                'type' => 'multiselect',
            ],
            'number'      => [
                'type' => 'number',
            ],
            'string'      => [
                'type' => 'text',
            ],
            'boolean'     => [
                'type' => 'boolean',
            ],
        ];

        $values = [
            'select'      => 'string',
            'multiselect' => [
                'array',
            ],
            'number'      => 100,
            'string'      => 'string',
            'boolean'     => 0,
        ];

        $this->assertSame($values, CustomFieldHelper::fieldsValuesTransformer($fields, $values));
    }

    public function testFieldValueTransformerWithDateTimeFields(): void
    {
        $mockDateTimeHelper = $this->createMock(DateTimeHelper::class);
        $mockDateTimeHelper->method('toUtcString')
            ->willReturn('2023-05-20 00:00:00');
        $mockDateTimeHelper->method('toLocalString')
            ->willReturn('2023-05-20 00:00:00');

        $field  = ['type' => 'datetime'];
        $value  = 'now';
        $result = CustomFieldHelper::fieldValueTransfomer($field, $value, $mockDateTimeHelper);
        $this->assertEquals('2023-05-20 00:00:00', $result, 'FieldValueTransformer was not able to transform datetime field properly');

        $field  = ['type' => 'date'];
        $value  = 'today';
        $result = CustomFieldHelper::fieldValueTransfomer($field, $value, $mockDateTimeHelper);
        $this->assertEquals('2023-05-20 00:00:00', $result, 'FieldValueTransformer was not able to transform date field properly');

        $field  = ['type' => 'time'];
        $value  = 'now';
        $result = CustomFieldHelper::fieldValueTransfomer($field, $value, $mockDateTimeHelper);
        $this->assertEquals('2023-05-20 00:00:00', $result, 'FieldValueTransformer was not able to transform time field properly');
    }

    public function testStandaloneClockTimeDoesNotUseDateTimeParsing(): void
    {
        $dateTimeHelper = $this->createMock(DateTimeHelper::class);
        $dateTimeHelper->expects($this->never())->method('setDateTime');

        $this->assertSame(
            '02:30:00',
            CustomFieldHelper::fieldValueTransformer(['type' => 'time'], '02:30', null, $dateTimeHelper)
        );
    }

    public function testBareDateAndTimeUseConfiguredTimezone(): void
    {
        $originalTimezone = date_default_timezone_get();
        $property = (new \ReflectionClass(DateTimeHelper::class))->getProperty('defaultLocalTimezone');
        $previousLocalTimezone = $property->getValue();
        date_default_timezone_set('UTC');
        $property->setValue(null, 'America/New_York');
        try {
            $this->assertSame('2025-01-24', CustomFieldHelper::fieldValueTransfomer(['type' => 'date'], '2025-01-24'));
            $this->assertSame('00:30:00', CustomFieldHelper::fieldValueTransfomer(['type' => 'time'], '00:30:00'));
            $this->assertSame('2025-01-24 05:30:00', CustomFieldHelper::fieldValueTransfomer(['type' => 'datetime'], '2025-01-24 00:30:00'));
        } finally {
            $property->setValue(null, $previousLocalTimezone);
            date_default_timezone_set($originalTimezone);
        }
    }

    public function testNonDatabaseDatetimeInputRetainsDefaultTimezoneParsing(): void
    {
        $originalTimezone             = date_default_timezone_get();
        $reflection                   = new \ReflectionClass(DateTimeHelper::class);
        $property                     = $reflection->getProperty('defaultLocalTimezone');
        $originalDefaultLocalTimezone = $property->getValue();

        $property->setValue(null, 'Europe/Belgrade');
        date_default_timezone_set('UTC');

        try {
            $this->assertSame(
                '2025-07-24 09:00:00',
                CustomFieldHelper::fieldValueTransfomer(['type' => 'datetime'], '2025-07-24T09:00')
            );
        } finally {
            $property->setValue(null, $originalDefaultLocalTimezone);
            date_default_timezone_set($originalTimezone);
        }
    }

    public function testFieldValueTransformerKeepsDateAndTimeFieldsInLocalTimezone(): void
    {
        $originalTimezone             = date_default_timezone_get();
        $reflection                   = new \ReflectionClass(DateTimeHelper::class);
        $property                     = $reflection->getProperty('defaultLocalTimezone');
        $originalDefaultLocalTimezone = $property->getValue();

        // Simulate a non-UTC default timezone (fixed offset) to exercise real conversion
        $property->setValue(null, 'Etc/GMT-2');
        date_default_timezone_set('UTC');

        try {
            $field  = ['type' => 'datetime'];
            $value  = '2025-01-24 00:30:00';
            $result = CustomFieldHelper::fieldValueTransfomer($field, $value);
            $this->assertEquals('2025-01-23 22:30:00', $result, 'Datetime was not converted from Etc/GMT-2 to UTC correctly');

            $field  = ['type' => 'date'];
            $value  = '2025-01-24 00:30:00';
            $result = CustomFieldHelper::fieldValueTransfomer($field, $value);
            $this->assertEquals('2025-01-24', $result, 'Date was not kept in Etc/GMT-2 correctly');

            $field  = ['type' => 'time'];
            $value  = '2025-01-24 00:30:00';
            $result = CustomFieldHelper::fieldValueTransfomer($field, $value);
            $this->assertEquals('00:30:00', $result, 'Time was not kept in Etc/GMT-2 correctly');

            $field  = ['type' => 'date'];
            $value  = '2025-01-24';
            $result = CustomFieldHelper::fieldValueTransfomer($field, $value);
            $this->assertEquals('2025-01-24', $result, 'Date was not kept in Etc/GMT-2 correctly');

            $field  = ['type' => 'date'];
            $value  = '2025-01-24';
            $result = CustomFieldHelper::fieldValueTransformer($field, $value, OperatorOptions::IN_NEXT);
            $this->assertEquals('2025-01-24 23:59:59', $result, '"In the next operator should always set the time part to 23:59:59"');

            $field  = ['type' => 'date'];
            $value  = '2025-01-24';
            $result = CustomFieldHelper::fieldValueTransformer($field, $value, OperatorOptions::IN_LAST);
            $this->assertEquals('2025-01-24 00:00:00', $result, '"In the last operator should always set the time part to 00:00:00"');
        } finally {
            $property->setValue(null, $originalDefaultLocalTimezone);
            date_default_timezone_set($originalTimezone);
        }
    }

    public function testLocalDateTimeKeepsClockPartAcrossDaylightSavingGap(): void
    {
        $property = (new \ReflectionClass(DateTimeHelper::class))->getProperty('defaultLocalTimezone');
        $previousTimezone = $property->getValue();
        $property->setValue(null, 'Europe/Belgrade');

        try {
            $this->assertSame('02:30:00', CustomFieldHelper::fieldValueTransformer(['type' => 'time'], '2025-03-30 02:30:00'));
            foreach (['2025-03-30T02:30:00.500', '2025-03-30 02:30:00.000001', '02:30:00.999999', '2025-03-30  02:30:00.500', "2025-03-30\t02:30:00.500", 'March 30 2025 02:30:00.500'] as $value) {
                $this->assertSame('02:30:00', CustomFieldHelper::fieldValueTransformer(['type' => 'time'], $value), $value);
            }
            foreach (['2025-W13-7T02:30:00.500', '2025W137T02:30:00.500', '2025-089T02:30:00.500', '2025089T02:30:00.500', '2024-366T02:30:00.500', '2025-089, 02:30', '2025089, 02:30', '02:30 2025-089'] as $value) {
                $this->assertSame('02:30:00', CustomFieldHelper::fieldValueTransformer(['type' => 'time'], $value), $value);
            }
            foreach (['2025-366T02:30:00.500', '2024-367T02:30:00.500', '2025-000T02:30:00.500'] as $value) {
                $this->assertNull(CustomFieldHelper::fieldValueTransformer(['type' => 'time'], $value), $value);
            }
            $this->assertSame('02:30:00', CustomFieldHelper::fieldValueTransformer(['type' => 'time'], '2025-03-29 01:30:00 +1 hour'));
            $this->assertSame('2025-03-30 01:30:00', CustomFieldHelper::fieldValueTransformer(['type' => 'datetime'], '2025-03-30 02:30:00'));
        } finally {
            $property->setValue(null, $previousTimezone);
        }
    }

    public function testInvalidClockIsRejectedBeforeFallbackParsing(): void
    {
        foreach (['24:00:00', '2025-03-30 24:00:00', '2025-02-31 12:00:00'] as $value) {
            $this->assertNull(CustomFieldHelper::fieldValueTransformer(['type' => 'time'], $value));
        }
    }

    public function testOffsetQualifiedTimesRejectRolloverWithoutRejectingValidOffsets(): void
    {
        $property         = (new \ReflectionClass(DateTimeHelper::class))->getProperty('defaultLocalTimezone');
        $previousTimezone = $property->getValue();
        $property->setValue(null, 'UTC');

        try {
            foreach (['2025-03-30 24:00:00 +00:00', '2025-03-30T24:00:00+02', '2025-03-30T24:00:00Z', '2025-03-30T24:00:00+02:00', '24:00:00Z', '2025-03-30T12:60:00Z', '2025-03-30T12:00:60.5+0200', '2025-02-31T12:00:00Z'] as $value) {
                $this->assertNull(CustomFieldHelper::fieldValueTransformer(['type' => 'time'], $value), $value);
            }

            foreach (['2025-03-30 12:30:00 +00:00' => '12:30:00', '2025-03-30T12:30:00+02' => '10:30:00', '2025-03-30T12:30:00Z' => '12:30:00', '2025-03-30T12:30:00+02:00' => '10:30:00', '2025-03-30T12:30:00.5-0230' => '15:00:00', '12:30:00Z' => '12:30:00'] as $value => $expected) {
                $this->assertSame($expected, CustomFieldHelper::fieldValueTransformer(['type' => 'time'], $value), $value);
            }
        } finally {
            $property->setValue(null, $previousTimezone);
        }
    }

    public function testOrdinalRecognitionDoesNotRewriteRelativeAmounts(): void
    {
        $property = (new \ReflectionClass(DateTimeHelper::class))->getProperty('defaultLocalTimezone');
        $previousTimezone = $property->getValue();
        $property->setValue(null, 'UTC');
        try {
            foreach (['+2025001 seconds' => '13:00:01', '2025001 seconds' => '13:00:01', '-2025001 seconds' => '15:59:59'] as $relative => $expected) {
                $this->assertSame($expected, CustomFieldHelper::fieldValueTransformer(['type' => 'time'], '2025-01-01 02:30 '.$relative), $relative);
            }
            $this->assertSame('13:00:01', CustomFieldHelper::fieldValueTransformer(['type' => 'time'], '2025001 seconds 2025-001 02:30'));
            $this->assertSame('13:00:01', CustomFieldHelper::fieldValueTransformer(['type' => 'time'], '2025001 seconds 2025-089 02:30'));
        } finally {
            $property->setValue(null, $previousTimezone);
        }
    }

    public function testPaddedTimeValuesAreNormalizedBeforeParsing(): void
    {
        $property = (new \ReflectionClass(DateTimeHelper::class))->getProperty('defaultLocalTimezone');
        $previousTimezone = $property->getValue();
        $property->setValue(null, 'Europe/Belgrade');

        try {
            $this->assertNull(CustomFieldHelper::fieldValueTransformer(['type' => 'time'], '24:00:00 '));
            $this->assertSame('02:30:00', CustomFieldHelper::fieldValueTransformer(['type' => 'time'], ' 2025-03-30 02:30:00 '));
            $this->assertNull(CustomFieldHelper::fieldValueTransformer(['type' => 'date'], " \t "));
        } finally {
            $property->setValue(null, $previousTimezone);
        }
    }

    public function testCalendarDateDoesNotMoveAcrossSkippedLocalDay(): void
    {
        $property = (new \ReflectionClass(DateTimeHelper::class))->getProperty('defaultLocalTimezone');
        $previousTimezone = $property->getValue();
        $property->setValue(null, 'Pacific/Apia');

        try {
            $this->assertSame('2011-12-30', CustomFieldHelper::fieldValueTransformer(['type' => 'date'], '2011-12-30'));
            $this->assertSame('2011-12-30', CustomFieldHelper::fieldValueTransformer(['type' => 'date'], ' 2011-12-30 '));
            $this->assertNull(CustomFieldHelper::fieldValueTransformer(['type' => 'date'], '2011-02-30'));
        } finally {
            $property->setValue(null, $previousTimezone);
        }
    }

    public function testZeroDateTimePlaceholderIsRejectedBeforeParsing(): void
    {
        $this->assertNull(CustomFieldHelper::fieldValueTransformer(['type' => 'time'], '0000-00-00 00:00:00'));
        $this->assertNull(CustomFieldHelper::fieldValueTransformer(['type' => 'time'], '0000-00-00T12:15:00'));
    }
}
