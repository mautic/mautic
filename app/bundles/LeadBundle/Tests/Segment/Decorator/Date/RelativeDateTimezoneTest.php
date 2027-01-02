<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Segment\Decorator\Date;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\LeadBundle\Segment\ContactSegmentFilterCrate;
use Mautic\LeadBundle\Segment\Decorator\Date\DateOptionFactory;
use Mautic\LeadBundle\Segment\Decorator\Date\TimezoneResolver;
use Mautic\LeadBundle\Segment\Decorator\DateDecorator;
use Mautic\LeadBundle\Segment\RelativeDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RelativeDateTimezoneTest extends TestCase
{
    private string $originalTimezone;

    protected function setUp(): void
    {
        $this->originalTimezone = (new DateTimeHelper())->getLocalDateTime()->getTimezone()->getName();
    }

    protected function tearDown(): void
    {
        DateTimeHelper::setLocalTimezone($this->originalTimezone);
    }

    /**
     * Gives each relative date with the start and the length of its period, in two time zones.
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function relativeDateProvider(): iterable
    {
        $periods = [
            'yesterday'  => ['midnight yesterday', '+1 day'],
            'today'      => ['midnight today', '+1 day'],
            'tomorrow'   => ['midnight tomorrow', '+1 day'],
            'last week'  => ['midnight monday last week', '+1 week'],
            'this week'  => ['midnight monday this week', '+1 week'],
            'next week'  => ['midnight monday next week', '+1 week'],
            'last month' => ['midnight first day of last month', '+1 month'],
            'this month' => ['midnight first day of this month', '+1 month'],
            'next month' => ['midnight first day of next month', '+1 month'],
            'last year'  => ['midnight first day of January last year', '+1 year'],
            'this year'  => ['midnight first day of January this year', '+1 year'],
            'next year'  => ['midnight first day of January next year', '+1 year'],
        ];

        foreach (['Europe/Madrid', 'America/New_York'] as $timezone) {
            foreach ($periods as $relativeDate => [$periodStart, $length]) {
                yield $relativeDate.' in '.$timezone => [$timezone, $relativeDate, $periodStart, $length];
            }
        }
    }

    /**
     * Checks that a period starts and ends at local midnight, in UTC, with every operator.
     *
     * @param string $timezone     the time zone of the site
     * @param string $relativeDate the value of the filter
     * @param string $periodStart  the start of the period
     * @param string $length       the length of the period
     */
    #[DataProvider('relativeDateProvider')]
    public function testPeriodOfDateTimeField(string $timezone, string $relativeDate, string $periodStart, string $length): void
    {
        $utc         = new \DateTimeZone('UTC');
        $localStart  = new \DateTimeImmutable($periodStart, new \DateTimeZone($timezone));
        $firstSecond = $localStart->setTimezone($utc)->format('Y-m-d H:i:s');
        $lastSecond  = $localStart->modify($length)->setTimezone($utc)->modify('-1 second')->format('Y-m-d H:i:s');

        $expectedComparisons = [
            '='   => ['between', [$firstSecond, $lastSecond]],
            '!='  => ['notBetween', [$firstSecond, $lastSecond]],
            'gt'  => ['gt', $lastSecond],
            'gte' => ['gte', $firstSecond],
            'lt'  => ['lt', $firstSecond],
            'lte' => ['lte', $lastSecond],
        ];

        $comparisons = [];
        foreach (array_keys($expectedComparisons) as $operator) {
            $comparisons[$operator] = $this->getOperatorAndValue($timezone, $operator, $relativeDate);
        }

        if ((new \DateTimeImmutable($periodStart, $localStart->getTimezone()))->getTimestamp() !== $localStart->getTimestamp()) {
            $this->markTestSkipped('The period ended during the test.');
        }

        $this->assertSame($expectedComparisons, $comparisons);
    }

    /**
     * Gives moments close to local midnight and days with a clock change.
     *
     * @return iterable<string, array{string, string, string, array{string, string}}>
     */
    public static function dayProvider(): iterable
    {
        yield 'today, after midnight in Madrid'        => ['Europe/Madrid', '2026-07-09 22:30:00', 'today', ['2026-07-09 22:00:00', '2026-07-10 21:59:59']];
        yield 'today, in the evening in New York'      => ['America/New_York', '2026-07-10 01:30:00', 'today', ['2026-07-09 04:00:00', '2026-07-10 03:59:59']];
        yield '-4 days, after midnight in Madrid'      => ['Europe/Madrid', '2026-07-09 22:30:00', '-4 days', ['2026-07-05 22:00:00', '2026-07-06 21:59:59']];
        yield '4 days ago, in the evening in New York' => ['America/New_York', '2026-07-10 01:30:00', '4 days ago', ['2026-07-05 04:00:00', '2026-07-06 03:59:59']];
        yield '-4 days, over a clock change'           => ['Europe/Madrid', '2027-03-30 22:30:00', '-4 days', ['2027-03-26 23:00:00', '2027-03-27 22:59:59']];
        yield 'a day of 23 hours'                      => ['Europe/Madrid', '2027-03-28 10:00:00', 'today', ['2027-03-27 23:00:00', '2027-03-28 21:59:59']];
        yield 'a day of 25 hours'                      => ['Europe/Madrid', '2026-10-25 10:00:00', 'today', ['2026-10-24 22:00:00', '2026-10-25 22:59:59']];
        yield 'a day without midnight'                 => ['America/Santiago', '2026-09-06 15:00:00', 'today', ['2026-09-06 04:00:00', '2026-09-07 02:59:59']];
        yield 'the day before a day without midnight'  => ['America/Santiago', '2026-09-05 15:00:00', 'today', ['2026-09-05 04:00:00', '2026-09-06 03:59:59']];
        yield 'a day whose last hour repeats'          => ['America/Santiago', '2027-04-03 15:00:00', 'today', ['2027-04-03 03:00:00', '2027-04-04 03:59:59']];
    }

    /**
     * Checks the first and the last second of a local day, in UTC.
     *
     * @param string                $timezone     the time zone of the site
     * @param string                $now          the current time in UTC
     * @param string                $relativeDate the value of the filter
     * @param array{string, string} $utcRange     the first and the last second of the day in UTC
     */
    #[DataProvider('dayProvider')]
    public function testDayOfDateTimeField(string $timezone, string $now, string $relativeDate, array $utcRange): void
    {
        $this->assertSame(['between', $utcRange], $this->getOperatorAndValue($timezone, '=', $relativeDate, $now));
        $this->assertSame(['notBetween', $utcRange], $this->getOperatorAndValue($timezone, '!=', $relativeDate, $now));
    }

    /**
     * Returns the operator and the value that a date and time field is compared with.
     *
     * @param string      $timezone    the time zone of the site
     * @param string      $operator    the operator of the filter
     * @param string      $filterValue the value of the filter
     * @param string|null $now         the current time in UTC, or null for the real one
     *
     * @return array{string, mixed}
     */
    private function getOperatorAndValue(string $timezone, string $operator, string $filterValue, ?string $now = null): array
    {
        DateTimeHelper::setLocalTimezone($timezone);

        $coreParametersHelper = $this->createStub(CoreParametersHelper::class);
        $coreParametersHelper->method('getDefaultTimezone')->willReturn($timezone);

        $timezoneResolver = new TimezoneResolver($coreParametersHelper);
        if (null !== $now) {
            $timezoneResolver = $this->createStub(TimezoneResolver::class);
            $timezoneResolver->method('getDefaultDate')->willReturn(new DateTimeHelper($now));
        }

        $dateDecorator = $this->createStub(DateDecorator::class);
        $dateDecorator->method('getOperator')->willReturn($operator);

        $relativeDate = $this->createStub(RelativeDate::class);
        $relativeDate->method('getRelativeDateStrings')->willReturn([
            'mautic.lead.list.yesterday'  => 'yesterday',
            'mautic.lead.list.today'      => 'today',
            'mautic.lead.list.tomorrow'   => 'tomorrow',
            'mautic.lead.list.week_last'  => 'last week',
            'mautic.lead.list.week_this'  => 'this week',
            'mautic.lead.list.week_next'  => 'next week',
            'mautic.lead.list.month_last' => 'last month',
            'mautic.lead.list.month_this' => 'this month',
            'mautic.lead.list.month_next' => 'next month',
            'mautic.lead.list.year_last'  => 'last year',
            'mautic.lead.list.year_this'  => 'this year',
            'mautic.lead.list.year_next'  => 'next year',
        ]);

        $contactSegmentFilterCrate = new ContactSegmentFilterCrate(['type' => 'datetime', 'operator' => $operator, 'filter' => $filterValue]);
        $dateOptionFactory         = new DateOptionFactory($dateDecorator, $relativeDate, $timezoneResolver);
        $filterDecorator           = $dateOptionFactory->getDateOption($contactSegmentFilterCrate);

        return [$filterDecorator->getOperator($contactSegmentFilterCrate), $filterDecorator->getParameterValue($contactSegmentFilterCrate)];
    }
}
