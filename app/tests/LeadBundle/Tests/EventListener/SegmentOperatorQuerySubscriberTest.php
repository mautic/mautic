<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\EventListener;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Doctrine\ORM\Query\Expr\Func;
use Mautic\LeadBundle\Event\SegmentOperatorQueryBuilderEvent;
use Mautic\LeadBundle\EventListener\SegmentOperatorQuerySubscriber;
use Mautic\LeadBundle\Segment\ContactSegmentFilter;
use Mautic\LeadBundle\Segment\ContactSegmentFilterCrate;
use Mautic\LeadBundle\Segment\OperatorOptions;
use Mautic\LeadBundle\Segment\Query\Expression\ExpressionBuilder;
use Mautic\LeadBundle\Segment\Query\QueryBuilder;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class SegmentOperatorQuerySubscriberTest extends TestCase
{
    /**
     * @var MockObject&QueryBuilder
     */
    private MockObject $queryBuilder;

    /**
     * @var MockObject&ExpressionBuilder
     */
    private MockObject $expressionBuilder;

    /**
     * @var MockObject&ContactSegmentFilter
     */
    private MockObject $contactSegmentFilter;

    private SegmentOperatorQuerySubscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();

        $this->queryBuilder         = $this->createMock(QueryBuilder::class);
        $this->expressionBuilder    = $this->createMock(ExpressionBuilder::class);
        $this->contactSegmentFilter = $this->createMock(ContactSegmentFilter::class);
        $this->subscriber           = new SegmentOperatorQuerySubscriber();

        $this->queryBuilder->method('expr')->willReturn($this->expressionBuilder);
        $this->queryBuilder->method('getTableAlias')->willReturn('l');
    }

    public function testOnEmptyOperatorIfNotEmpty(): void
    {
        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            'paramenter_holder_1'
        );

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('unicorn');

        $this->queryBuilder->expects($this->never())
            ->method('addLogic');

        $this->subscriber->onEmptyOperator($event);

        $this->assertFalse($event->wasOperatorHandled());
    }

    #[DataProvider('dataOnEmptyOperatorIfEmpty')]
    public function testOnEmptyOperatorIfEmpty(bool $doesColumnSupportEmptyValue, string $expectedExpression): void
    {
        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            'paramenter_holder_1'
        );

        $this->contactSegmentFilter->method('getField')
            ->willReturn('email');

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('empty');

        $this->contactSegmentFilter->method('getGlue')
            ->willReturn(CompositeExpression::TYPE_AND);

        $this->contactSegmentFilter->method('doesColumnSupportEmptyValue')
            ->willReturn($doesColumnSupportEmptyValue);

        $this->queryBuilder->expects($this->once())
            ->method('addLogic')
            ->with(
                $expectedExpression,
                CompositeExpression::TYPE_AND
            );

        $this->expressionBuilder->expects($this->once())
            ->method('isNull')
            ->with('l.email')
            ->willReturnCallback(fn ($x): string => $x.' IS NULL');

        $this->expressionBuilder->expects($doesColumnSupportEmptyValue ? $this->once() : $this->never())
            ->method('eq')
            ->with('l.email')
            ->willReturnCallback(fn ($x, $y): string => $x.' = '.$y);

        $this->expressionBuilder->expects($doesColumnSupportEmptyValue ? $this->once() : $this->never())
            ->method('literal')
            ->with('')
            ->willReturn("''");

        $this->subscriber->onEmptyOperator($event);

        $this->assertTrue($event->wasOperatorHandled());
    }

    /**
     * @return iterable<array<bool|string>>
     */
    public static function dataOnEmptyOperatorIfEmpty(): iterable
    {
        yield [false, 'l.email IS NULL'];
        yield [true, "(l.email IS NULL) OR (l.email = '')"];
    }

    public function testOnNotEmptyOperatorIfNotEmpty(): void
    {
        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            'paramenter_holder_1'
        );

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('unicorn');

        $this->queryBuilder->expects($this->never())
            ->method('addLogic');

        $this->subscriber->onNotEmptyOperator($event);

        $this->assertFalse($event->wasOperatorHandled());
    }

    #[DataProvider('dataOnNotEmptyOperatorIfEmpty')]
    public function testOnNotEmptyOperatorIfEmpty(bool $doesColumnSupportEmptyValue, string $expectedExpression): void
    {
        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            'paramenter_holder_1'
        );

        $this->contactSegmentFilter->method('getField')
            ->willReturn('email');

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('notEmpty');

        $this->contactSegmentFilter->method('getGlue')
            ->willReturn(CompositeExpression::TYPE_AND);

        $this->contactSegmentFilter->method('doesColumnSupportEmptyValue')
            ->willReturn($doesColumnSupportEmptyValue);

        $this->queryBuilder->expects($this->once())
            ->method('addLogic')
            ->willReturnCallback(function (CompositeExpression $expression, string $glue) use ($expectedExpression): void {
                $this->assertSame($expectedExpression, (string) $expression);
                $this->assertSame(CompositeExpression::TYPE_AND, $glue);
            });

        $this->expressionBuilder->expects($this->once())
            ->method('isNotNull')
            ->with('l.email')
            ->willReturnCallback(fn ($x): string => $x.' IS NOT NULL');

        $this->expressionBuilder->expects($doesColumnSupportEmptyValue ? $this->once() : $this->never())
            ->method('neq')
            ->with('l.email')
            ->willReturnCallback(fn ($x, $y): string => $x.' <> '.$y);

        $this->expressionBuilder->expects($doesColumnSupportEmptyValue ? $this->once() : $this->never())
            ->method('literal')
            ->with('')
            ->willReturn("''");

        $this->subscriber->onNotEmptyOperator($event);

        $this->assertTrue($event->wasOperatorHandled());
    }

    /**
     * @return iterable<array<bool|string>>
     */
    public static function dataOnNotEmptyOperatorIfEmpty(): iterable
    {
        yield [false, 'l.email IS NOT NULL'];
        yield [true, "(l.email IS NOT NULL) AND (l.email <> '')"];
    }

    public function testOnNegativeOperatorsExcludingAllWithMultipleValuesAddsAlwaysTrueExpression(): void
    {
        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            ['value_a', 'value_b']
        );

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn(OperatorOptions::EXCLUDING_ALL);

        $this->contactSegmentFilter->method('getGlue')
            ->willReturn(CompositeExpression::TYPE_AND);

        $this->queryBuilder->expects($this->once())
            ->method('addLogic')
            ->with('1 = 1', CompositeExpression::TYPE_AND);

        $this->expressionBuilder->expects($this->never())
            ->method('isNull');

        $this->subscriber->onNegativeOperators($event);

        $this->assertTrue($event->wasOperatorHandled());
    }

    public function testOnNegativeOperatorsExcludingAllWithSingleValueTreatsAsNotIn(): void
    {
        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            ['value_a']
        );

        $this->contactSegmentFilter->method('getField')
            ->willReturn('country');

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn(OperatorOptions::EXCLUDING_ALL);

        $this->contactSegmentFilter->method('getGlue')
            ->willReturn(CompositeExpression::TYPE_AND);

        $this->queryBuilder->expects($this->once())
            ->method('addLogic')
            ->with($this->anything(), CompositeExpression::TYPE_AND);

        $this->expressionBuilder->expects($this->once())
            ->method('isNull')
            ->with('l.country');

        $this->expressionBuilder->expects($this->once())
            ->method('notIn')
            ->with('l.country', ['value_a']);

        $this->expressionBuilder->expects($this->once())
            ->method('or');

        $this->subscriber->onNegativeOperators($event);

        $this->assertTrue($event->wasOperatorHandled());
    }

    public function testOnNegativeOperatorsIfNotNegativeOperator(): void
    {
        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            'paramenter_holder_1'
        );

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('unicorn');

        $this->expressionBuilder->expects($this->never())
            ->method('isNull');

        $this->subscriber->onNegativeOperators($event);

        $this->assertFalse($event->wasOperatorHandled());
    }

    public function testOnNegativeOperatorsIfNegativeOperator(): void
    {
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('expr')->willReturn(new ExpressionBuilder($this->createStub(Connection::class)));
        $queryBuilder->method('getTableAlias')->willReturn('l');

        $event = new SegmentOperatorQueryBuilderEvent(
            $queryBuilder,
            $this->contactSegmentFilter,
            ['paramenter_holder_1', 'paramenter_holder_2']
        );

        $this->contactSegmentFilter->method('getField')
            ->willReturn('email');

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('notBetween');

        $this->contactSegmentFilter->method('getGlue')
            ->willReturn(CompositeExpression::TYPE_AND);

        $queryBuilder->expects($this->once())
            ->method('addLogic')
            ->with(
                $this->callback(function (CompositeExpression $expression): bool {
                    $this->assertSame('(l.email IS NULL) OR (NOT l.email BETWEEN paramenter_holder_1 AND paramenter_holder_2)', (string) $expression);

                    return true;
                }),
                CompositeExpression::TYPE_AND
            );

        $this->subscriber->onNegativeOperators($event);

        $this->assertTrue($event->wasOperatorHandled());
    }

    public function testOnMultiselectOperatorsIfNotMultiselectOperator(): void
    {
        // todo this test triggers field check. But first need to see how the heck multiselect contact fields are being processed.
        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            ['paramenter_holder_1']
        );

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('unicorn');

        $this->subscriber->onMultiselectOperators($event);

        $this->assertFalse($event->wasOperatorHandled());
    }

    public function testOnMultiselectOperatorsIfMultiselectOperatorIncludingAll(): void
    {
        $regexpQuery = 'regexp query';
        $eventQuery  = $this->createStub(CompositeExpression::class);

        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            ['paramenter_holder_1']
        );

        $this->contactSegmentFilter->method('getField')
            ->willReturn('email');

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('multiselect');

        $this->contactSegmentFilter->method('getGlue')
            ->willReturn(CompositeExpression::TYPE_AND);

        $this->queryBuilder->expects($this->once())
            ->method('addLogic')
            ->with(
                $eventQuery,
                CompositeExpression::TYPE_AND
            );

        $this->expressionBuilder->expects($this->once())
            ->method('and')
            ->with($regexpQuery)
            ->willReturn($eventQuery);

        $this->expressionBuilder->expects($this->once())
            ->method('regexp')
            ->with('l.email', 'paramenter_holder_1')
            ->willReturn($regexpQuery);

        $contactSegmentFilterCrate = $this->createMock(ContactSegmentFilterCrate::class);
        $contactSegmentFilterCrate->method('getArray')
            ->willReturn(['operator' => OperatorOptions::INCLUDING_ALL]);

        $this->contactSegmentFilter->contactSegmentFilterCrate = $contactSegmentFilterCrate;

        $this->subscriber->onMultiselectOperators($event);

        $this->assertTrue($event->wasOperatorHandled());
    }

    public function testOnMultiselectOperatorsIfMultiselectOperatorExcludingAll(): void
    {
        $regexpQuery         = 'regexp query';
        $isNullCondition     = 'is null (field)';
        $filterField         = 'l.email';
        $regexpQueriesString = 'all regexp queries';
        $regexpQueries       = $this->createMock(CompositeExpression::class);
        $combinedQuery       = $this->createStub(CompositeExpression::class);
        $eventQuery          = $this->createStub(CompositeExpression::class);

        $regexpQueries->method('__toString')
            ->willReturn($regexpQueriesString);

        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            ['paramenter_holder_1']
        );

        $this->contactSegmentFilter->method('getField')
            ->willReturn('email');

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('multiselect');

        $this->contactSegmentFilter->method('getGlue')
            ->willReturn(CompositeExpression::TYPE_AND);

        $this->queryBuilder->expects($this->once())
            ->method('addLogic')
            ->with(
                $eventQuery,
                CompositeExpression::TYPE_AND
            );

        $this->expressionBuilder->expects($this->once())
            ->method('isNull')
            ->with($filterField)
            ->willReturn($isNullCondition);

        $this->expressionBuilder->expects($this->exactly(2))
            ->method('and')
            ->willReturnMap([
                [$regexpQuery, $regexpQueries],
                [$combinedQuery, $eventQuery],
            ]);

        $this->expressionBuilder->expects($this->once())
            ->method('or')
            ->with(new Func('NOT', $regexpQueriesString), $isNullCondition)
            ->willReturn($combinedQuery);

        $this->expressionBuilder->expects($this->once())
            ->method('regexp')
            ->with($filterField, 'paramenter_holder_1')
            ->willReturn($regexpQuery);

        $contactSegmentFilterCrate = $this->createMock(ContactSegmentFilterCrate::class);
        $contactSegmentFilterCrate->method('getArray')
            ->willReturn(['operator' => OperatorOptions::EXCLUDING_ALL]);

        $this->contactSegmentFilter->contactSegmentFilterCrate = $contactSegmentFilterCrate;

        $this->subscriber->onMultiselectOperators($event);

        $this->assertTrue($event->wasOperatorHandled());
    }

    public function testOnMultiselectOperatorsIfMultiselectOperatorIncludingAny(): void
    {
        $regexpQuery = 'regexp query';
        $eventQuery  = $this->createStub(CompositeExpression::class);

        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            ['paramenter_holder_1']
        );

        $this->contactSegmentFilter->method('getField')
            ->willReturn('email');

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('multiselect');

        $this->contactSegmentFilter->method('getGlue')
            ->willReturn(CompositeExpression::TYPE_AND);

        $this->queryBuilder->expects($this->once())
            ->method('addLogic')
            ->with(
                $eventQuery,
                CompositeExpression::TYPE_AND
            );

        $this->expressionBuilder->expects($this->once())
            ->method('or')
            ->with($regexpQuery)
            ->willReturn($eventQuery);

        $this->expressionBuilder->expects($this->once())
            ->method('regexp')
            ->with('l.email', 'paramenter_holder_1')
            ->willReturn($regexpQuery);

        $contactSegmentFilterCrate = $this->createMock(ContactSegmentFilterCrate::class);
        $contactSegmentFilterCrate->method('getArray')
            ->willReturn(['operator' => OperatorOptions::INCLUDING_ANY]);

        $this->contactSegmentFilter->contactSegmentFilterCrate = $contactSegmentFilterCrate;

        $this->subscriber->onMultiselectOperators($event);

        $this->assertTrue($event->wasOperatorHandled());
    }

    public function testOnMultiselectOperatorsIfMultiselectOperatorExcludingAny(): void
    {
        $regexpQuery         = 'regexp query';
        $isNullCondition     = 'is null (field)';
        $filterField         = 'l.email';
        $regexpQueriesString = 'all regexp queries';
        $regexpQueries       = $this->createMock(CompositeExpression::class);
        $combinedQuery       = $this->createStub(CompositeExpression::class);
        $eventQuery          = $this->createStub(CompositeExpression::class);

        $regexpQueries->method('__toString')
            ->willReturn($regexpQueriesString);

        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            ['paramenter_holder_1']
        );

        $this->contactSegmentFilter->method('getField')
            ->willReturn('email');

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('multiselect');

        $this->contactSegmentFilter->method('getGlue')
            ->willReturn(CompositeExpression::TYPE_AND);

        $this->queryBuilder->expects($this->once())
            ->method('addLogic')
            ->with(
                $eventQuery,
                CompositeExpression::TYPE_AND
            );

        $this->expressionBuilder->expects($this->once())
            ->method('isNull')
            ->with($filterField)
            ->willReturn($isNullCondition);

        $this->expressionBuilder->expects($this->exactly(2))
            ->method('and')
            ->willReturnMap([
                [$regexpQuery, $regexpQueries],
                [$combinedQuery, $eventQuery],
            ]);

        $this->expressionBuilder->expects($this->once())
            ->method('or')
            ->with($regexpQueries, $isNullCondition)
            ->willReturn($combinedQuery);

        $this->expressionBuilder->expects($this->once())
            ->method('notRegexp')
            ->with($filterField, 'paramenter_holder_1')
            ->willReturn($regexpQuery);

        $contactSegmentFilterCrate = $this->createMock(ContactSegmentFilterCrate::class);
        $contactSegmentFilterCrate->method('getArray')
            ->willReturn(['operator' => OperatorOptions::EXCLUDING_ANY]);

        $this->contactSegmentFilter->contactSegmentFilterCrate = $contactSegmentFilterCrate;

        $this->subscriber->onMultiselectOperators($event);

        $this->assertTrue($event->wasOperatorHandled());
    }

    public function testOnDefaultOperatorsIncludingAllWithMultipleValuesAddsAlwaysFalseExpression(): void
    {
        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            ['value_a', 'value_b']
        );

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn(OperatorOptions::INCLUDING_ALL);

        $this->contactSegmentFilter->method('getGlue')
            ->willReturn(CompositeExpression::TYPE_AND);

        $this->queryBuilder->expects($this->once())
            ->method('addLogic')
            ->with('1 = 0', CompositeExpression::TYPE_AND);

        $this->expressionBuilder->expects($this->never())
            ->method('in');

        $this->subscriber->onDefaultOperators($event);

        $this->assertTrue($event->wasOperatorHandled());
    }

    public function testOnDefaultOperatorsIncludingAllWithSingleValueTreatsAsIn(): void
    {
        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            ['value_a']
        );

        $this->contactSegmentFilter->method('getField')
            ->willReturn('country');

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn(OperatorOptions::INCLUDING_ALL);

        $this->contactSegmentFilter->method('getGlue')
            ->willReturn(CompositeExpression::TYPE_AND);

        $this->queryBuilder->expects($this->once())
            ->method('addLogic')
            ->with($this->anything(), CompositeExpression::TYPE_AND);

        $this->expressionBuilder->expects($this->once())
            ->method('in')
            ->with('l.country', ['value_a']);

        $this->subscriber->onDefaultOperators($event);

        $this->assertTrue($event->wasOperatorHandled());
    }

    public function testOnDefaultOperatorsIfNotDefaultOperator(): void
    {
        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            'paramenter_holder_1'
        );

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('unicorn');

        $this->subscriber->onDefaultOperators($event);

        $this->assertFalse($event->wasOperatorHandled());
    }

    public function testOnDefaultOperatorsIfDefaultOperator(): void
    {
        $event = new SegmentOperatorQueryBuilderEvent(
            $this->queryBuilder,
            $this->contactSegmentFilter,
            'paramenter_holder_1'
        );

        $this->contactSegmentFilter->method('getField')
            ->willReturn('email');

        $this->contactSegmentFilter->method('getOperator')
            ->willReturn('gt');

        $this->contactSegmentFilter->method('getGlue')
            ->willReturn(CompositeExpression::TYPE_AND);

        $this->queryBuilder->expects($this->once())
            ->method('addLogic')
            ->with(
                $this->anything(),
                CompositeExpression::TYPE_AND
            );

        $this->expressionBuilder->expects($this->once())
            ->method('gt')
            ->with('l.email', 'paramenter_holder_1');

        $this->subscriber->onDefaultOperators($event);

        $this->assertTrue($event->wasOperatorHandled());
    }
}
