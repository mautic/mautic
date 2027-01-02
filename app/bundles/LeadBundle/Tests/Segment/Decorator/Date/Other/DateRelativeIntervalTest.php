<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Segment\Decorator\Date\Other;

use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\LeadBundle\Segment\ContactSegmentFilterCrate;
use Mautic\LeadBundle\Segment\Decorator\Date\DateOptionParameters;
use Mautic\LeadBundle\Segment\Decorator\Date\Other\DateRelativeInterval;
use Mautic\LeadBundle\Segment\Decorator\Date\TimezoneResolver;
use Mautic\LeadBundle\Segment\Decorator\DateDecorator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(DateRelativeInterval::class)]
final class DateRelativeIntervalTest extends \PHPUnit\Framework\TestCase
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
     * Gives intervals at moments when the local day is not the UTC day, and over clock changes.
     *
     * @return iterable<string, array{string, string, string, string, string|array{interval: string, unit: string}, array{string, string|array{string, string}}}>
     */
    public static function intervalProvider(): iterable
    {
        $threeDays = ['interval' => '3', 'unit' => 'day'];
        $oneDay    = ['interval' => '1', 'unit' => 'day'];
        $oneMonth  = ['interval' => '1', 'unit' => 'month'];

        $eveningInBogota = ['America/Bogota', '2026-07-10 01:30:00'];
        yield 'date, evening in Bogota, equal'                  => [...$eveningInBogota, 'date', '=', '-3 days', ['like', '2026-07-06%']];
        yield 'date, evening in Bogota, not equal'              => [...$eveningInBogota, 'date', '!=', '-3 days', ['notLike', '2026-07-06%']];
        yield 'date, evening in Bogota, greater than'           => [...$eveningInBogota, 'date', 'gt', '-3 days', ['gt', '2026-07-06 23:59:59']];
        yield 'date, evening in Bogota, greater than or equal'  => [...$eveningInBogota, 'date', 'gte', '-3 days', ['gte', '2026-07-06']];
        yield 'date, evening in Bogota, less than'              => [...$eveningInBogota, 'date', 'lt', '-3 days', ['lt', '2026-07-06']];
        yield 'date, evening in Bogota, less than or equal'     => [...$eveningInBogota, 'date', 'lte', '-3 days', ['lte', '2026-07-06']];
        yield 'date, evening in Bogota, in the last 3 days'     => [...$eveningInBogota, 'date', 'inLast', $threeDays, ['between', ['2026-07-06 00:00:00', '2026-07-09 23:59:59']]];
        yield 'date, evening in Bogota, in the next 3 days'     => [...$eveningInBogota, 'date', 'inNext', $threeDays, ['between', ['2026-07-09 00:00:00', '2026-07-12 23:59:59']]];
        yield 'datetime, evening in Bogota, in the last 3 days' => [...$eveningInBogota, 'datetime', 'inLast', $threeDays, ['between', ['2026-07-06 05:00:00', '2026-07-10 04:59:59']]];
        yield 'datetime, evening in Bogota, in the next 3 days' => [...$eveningInBogota, 'datetime', 'inNext', $threeDays, ['between', ['2026-07-09 05:00:00', '2026-07-13 04:59:59']]];

        $afterMidnightInMadrid = ['Europe/Madrid', '2026-07-09 22:30:00'];
        yield 'date, after midnight in Madrid, equal'                  => [...$afterMidnightInMadrid, 'date', '=', '-3 days', ['like', '2026-07-07%']];
        yield 'date, after midnight in Madrid, in the last 3 days'     => [...$afterMidnightInMadrid, 'date', 'inLast', $threeDays, ['between', ['2026-07-07 00:00:00', '2026-07-10 23:59:59']]];
        yield 'date, after midnight in Madrid, in the next 3 days'     => [...$afterMidnightInMadrid, 'date', 'inNext', $threeDays, ['between', ['2026-07-10 00:00:00', '2026-07-13 23:59:59']]];
        yield 'datetime, after midnight in Madrid, in the last 3 days' => [...$afterMidnightInMadrid, 'datetime', 'inLast', $threeDays, ['between', ['2026-07-06 22:00:00', '2026-07-10 21:59:59']]];
        yield 'datetime, after midnight in Madrid, in the next 3 days' => [...$afterMidnightInMadrid, 'datetime', 'inNext', $threeDays, ['between', ['2026-07-09 22:00:00', '2026-07-13 21:59:59']]];

        yield 'in the last month, over a clock change'  => ['Europe/Madrid', '2027-04-15 10:00:00', 'datetime', 'inLast', $oneMonth, ['between', ['2027-03-14 23:00:00', '2027-04-15 21:59:59']]];
        yield 'in the next month, over a clock change'  => ['Europe/Madrid', '2027-03-15 10:00:00', 'datetime', 'inNext', $oneMonth, ['between', ['2027-03-14 23:00:00', '2027-04-15 21:59:59']]];
        yield 'in the last day, on a day of 23 hours'   => ['Europe/Madrid', '2027-03-28 10:00:00', 'datetime', 'inLast', $oneDay, ['between', ['2027-03-26 23:00:00', '2027-03-28 21:59:59']]];
        yield 'in the next day, on a day without 00:00' => ['America/Santiago', '2026-09-06 15:00:00', 'datetime', 'inNext', $oneDay, ['between', ['2026-09-06 04:00:00', '2026-09-08 02:59:59']]];
    }

    /**
     * Checks the operator and the limits of an interval against the days of the site's time zone.
     *
     * @param string                                       $timezone           the time zone of the site
     * @param string                                       $now                the current time in UTC
     * @param string                                       $fieldType          the type of the field, "date" or "datetime"
     * @param string                                       $operator           the operator of the filter
     * @param string|array{interval: string, unit: string} $filterValue        the value of the filter
     * @param array{string, string|array{string, string}}  $expectedComparison the operator and the value in the query
     */
    #[DataProvider('intervalProvider')]
    public function testIntervalUsesLocalDays(string $timezone, string $now, string $fieldType, string $operator, string|array $filterValue, array $expectedComparison): void
    {
        DateTimeHelper::setLocalTimezone($timezone);

        $fieldTimezone = new \DateTimeZone('datetime' === $fieldType ? 'UTC' : $timezone);
        $currentDate   = (new \DateTimeImmutable($now, new \DateTimeZone('UTC')))->setTimezone($fieldTimezone);

        $timezoneResolver = $this->createStub(TimezoneResolver::class);
        $timezoneResolver->method('getDefaultDate')->willReturn(new DateTimeHelper($currentDate));

        $dateDecorator = $this->createStub(DateDecorator::class);
        $dateDecorator->method('getOperator')->willReturn($operator);

        $contactSegmentFilterCrate = new ContactSegmentFilterCrate(['type' => $fieldType, 'operator' => $operator, 'filter' => $filterValue]);
        $dateOptionParameters      = new DateOptionParameters($contactSegmentFilterCrate, [], $timezoneResolver);
        $filterDecorator           = new DateRelativeInterval($dateDecorator, $filterValue, $dateOptionParameters);

        $this->assertSame(
            $expectedComparison,
            [$filterDecorator->getOperator($contactSegmentFilterCrate), $filterDecorator->getParameterValue($contactSegmentFilterCrate)]
        );
    }

    public function testGetOperatorEqual(): void
    {
        $dateDecorator    = $this->createStub(DateDecorator::class);
        $timezoneResolver = $this->createStub(TimezoneResolver::class);

        $filter        = [
            'operator' => '=',
        ];
        $contactSegmentFilterCrate = new ContactSegmentFilterCrate($filter);
        $dateOptionParameters      = new DateOptionParameters($contactSegmentFilterCrate, [], $timezoneResolver);

        $filterDecorator = new DateRelativeInterval($dateDecorator, '+5 days', $dateOptionParameters);

        $this->assertEquals('like', $filterDecorator->getOperator($contactSegmentFilterCrate));
    }

    public function testGetOperatorNotEqual(): void
    {
        $dateDecorator    = $this->createStub(DateDecorator::class);
        $timezoneResolver = $this->createStub(TimezoneResolver::class);

        $filter        = [
            'operator' => '!=',
        ];
        $contactSegmentFilterCrate = new ContactSegmentFilterCrate($filter);
        $dateOptionParameters      = new DateOptionParameters($contactSegmentFilterCrate, [], $timezoneResolver);

        $filterDecorator = new DateRelativeInterval($dateDecorator, '+5 days', $dateOptionParameters);

        $this->assertEquals('notLike', $filterDecorator->getOperator($contactSegmentFilterCrate));
    }

    public function testGetOperatorLessOrEqual(): void
    {
        $dateDecorator    = $this->createMock(DateDecorator::class);
        $timezoneResolver = $this->createStub(TimezoneResolver::class);

        $dateDecorator->method('getOperator')
            ->with()
            ->willReturn('==<<'); // Test that value is really returned from Decorator

        $filter        = [
            'operator' => '=<',
        ];
        $contactSegmentFilterCrate = new ContactSegmentFilterCrate($filter);
        $dateOptionParameters      = new DateOptionParameters($contactSegmentFilterCrate, [], $timezoneResolver);

        $filterDecorator = new DateRelativeInterval($dateDecorator, '+5 days', $dateOptionParameters);

        $this->assertEquals('==<<', $filterDecorator->getOperator($contactSegmentFilterCrate));
    }

    public function testGetParameterValuePlusDaysWithGreaterOperator(): void
    {
        $dateDecorator    = $this->createStub(DateDecorator::class);
        $timezoneResolver = $this->createMock(TimezoneResolver::class);

        $date = new DateTimeHelper('2018-03-02', null, 'local');

        $timezoneResolver->method('getDefaultDate')
            ->with()
            ->willReturn($date);

        $filter = [
            'operator' => '>',
        ];
        $contactSegmentFilterCrate = new ContactSegmentFilterCrate($filter);
        $dateOptionParameters      = new DateOptionParameters($contactSegmentFilterCrate, [], $timezoneResolver);

        $filterDecorator = new DateRelativeInterval($dateDecorator, '+5 days', $dateOptionParameters);

        $this->assertEquals('2018-03-07', $filterDecorator->getParameterValue($contactSegmentFilterCrate));
    }

    public function testGetParameterValueMinusMonthWithNotEqualOperator(): void
    {
        $dateDecorator    = $this->createStub(DateDecorator::class);
        $timezoneResolver = $this->createMock(TimezoneResolver::class);

        $date = new DateTimeHelper('2018-03-02', null, 'local');

        $timezoneResolver->method('getDefaultDate')
            ->with()
            ->willReturn($date);

        $filter = [
            'operator' => '!=',
        ];
        $contactSegmentFilterCrate = new ContactSegmentFilterCrate($filter);
        $dateOptionParameters      = new DateOptionParameters($contactSegmentFilterCrate, [], $timezoneResolver);

        $filterDecorator = new DateRelativeInterval($dateDecorator, '-3 months', $dateOptionParameters);

        $this->assertEquals('2017-12-02%', $filterDecorator->getParameterValue($contactSegmentFilterCrate));
    }

    public function testGetParameterValueDaysAgoWithNotEqualOperator(): void
    {
        $dateDecorator    = $this->createStub(DateDecorator::class);
        $timezoneResolver = $this->createMock(TimezoneResolver::class);

        $date = new DateTimeHelper('2018-03-02', null, 'local');

        $timezoneResolver->method('getDefaultDate')
            ->with()
            ->willReturn($date);

        $filter = [
            'operator' => '!=',
        ];
        $contactSegmentFilterCrate = new ContactSegmentFilterCrate($filter);
        $dateOptionParameters      = new DateOptionParameters($contactSegmentFilterCrate, [], $timezoneResolver);

        $filterDecorator = new DateRelativeInterval($dateDecorator, '5 days ago', $dateOptionParameters);

        $this->assertEquals('2018-02-25%', $filterDecorator->getParameterValue($contactSegmentFilterCrate));
    }

    public function testGetParameterValueYearsAgoWithGreaterOperator(): void
    {
        $dateDecorator    = $this->createStub(DateDecorator::class);
        $timezoneResolver = $this->createMock(TimezoneResolver::class);

        $date = new DateTimeHelper('2018-03-02', null, 'local');

        $timezoneResolver->method('getDefaultDate')
            ->with()
            ->willReturn($date);

        $filter = [
            'operator' => '>',
        ];
        $contactSegmentFilterCrate = new ContactSegmentFilterCrate($filter);
        $dateOptionParameters      = new DateOptionParameters($contactSegmentFilterCrate, [], $timezoneResolver);

        $filterDecorator = new DateRelativeInterval($dateDecorator, '2 years ago', $dateOptionParameters);

        $this->assertEquals('2016-03-02', $filterDecorator->getParameterValue($contactSegmentFilterCrate));
    }

    public function testGetParameterValueDaysWithEqualOperator(): void
    {
        $dateDecorator    = $this->createStub(DateDecorator::class);
        $timezoneResolver = $this->createMock(TimezoneResolver::class);

        $date = new DateTimeHelper('2018-03-02', null, 'local');

        $timezoneResolver->method('getDefaultDate')
            ->with()
            ->willReturn($date);

        $filter = [
            'operator' => '=',
        ];
        $contactSegmentFilterCrate = new ContactSegmentFilterCrate($filter);
        $dateOptionParameters      = new DateOptionParameters($contactSegmentFilterCrate, [], $timezoneResolver);

        $filterDecorator = new DateRelativeInterval($dateDecorator, '5 days', $dateOptionParameters);

        $this->assertEquals('2018-03-07%', $filterDecorator->getParameterValue($contactSegmentFilterCrate));
    }

    public function testGetWhereReturnsCompositeExpression(): void
    {
        $dateDecorator        = $this->createMock(DateDecorator::class);
        $timezoneResolver     = $this->createStub(TimezoneResolver::class);
        $filterCrate          = new ContactSegmentFilterCrate(['operator' => '=']);
        $dateOptionParameters = new DateOptionParameters($filterCrate, [], $timezoneResolver);

        // Mock CompositeExpression return
        $composite = CompositeExpression::and('field = 1', 'field = 2');
        $dateDecorator->expects($this->once())
            ->method('getWhere')
            ->with($filterCrate)
            ->willReturn($composite);

        $decorator = new DateRelativeInterval($dateDecorator, '+5 days', $dateOptionParameters);
        $result    = $decorator->getWhere($filterCrate);

        $this->assertInstanceOf(CompositeExpression::class, $result);
        $this->assertSame($composite, $result);
    }

    public function testGetWhereReturnsString(): void
    {
        $dateDecorator        = $this->createMock(DateDecorator::class);
        $timezoneResolver     = $this->createStub(TimezoneResolver::class);
        $filterCrate          = new ContactSegmentFilterCrate(['operator' => '=']);
        $dateOptionParameters = new DateOptionParameters($filterCrate, [], $timezoneResolver);

        // Mock string return
        $expectedWhere = "date_field > '2023-01-01'";
        $dateDecorator->expects($this->once())
            ->method('getWhere')
            ->willReturn($expectedWhere);

        $decorator = new DateRelativeInterval($dateDecorator, '+5 days', $dateOptionParameters);
        $this->assertSame($expectedWhere, $decorator->getWhere($filterCrate));
    }

    public function testGetWhereReturnsNull(): void
    {
        $dateDecorator        = $this->createMock(DateDecorator::class);
        $timezoneResolver     = $this->createStub(TimezoneResolver::class);
        $filterCrate          = new ContactSegmentFilterCrate(['operator' => '=']);
        $dateOptionParameters = new DateOptionParameters($filterCrate, [], $timezoneResolver);

        // Mock null return
        $dateDecorator->expects($this->once())
            ->method('getWhere')
            ->willReturn(null);

        $decorator = new DateRelativeInterval($dateDecorator, '+5 days', $dateOptionParameters);
        $this->assertNull($decorator->getWhere($filterCrate));
    }
}
