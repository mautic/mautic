<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\CoreBundle\Loader\ParameterLoader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

#[CoversClass(DateTimeHelper::class)]
final class DateTimeHelperTest extends \PHPUnit\Framework\TestCase
{
    #[TestDox('The guessTimezoneFromOffset returns correct values')]
    public function testGuessTimezoneFromOffset(): void
    {
        $helper   = new DateTimeHelper();
        $timezone = $helper->guessTimezoneFromOffset();
        $this->assertSame('Europe/London', $timezone);
        $timezone = $helper->guessTimezoneFromOffset(3600);
        $this->assertSame('Europe/Paris', $timezone);
        $timezone = $helper->guessTimezoneFromOffset(-2 * 3600);
        $this->assertSame('America/Goose_Bay', $timezone); // Is it really in timezone -2
        $timezone = $helper->guessTimezoneFromOffset(-5 * 3600);
        $this->assertSame('America/New_York', $timezone);
    }

    public function testBuildIntervalWithBadUnit(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $helper = new DateTimeHelper();
        $helper->buildInterval(4, 'j');
    }

    public function testBuildIntervalWithRightUnits(): void
    {
        $helper   = new DateTimeHelper();
        $interval = $helper->buildInterval(4, 'Y');
        $this->assertEquals(new \DateInterval('P4Y'), $interval);
        $interval = $helper->buildInterval(4, 'M');
        $this->assertEquals(new \DateInterval('P4M'), $interval);
        $interval = $helper->buildInterval(4, 'I');
        $this->assertEquals(new \DateInterval('PT4M'), $interval);
        $interval = $helper->buildInterval(4, 'S');
        $this->assertEquals(new \DateInterval('PT4S'), $interval);
    }

    public function testvalidateMysqlDateTimeUnitWillThrowExceptionOnBadUnit(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DateTimeHelper::validateMysqlDateTimeUnit('D');
    }

    public function testvalidateMysqlDateTimeUnitWillNotThrowExceptionOnExpectedUnit(): void
    {
        $this->expectNotToPerformAssertions();
        DateTimeHelper::validateMysqlDateTimeUnit('s');
        DateTimeHelper::validateMysqlDateTimeUnit('i');
        DateTimeHelper::validateMysqlDateTimeUnit('H');
        DateTimeHelper::validateMysqlDateTimeUnit('d');
        DateTimeHelper::validateMysqlDateTimeUnit('W');
        DateTimeHelper::validateMysqlDateTimeUnit('m');
        DateTimeHelper::validateMysqlDateTimeUnit('Y');
    }

    public function testGetLocalTimezoneOffset(): void
    {
        $timezone = (new ParameterLoader())->getParameterBag()->get('default_timezone');
        $helper   = new DateTimeHelper('now', DateTimeHelper::FORMAT_DB, $timezone);
        $date     = new \DateTime();
        $date->setTimezone(new \DateTimeZone($timezone));
        $this->assertSame($date->format('P'), $helper->getLocalTimezoneOffset());
    }

    public function testLocalTimezoneUsesCurrentPhpTimezone(): void
    {
        $originalTimezone = date_default_timezone_get();
        $reflection       = new \ReflectionClass(DateTimeHelper::class);
        $property         = $reflection->getProperty('defaultLocalTimezone');
        $originalLocalTimezone = $property->getValue();

        try {
            date_default_timezone_set('America/Sao_Paulo');
            $helper = new DateTimeHelper(new \DateTimeImmutable('2026-10-05 00:07:30', new \DateTimeZone('UTC')));

            date_default_timezone_set('Europe/Lisbon');
            DateTimeHelper::setLocalTimezone('Europe/Lisbon');
            $helper->setDateTime($helper->getDateTime(), DateTimeHelper::FORMAT_DB, 'local');

            $this->assertSame('2026-10-05 01:07:30', $helper->getLocalDateTime()->format(DateTimeHelper::FORMAT_DB));
        } finally {
            $property->setValue(null, $originalLocalTimezone);
            date_default_timezone_set($originalTimezone);
        }
    }

    public function testGetDiff(): void
    {
        // Initialize DateTimeHelper with a specific date and timezone
        $dateTimeHelper = new DateTimeHelper('2023-01-01 12:00:00', DateTimeHelper::FORMAT_DB, 'UTC');

        // Test default behavior with 'now' as compare and no format
        $interval = $dateTimeHelper->getDiff();
        $this->assertInstanceOf(\DateInterval::class, $interval);

        // Test with custom compare date and no format
        $customDate = new \DateTime('2023-01-02 12:00:00', new \DateTimeZone('UTC'));
        $interval   = $dateTimeHelper->getDiff($customDate);
        $this->assertEquals(1, $interval->days);

        // Test with custom compare date and format
        $formattedInterval = $dateTimeHelper->getDiff($customDate, '%a');
        $this->assertEquals('1', $formattedInterval);

        // Test with resetTime set to true
        $interval = $dateTimeHelper->getDiff($customDate, null, true);
        $this->assertEquals(0, $interval->h);
    }

    public function testGetDiffWithNowAndResetTime(): void
    {
        // Set a non-default timezone for the DateTimeHelper object
        $nonDefaultTimezone = new \DateTimeZone('Asia/Tokyo');
        $dateTimeHelper     = new DateTimeHelper('2023-01-01 12:00:00', DateTimeHelper::FORMAT_DB, $nonDefaultTimezone->getName());

        // Get the difference with 'now' and $resetTime set to true
        $interval = $dateTimeHelper->getDiff('now', null, true);

        // Get the current time in the non-default timezone with time reset to midnight
        $nowInNonDefaultTimezone = new \DateTime('now', $nonDefaultTimezone);
        $nowInNonDefaultTimezone->setTime(0, 0, 0);

        // Get the time from the DateTimeHelper object with time reset to midnight
        $dateTimeFromHelper = clone $dateTimeHelper->getDateTime();
        $dateTimeFromHelper->setTime(0, 0, 0);

        // Calculate the expected difference in days
        $expectedInterval = $nowInNonDefaultTimezone->diff($dateTimeFromHelper);
        $expectedDays     = (int) $expectedInterval->format('%R%a');

        // Assert that the interval days match the expected difference
        $this->assertSame($expectedDays, (int) $interval->format('%R%a'));

        // Assert that the interval hours are zero since times were reset
        $this->assertEquals(0, $interval->h);

        // Assert that the interval has the correct timezone
        $this->assertSame($nonDefaultTimezone->getName(), $dateTimeHelper->getDateTime()->getTimezone()->getName());
    }

    public function testAddMethodModifiesOriginalDateTime(): void
    {
        $originalDate   = '2023-01-01 12:00:00';
        $intervalString = 'P1D'; // Interval of 1 day

        // Initialize DateTimeHelper with a specific date
        $dateTimeHelper = new DateTimeHelper($originalDate, DateTimeHelper::FORMAT_DB, 'UTC');

        // Add interval to the original DateTime object
        $dateTimeHelper->add($intervalString);

        // Get the modified DateTime object
        $modifiedDateTime = $dateTimeHelper->getDateTime();

        // Assert that the date has been modified correctly
        $this->assertSame('2023-01-02 12:00:00', $modifiedDateTime->format(DateTimeHelper::FORMAT_DB));
    }

    public function testAddMethodReturnsClonedDateTime(): void
    {
        $originalDate   = '2023-01-01 12:00:00';
        $intervalString = 'P1D'; // Interval of 1 day

        // Initialize DateTimeHelper with a specific date
        $dateTimeHelper = new DateTimeHelper($originalDate, DateTimeHelper::FORMAT_DB, 'UTC');

        // Add interval to a clone of the original DateTime object
        $clonedDateTime = $dateTimeHelper->add($intervalString, true);

        // Get the original DateTime object
        $originalDateTime = $dateTimeHelper->getDateTime();

        // Assert that the clone has been modified correctly
        $this->assertSame('2023-01-02 12:00:00', $clonedDateTime->format(DateTimeHelper::FORMAT_DB));

        // Assert that the original DateTime object remains unchanged
        $this->assertSame($originalDate, $originalDateTime->format(DateTimeHelper::FORMAT_DB));
    }

    public function testSubMethodModifiesOriginalDateTime(): void
    {
        $originalDate   = '2023-01-02 12:00:00';
        $intervalString = 'P1D'; // Interval of 1 day

        // Initialize DateTimeHelper with a specific date
        $dateTimeHelper = new DateTimeHelper($originalDate, DateTimeHelper::FORMAT_DB, 'UTC');

        // Subtract interval from the original DateTime object
        $dateTimeHelper->sub($intervalString);

        // Get the modified DateTime object
        $modifiedDateTime = $dateTimeHelper->getDateTime();

        // Assert that the date has been modified correctly
        $this->assertSame('2023-01-01 12:00:00', $modifiedDateTime->format(DateTimeHelper::FORMAT_DB));
    }

    public function testSubMethodReturnsClonedDateTime(): void
    {
        $originalDate   = '2023-01-02 12:00:00';
        $intervalString = 'P1D'; // Interval of 1 day

        // Initialize DateTimeHelper with a specific date
        $dateTimeHelper = new DateTimeHelper($originalDate, DateTimeHelper::FORMAT_DB, 'UTC');

        // Subtract interval from a clone of the original DateTime object
        $clonedDateTime = $dateTimeHelper->sub($intervalString, true);

        // Get the original DateTime object
        $originalDateTime = $dateTimeHelper->getDateTime();

        // Assert that the clone has been modified correctly
        $this->assertSame('2023-01-01 12:00:00', $clonedDateTime->format(DateTimeHelper::FORMAT_DB));

        // Assert that the original DateTime object remains unchanged
        $this->assertSame($originalDate, $originalDateTime->format(DateTimeHelper::FORMAT_DB));
    }

    public function testModifyMethodModifiesOriginalDateTime(): void
    {
        $originalDate       = '2023-01-02 12:00:00';
        $modificationString = '+1 day';

        // Initialize DateTimeHelper with a specific date
        $dateTimeHelper = new DateTimeHelper($originalDate, DateTimeHelper::FORMAT_DB, 'UTC');

        // Modify the original DateTime object
        $dateTimeHelper->modify($modificationString);

        // Get the modified DateTime object
        $modifiedDateTime = $dateTimeHelper->getDateTime();

        // Assert that the date has been modified correctly
        $this->assertSame('2023-01-03 12:00:00', $modifiedDateTime->format(DateTimeHelper::FORMAT_DB));
    }

    public function testModifyMethodReturnsClonedDateTime(): void
    {
        $originalDate       = '2023-01-02 12:00:00';
        $modificationString = '+1 day';

        // Initialize DateTimeHelper with a specific date
        $dateTimeHelper = new DateTimeHelper($originalDate, DateTimeHelper::FORMAT_DB, 'UTC');

        // Modify a clone of the original DateTime object
        $clonedDateTime = $dateTimeHelper->modify($modificationString, true);

        // Get the original DateTime object
        $originalDateTime = $dateTimeHelper->getDateTime();

        // Assert that the clone has been modified correctly
        $this->assertSame('2023-01-03 12:00:00', $clonedDateTime->format(DateTimeHelper::FORMAT_DB));

        // Assert that the original DateTime object remains unchanged
        $this->assertSame($originalDate, $originalDateTime->format(DateTimeHelper::FORMAT_DB));
    }

    #[DataProvider('setTimeIfMissingDataProvider')]
    public function testSetTimeIfMissing(string $input, string $defaultTime, string $timezone, string $expectedOutput, string $expectedTimezone): void
    {
        $result = DateTimeHelper::setTimeIfMissing($input, $defaultTime, $timezone);

        $this->assertSame($expectedOutput, $result->format('Y-m-d H:i:s'));
        $this->assertSame($expectedTimezone, $result->getTimezone()->getName());
    }

    /**
     * @return \Generator<string, array{string, string, string, string, string}>
     */
    public static function setTimeIfMissingDataProvider(): \Generator
    {
        // [input, defaultTime, timezone, expectedOutput, expectedTimezone]

        // Date only - should add default time
        yield 'date only with default 00:00:00' => [
            '2025-01-31', '00:00:00', 'UTC', '2025-01-31 00:00:00', 'UTC',
        ];
        yield 'date only with custom default time' => [
            '2025-01-31', '23:59:59', 'UTC', '2025-01-31 23:59:59', 'UTC',
        ];
        yield 'date only with custom timezone' => [
            '2025-01-31', '12:30:45', 'America/New_York', '2025-01-31 12:30:45', 'America/New_York',
        ];

        // Existing time with space separator - should preserve
        yield 'datetime with space separator full' => [
            '2025-01-31 14:30:45', '00:00:00', 'UTC', '2025-01-31 14:30:45', 'UTC',
        ];
        yield 'datetime with space separator HH:MM' => [
            '2025-01-31 14:30', '00:00:00', 'UTC', '2025-01-31 14:30:00', 'UTC',
        ];
        yield 'datetime space separator ignores default' => [
            '2025-01-31 09:15:30', '23:59:59', 'UTC', '2025-01-31 09:15:30', 'UTC',
        ];
        yield 'midnight time preserved' => [
            '2025-01-31 00:00:00', '12:00:00', 'UTC', '2025-01-31 00:00:00', 'UTC',
        ];
        yield 'end of day time preserved' => [
            '2025-01-31 23:59:59', '00:00:00', 'UTC', '2025-01-31 23:59:59', 'UTC',
        ];

        // Existing time with T separator (ISO 8601) - should preserve
        yield 'ISO 8601 with T separator full' => [
            '2025-01-31T14:30:45', '00:00:00', 'UTC', '2025-01-31 14:30:45', 'UTC',
        ];
        yield 'ISO 8601 with T separator HH:MM' => [
            '2025-01-31T14:30', '00:00:00', 'UTC', '2025-01-31 14:30:00', 'UTC',
        ];
        yield 'ISO 8601 T separator ignores default' => [
            '2025-01-31T09:15:30', '23:59:59', 'UTC', '2025-01-31 09:15:30', 'UTC',
        ];
        yield 'ISO 8601 with timezone offset' => [
            '2025-01-31T14:30:45+02:00', '00:00:00', 'UTC', '2025-01-31 14:30:45', '+02:00',
        ];

        // Different date formats
        yield 'December date' => [
            '2025-12-31', '00:00:00', 'UTC', '2025-12-31 00:00:00', 'UTC',
        ];
        yield 'January date' => [
            '2025-01-01', '00:00:00', 'UTC', '2025-01-01 00:00:00', 'UTC',
        ];
        yield 'Mid year date' => [
            '2025-06-15', '00:00:00', 'UTC', '2025-06-15 00:00:00', 'UTC',
        ];

        // Different timezones
        yield 'with Europe/London timezone' => [
            '2025-01-31', '00:00:00', 'Europe/London', '2025-01-31 00:00:00', 'Europe/London',
        ];
        yield 'with America/New_York timezone' => [
            '2025-01-31', '00:00:00', 'America/New_York', '2025-01-31 00:00:00', 'America/New_York',
        ];
    }

    public function testSetDateTimeDoesNotMutateCallerDateTime(): void
    {
        $originalTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');

        try {
            $input = new \DateTime('2026-12-15 19:00:00', new \DateTimeZone('Europe/Berlin'));
            $helper = new DateTimeHelper();
            // System "local" timezone for DateTimeHelper comes from default_timezone (often UTC).
            $helper->setDateTime($input, DateTimeHelper::FORMAT_DB, 'local');
            $helper->toLocalString();

            $this->assertSame('Europe/Berlin', $input->getTimezone()->getName());
            $this->assertSame('2026-12-15 19:00:00', $input->format('Y-m-d H:i:s'));
        } finally {
            date_default_timezone_set($originalTimezone);
        }
    }

    public function testToLocalStringDoesNotMutateInternalDateTimeTimezone(): void
    {
        $helper = new DateTimeHelper('2026-12-15 19:00:00', DateTimeHelper::FORMAT_DB, 'Europe/Berlin');
        $before = $helper->getDateTime()->getTimezone()->getName();
        $helper->toLocalString();
        $after = $helper->getDateTime()->getTimezone()->getName();

        $this->assertSame($before, $after);
        $this->assertSame('Europe/Berlin', $after);
    }

    #[DataProvider('clockValueProvider')]
    public function testNormalizeClockValue(mixed $value, ?string $expected): void
    {
        $this->assertSame($expected, DateTimeHelper::normalizeTimeValue($value));
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function clockValueProvider(): iterable
    {
        yield 'midnight' => ['00:00:00', '00:00:00'];
        yield 'short clock' => ['2:30', '02:30:00'];
        yield 'local datetime gap' => ['2025-03-30 02:30:00', '02:30:00'];
        yield 'ISO local datetime' => ['2025-03-30T02:30', '02:30:00'];
        yield 'zero date' => ['0000-00-00 00:00:00', null];
        yield 'invalid date' => ['2025-02-30 12:00:00', null];
        yield 'invalid clock' => ['24:00:00', null];
        yield 'non string' => [null, null];
    }
}
