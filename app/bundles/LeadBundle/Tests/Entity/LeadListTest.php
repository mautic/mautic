<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Entity;

use Mautic\LeadBundle\Entity\LeadList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LeadListTest extends TestCase
{
    public function testAddLegacyParamsWithEmptyFilters(): void
    {
        $entity = new LeadList();
        $this->assertSame([], $entity->getFilters());
    }

    public function testAddLegacyParamsWithLegacyFilters(): void
    {
        $entity = new LeadList();

        $entity->setFilters(
            [
                [
                    'object'   => 'lead',
                    'glue'     => 'and',
                    'field'    => 'owner_id',
                    'type'     => 'lookup_id',
                    'operator' => '=',
                    'display'  => 'John Doe',
                    'filter'   => '4',
                ],
            ]
        );

        $this->assertSame(
            [
                [
                    'object'   => 'lead',
                    'glue'     => 'and',
                    'field'    => 'owner_id',
                    'type'     => 'lookup_id',
                    'operator' => '=',
                    'display'  => 'John Doe',
                    'filter'   => '4',
                ],
            ],
            $entity->getFilters()
        );
    }

    public function testAddLegacyParamsWithNewFilters(): void
    {
        $entity = new LeadList();

        $entity->setFilters(
            [
                [
                    'object'     => 'lead',
                    'glue'       => 'and',
                    'field'      => 'owner_id',
                    'type'       => 'lookup_id',
                    'operator'   => '=',
                    'properties' => [
                        'display' => 'John Doe',
                        'filter'  => '4',
                    ],
                ],
                [
                    'object'     => 'lead',
                    'glue'       => 'and',
                    'field'      => 'city',
                    'type'       => 'text',
                    'operator'   => '=',
                    'properties' => [
                        'filter'  => 'Prague',
                    ],
                ],
            ]
        );

        $this->assertSame(
            [
                [
                    'object'     => 'lead',
                    'glue'       => 'and',
                    'field'      => 'owner_id',
                    'type'       => 'lookup_id',
                    'operator'   => '=',
                    'properties' => [
                        'display' => 'John Doe',
                        'filter'  => '4',
                    ],
                    'filter'  => '4',
                    'display' => 'John Doe',
                ],
                [
                    'object'     => 'lead',
                    'glue'       => 'and',
                    'field'      => 'city',
                    'type'       => 'text',
                    'operator'   => '=',
                    'properties' => [
                        'filter'  => 'Prague',
                    ],
                    'filter'  => 'Prague',
                    'display' => null,
                ],
            ],
            $entity->getFilters()
        );
    }

    public function testAddLegacyParamsWithHybridFilters(): void
    {
        $entity = new LeadList();

        $entity->setFilters(
            [
                [
                    'object'     => 'lead',
                    'glue'       => 'and',
                    'field'      => 'owner_id',
                    'type'       => 'lookup_id',
                    'operator'   => '=',
                    'filter'     => 'outdated_id',
                    'display'    => 'Outdated Name',
                    'properties' => [
                        'display' => 'John Doe',
                        'filter'  => '4',
                    ],
                ],
            ]
        );

        $this->assertSame(
            [
                [
                    'object'     => 'lead',
                    'glue'       => 'and',
                    'field'      => 'owner_id',
                    'type'       => 'lookup_id',
                    'operator'   => '=',
                    'filter'     => '4',
                    'display'    => 'John Doe',
                    'properties' => [
                        'display' => 'John Doe',
                        'filter'  => '4',
                    ],
                ],
            ],
            $entity->getFilters()
        );
    }

    /**
     * @param array<string, array<int, mixed>> $changes
     */
    #[DataProvider('setIsGlobalDataProvider')]
    public function testSetIsGlobal(mixed $value, mixed $expected, array $changes): void
    {
        $segment = new LeadList();
        $segment->setIsGlobal($value);

        $this->assertSame($expected, $segment->getIsGlobal());
        $this->assertSame($changes, $segment->getChanges());
    }

    /**
     * @return iterable<array{0: mixed, 1: mixed, 2: array<string, array{0: mixed, 1: mixed}>}>
     */
    public static function setIsGlobalDataProvider(): iterable
    {
        yield [null, false, ['isGlobal' => [true, false]]];
        yield [true, true, []];
        yield [false, false, ['isGlobal' => [true, false]]];
        yield ['', false, ['isGlobal' => [true, false]]];
        yield [0, false, ['isGlobal' => [true, false]]];
        yield ['string', true, []];
    }

    /**
     * @param array<string, array<int, mixed>> $changes
     */
    #[DataProvider('setIsPreferenceCenterDataProvider')]
    public function testSetIsPreferenceCenter(mixed $value, mixed $expected, array $changes): void
    {
        $segment = new LeadList();
        $segment->setIsPreferenceCenter($value);

        $this->assertSame($expected, $segment->getIsPreferenceCenter());
        $this->assertSame($changes, $segment->getChanges());
    }

    /**
     * @return iterable<array{0: mixed, 1: mixed, 2: array<string, array{0: mixed, 1: mixed}>}>
     */
    public static function setIsPreferenceCenterDataProvider(): iterable
    {
        yield [null, false, []];
        yield [true, true, ['isPreferenceCenter' => [false, true]]];
        yield [false, false, []];
        yield ['', false, []];
        yield [0, false, []];
        yield ['string', true, ['isPreferenceCenter' => [false, true]]];
    }

    public function testFirstFilterGlueIsAlwaysAnd(): void
    {
        $entity = new LeadList();
        $entity->setFilters([
            [
                'object'     => 'lead',
                'glue'       => 'or',
                'field'      => 'owner_id',
                'type'       => 'lookup_id',
                'operator'   => '=',
                'properties' => [
                    'display' => 'John Doe',
                    'filter'  => '4',
                ],
            ],
            [
                'object'     => 'lead',
                'glue'       => 'and',
                'field'      => 'city',
                'type'       => 'text',
                'operator'   => '=',
                'properties' => [
                    'filter'  => 'Prague',
                ],
            ],
        ]);

        $this->assertSame(
            [
                [
                    'object'     => 'lead',
                    'glue'       => 'and',
                    'field'      => 'owner_id',
                    'type'       => 'lookup_id',
                    'operator'   => '=',
                    'properties' => [
                        'display' => 'John Doe',
                        'filter'  => '4',
                    ],
                    'filter'  => '4',
                    'display' => 'John Doe',
                ],
                [
                    'object'     => 'lead',
                    'glue'       => 'and',
                    'field'      => 'city',
                    'type'       => 'text',
                    'operator'   => '=',
                    'properties' => [
                        'filter'  => 'Prague',
                    ],
                    'filter'  => 'Prague',
                    'display' => null,
                ],
            ],
            $entity->getFilters(),
            'The first filter glue must be "and".'
        );
    }

    public function testSetRebuildIntervalMinutesRecordsTheChange(): void
    {
        $segment = new LeadList();
        $segment->setRebuildIntervalMinutes(null);
        $this->assertSame([], $segment->getChanges());

        $segment->setRebuildIntervalMinutes(30);
        $this->assertSame(30, $segment->getRebuildIntervalMinutes());
        $this->assertSame(['rebuildIntervalMinutes' => [null, 30]], $segment->getChanges());
    }

    public function testCloneKeepsTheRebuildIntervalAndForgetsTheLastRebuildStart(): void
    {
        $segment = new LeadList();
        $segment->setRebuildIntervalMinutes(30);
        $segment->setLastRebuildStartDate(new \DateTime());

        $clone = clone $segment;

        $this->assertSame(30, $clone->getRebuildIntervalMinutes());
        $this->assertNull($clone->getLastRebuildStartDate());
    }

    #[DataProvider('rebuildDueDataProvider')]
    public function testIsRebuildDue(?int $intervalMinutes, ?string $lastStart, ?string $lastBuilt, bool $isDue): void
    {
        $segment = new LeadList();
        $segment->setRebuildIntervalMinutes($intervalMinutes);
        $segment->setLastRebuildStartDate($lastStart ? new \DateTime($lastStart) : null);
        $segment->setLastBuiltDate($lastBuilt ? new \DateTime($lastBuilt) : null);

        $this->assertSame($isDue, $segment->isRebuildDue(new \DateTime('2026-01-01 12:00:30')));
    }

    /**
     * @return iterable<string, array{?int, ?string, ?string, bool}>
     */
    public static function rebuildDueDataProvider(): iterable
    {
        yield 'no interval' => [null, '2026-01-01 12:00:00', '2026-01-01 12:00:10', true];
        yield 'rebuild never started' => [30, null, null, true];
        yield 'one minute before the interval' => [30, '2026-01-01 11:31:00', '2026-01-01 11:31:10', false];
        yield 'interval passed' => [30, '2026-01-01 11:30:00', '2026-01-01 11:30:10', true];
        yield 'interval passed in clock minutes, some seconds short' => [30, '2026-01-01 11:30:59', '2026-01-01 11:31:10', true];
        yield 'counted from the start of a long rebuild, not from its end' => [30, '2026-01-01 11:30:00', '2026-01-01 11:50:00', true];
        yield 'unfinished rebuild before the shortest interval' => [1440, '2026-01-01 11:46:00', null, false];
        yield 'unfinished rebuild after the shortest interval' => [1440, '2026-01-01 11:45:00', null, true];
        yield 'unfinished rebuild after a finished one, before the shortest interval' => [1440, '2026-01-01 11:46:00', '2025-12-31 11:46:00', false];
        yield 'unfinished rebuild after a finished one, after the shortest interval' => [1440, '2026-01-01 11:45:00', '2025-12-31 11:45:00', true];
        yield 'rebuild finished in the second it started' => [1440, '2026-01-01 11:45:00', '2026-01-01 11:45:00', false];
    }

    public function testOnlyChangedFiltersMakeTheRebuildDue(): void
    {
        $filter  = ['object' => 'lead', 'glue' => 'and', 'field' => 'city', 'type' => 'text', 'operator' => '=', 'properties' => ['filter' => 'Prague']];
        $segment = new LeadList();
        $segment->setFilters([$filter]);
        $segment->setRebuildIntervalMinutes(1440);
        $segment->setLastRebuildStartDate(new \DateTime('2026-01-01 12:00:00'));
        $segment->setLastBuiltDate(new \DateTime('2026-01-01 12:00:10'));
        $now = new \DateTime('2026-01-01 12:01:00');

        $segment->setFilters([$filter]);
        $segment->setName('New name');
        $this->assertFalse($segment->isRebuildDue($now));

        $filter['properties']['filter'] = 'Brno';
        $segment->setFilters([$filter]);
        $this->assertTrue($segment->isRebuildDue($now));
    }

    #[DataProvider('slowUnfinishedRebuildProvider')]
    public function testAnUnfinishedRebuildOfASlowSegmentWaitsLonger(int $intervalMinutes, string $now, bool $isDue): void
    {
        $segment = new LeadList();
        $segment->setRebuildIntervalMinutes($intervalMinutes);
        $segment->setLastRebuildStartDate(new \DateTime('2026-01-01 00:00:00'));
        $segment->setLastBuiltTime(1200.0);

        $this->assertSame($isDue, $segment->isRebuildDue(new \DateTime($now)));
    }

    /**
     * @return iterable<string, array{int, string, bool}>
     */
    public static function slowUnfinishedRebuildProvider(): iterable
    {
        yield 'before ten times the last build time' => [1440, '2026-01-01 03:19:00', false];
        yield 'after ten times the last build time' => [1440, '2026-01-01 03:20:00', true];
        yield 'before an interval that is shorter than that' => [120, '2026-01-01 01:59:00', false];
        yield 'after an interval that is shorter than that' => [120, '2026-01-01 02:00:00', true];
    }

    #[DataProvider('lastRebuildProvider')]
    public function testIsLastRebuildFinished(?int $intervalMinutes, ?string $lastStart, ?string $lastBuilt, bool $isFinished): void
    {
        $segment = new LeadList();
        $segment->setRebuildIntervalMinutes($intervalMinutes);
        $segment->setLastRebuildStartDate($lastStart ? new \DateTime($lastStart) : null);
        $segment->setLastBuiltDate($lastBuilt ? new \DateTime($lastBuilt) : null);

        $this->assertSame($isFinished, $segment->isLastRebuildFinished());
    }

    /**
     * @return iterable<string, array{?int, ?string, ?string, bool}>
     */
    public static function lastRebuildProvider(): iterable
    {
        yield 'no interval, so no start stored' => [null, null, '2026-01-01 12:05:00', true];
        yield 'start cleared by new filters' => [60, null, '2026-01-01 12:05:00', false];
        yield 'built after the start' => [60, '2026-01-01 12:00:00', '2026-01-01 12:05:00', true];
        yield 'built in the second of the start' => [60, '2026-01-01 12:00:00', '2026-01-01 12:00:00', true];
        yield 'built before the start' => [60, '2026-01-01 12:00:00', '2025-12-31 12:00:00', false];
        yield 'never built' => [60, '2026-01-01 12:00:00', null, false];
    }
}
