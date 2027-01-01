<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Entity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\Expression\ExpressionBuilder;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\CoreBundle\Entity\CommonRepository;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;

#[CoversClass(CommonRepository::class)]
final class CommonRepositoryTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var MockObject&CommonRepository<object>
     */
    private MockObject $repo;

    private QueryBuilder $qb;

    /**
     * @var MockObject&Connection
     */
    private MockObject $connectionMock;

    /**
     * Sets up objects used in the tests.
     */
    protected function setUp(): void
    {
        /** @var EntityManager&MockObject $emMock */
        $emMock = $this->getMockBuilder(EntityManager::class)
            ->onlyMethods(['getClassMetadata'])
            ->disableOriginalConstructor()
            ->getMock();

        /** @var ManagerRegistry&MockObject $managerRegistry */
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->method('getManagerForClass')->willReturn($emMock);
        $emMock->method('getClassMetadata')->willReturn($this->createStub(ClassMetadata::class));

        $this->repo = $this->getMockBuilder(CommonRepository::class)
            ->setConstructorArgs([$managerRegistry, Lead::class])
            ->onlyMethods([])
            ->getMock();
        $this->qb             = new QueryBuilder($emMock);
        $this->connectionMock = $this->createMock(Connection::class);
        $this->connectionMock->method('getExpressionBuilder')
            ->willReturn(new ExpressionBuilder($this->connectionMock));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mixedGroupBuilders')]
    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testMixedGroupsCallTheRepositorySearchOverride(bool $dbal): void
    {
        $repository = $this->getMockBuilder(CommonRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['parseSearchFilters', 'addCatchAllWhereClause'])
            ->getMock();
        $repository->method('addCatchAllWhereClause')->willReturn([$this->qb->expr()->eq('e.original', 1), []]);
        \Doctrine\Deprecations\Deprecation::enableTrackingDeprecations();
        $before = \Doctrine\Deprecations\Deprecation::getTriggeredDeprecations();
        $groups = [];
        $seenFilters = [];
        $repository->expects($this->exactly(2))->method('parseSearchFilters')
            ->willReturnCallback(static function ($filters, $qb, $expressions, array &$parameters) use (&$groups, &$seenFilters): void {
                $groups[] = array_map(static fn (object $filter): string => $filter->string, $filters);
                array_push($seenFilters, ...$filters);
                $expressions->add('e.plugin_enabled = 1');
                $parameters['plugin'] = 1;
            });
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('addAdvancedSearchWhereClause');
        $filters = \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString('alpha AND beta OR gamma');
        [$expression, $parameters] = $method->invoke($repository, $dbal ? new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock) : $this->qb, $filters);

        $this->assertSame([['alpha', 'beta'], ['gamma']], $groups);
        $this->assertSame(array_values($filters->root), $seenFilters);
        $this->assertSame(2, substr_count((string) $expression, 'e.plugin_enabled = 1'));
        $this->assertStringContainsString(' OR ', (string) $expression);
        $this->assertSame(['plugin' => 1], $parameters);
        $after = \Doctrine\Deprecations\Deprecation::getTriggeredDeprecations();
        $id = 'https://github.com/doctrine/dbal/pull/3851';
        $this->assertSame($before[$id] ?? 0, $after[$id] ?? 0, 'No deprecated andX()/orX() factory calls');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mixedGroupBuilders')]
    public function testOrOnlySearchCallsOverrideOnceWithTheWholeGroup(bool $dbal): void
    {
        $repository = $this->getMockBuilder(CommonRepository::class)
            ->disableOriginalConstructor()->onlyMethods(['parseSearchFilters', 'isSupportedSearchCommand'])->getMock();
        $repository->method('isSupportedSearchCommand')->willReturn(false);
        $repository->expects($this->once())->method('parseSearchFilters')
            ->willReturnCallback(function (\Countable|iterable $filters, $qb, $expressions, array &$parameters): void {
                $this->assertSame(['alpha', 'beta', 'gamma'], array_map(static fn (object $f): string => $f->string, $filters));
                $expressions->add('e.alpha = 1');
                $expressions->add('e.beta = 1');
            });
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('addAdvancedSearchWhereClause');
        [$expr] = $method->invoke($repository, $dbal ? new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock) : $this->qb, \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString('alpha OR beta OR gamma'));
        $this->assertStringContainsString(' OR ', (string) $expr);
    }

    public function testUnsupportedColonTermKeepsNegationAndOriginalParserObject(): void
    {
        $repository = $this->getMockBuilder(CommonRepository::class)
            ->disableOriginalConstructor()->onlyMethods(['isSupportedSearchCommand', 'addCatchAllWhereClause'])->getMock();
        $repository->method('isSupportedSearchCommand')->willReturn(false);
        $repository->expects($this->once())->method('addCatchAllWhereClause')->willReturnCallback(function ($qb, $literal): array {
            $this->assertSame('12:30', $literal->string);
            $this->assertSame(1, $literal->not);
            $this->assertSame(0, $literal->strict);

            return ['NOT literal', []];
        });
        $root = \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString('(!12:30)')->root[0];
        $filter = $root->children[0] ?? $root;
        $before = clone $filter;
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('getSearchFilterExpression');
        $method->invoke($repository, $this->qb, $filter);
        $this->assertEquals($before, $filter);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mixedGroupBuilders')]
    public function testNegatedLiteralCatchAllWorksOnBothBuilders(bool $dbal): void
    {
        $qb = $dbal ? new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock) : $this->qb;
        $filter = (object) ['string' => '12:30', 'strict' => true, 'not' => true];
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('addStandardCatchAllWhereClause')->getClosure($this->repo);
        [$expr, $parameters] = $method($qb, $filter, ['e.subject', 'e.name']);
        $this->assertSame(['12:30'], array_values($parameters));
        if ($dbal) {
            $this->assertStringContainsString(' NOT LIKE ', (string) $expr);
            $this->assertStringContainsString(' AND ', (string) $expr);
        } else {
            $this->assertStringStartsWith('NOT(', (string) $expr);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('literalMatchModes')]
    public function testUnsupportedPrefixPreservesExplicitMatchMode(bool $strict): void
    {
        $repository = $this->getMockBuilder(CommonRepository::class)->disableOriginalConstructor()
            ->onlyMethods(['isSupportedSearchCommand', 'addCatchAllWhereClause'])->getMock();
        $repository->method('isSupportedSearchCommand')->willReturn(false);
        $repository->expects($this->once())->method('addCatchAllWhereClause')->willReturnCallback(function ($qb, $literal) use ($strict): array {
            $this->assertSame($strict, $literal->strict);
            $this->assertSame('12:30', $literal->string);

            return ['literal', []];
        });
        $filter = (object) ['command' => '12', 'string' => '30', 'strict' => $strict, 'not' => 1];
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('getSearchFilterExpression');
        $method->invoke($repository, $this->qb, $filter);
        $this->assertSame($strict, $filter->strict);
    }

    /** @return iterable<array{bool}> */
    public static function literalMatchModes(): iterable
    {
        yield [false];
        yield [true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('zeroColonSearches')]
    public function testZeroColonPrefixRemainsPartOfTheExactLiteral(string $query, int $negated): void
    {
        $repository = $this->getMockBuilder(CommonRepository::class)->disableOriginalConstructor()
            ->onlyMethods(['isSupportedSearchCommand', 'addCatchAllWhereClause'])->getMock();
        $repository->method('isSupportedSearchCommand')->willReturn(false);
        $repository->expects($this->once())->method('addCatchAllWhereClause')->willReturnCallback(function ($qb, $literal) use ($negated): array {
            $this->assertSame('0:30', $literal->string);
            $this->assertSame(1, $literal->strict);
            $this->assertSame($negated, $literal->not);

            return ['literal', []];
        });
        $root = \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString($query)->root[0];
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('getSearchFilterExpression');
        $method->invoke($repository, $this->qb, $root->children[0] ?? $root);
    }

    /** @return iterable<string, array{string, int}> */
    public static function zeroColonSearches(): iterable
    {
        yield 'exact literal' => ['(+0:30)', 0];
        yield 'negated exact literal' => ['(!+0:30)', 1];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('opaqueColonValues')]
    public function testUnsupportedPrefixesKeepOpaqueValuesAndInitialModifiers(string $query, string $expected, int $negated): void
    {
        $repository = $this->getMockBuilder(CommonRepository::class)->disableOriginalConstructor()
            ->onlyMethods(['isSupportedSearchCommand', 'addCatchAllWhereClause'])->getMock();
        $repository->method('isSupportedSearchCommand')->willReturn(false);
        $repository->expects($this->once())->method('addCatchAllWhereClause')->willReturnCallback(function ($qb, $literal) use ($expected, $negated): array {
            $this->assertSame($expected, $literal->string);
            $this->assertSame(1, $literal->strict);
            $this->assertSame($negated, $literal->not);

            return ['literal', []];
        });
        $root = \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString($query)->root[0];
        $term = $root->children[0] ?? $root;
        $before = clone $term;
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('getSearchFilterExpression');
        $method->invoke($repository, $this->qb, $term);
        $this->assertEquals($before, $term);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function opaqueColonValues(): iterable
    {
        yield 'signed timezone value' => ['(!+UTC:+03:00)', 'UTC:+03:00', 1];
        yield 'modifier-only opaque value' => ['(!+UTC:+)', 'UTC:+', 1];
        yield 'empty prefix' => ['(+:30)', ':30', 0];
        yield 'negated empty prefix' => ['(!+:30)', ':30', 1];
        yield 'zero literal' => ['(+0)', '0', 0];
    }

    public function testModifierOnlySupportedValueIsFalse(): void
    {
        $repository = $this->getMockBuilder(CommonRepository::class)->disableOriginalConstructor()
            ->onlyMethods(['isSupportedSearchCommand', 'addSearchCommandWhereClause', 'addCatchAllWhereClause'])->getMock();
        $repository->method('isSupportedSearchCommand')->willReturn(true);
        $repository->expects($this->never())->method('addSearchCommandWhereClause');
        $repository->expects($this->never())->method('addCatchAllWhereClause');
        $term = \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString('segment:+')->root[0];
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('getSearchFilterExpression');
        [$expression, $parameters] = $method->invoke($repository, $this->qb, $term);
        $this->assertSame('1 = 0', (string) $expression);
        $this->assertSame([], $parameters);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('wrappedUnknownMissingTerms')]
    public function testWrappedModifierOnlyUnknownValueRetainsLiteralMeaning(string $query, bool $dbal): void
    {
        $qb = $dbal ? new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock) : $this->qb;
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('getSearchFilterExpression');
        $repository = $this->getMockBuilder(CommonRepository::class)->disableOriginalConstructor()
            ->onlyMethods(['isSupportedSearchCommand', 'addCatchAllWhereClause'])->getMock();
        $repository->method('isSupportedSearchCommand')->willReturn(false);
        $repository->expects($this->once())->method('addCatchAllWhereClause')->willReturnCallback(function ($builder, $literal): array {
            $this->assertSame('UTC:+', $literal->string);
            $this->assertSame(1, $literal->strict);
            $this->assertSame(1, $literal->not);

            return [$builder->expr()->neq('e.subject', ':subject'), ['subject' => 'UTC:+']];
        });
        $root = \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString($query)->root[0];
        [$expression, $parameters] = $method->invoke($repository, $qb, $root);
        $this->assertStringNotContainsString('1 = 0', (string) $expression);
        $this->assertSame(['subject' => 'UTC:+'], $parameters);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function wrappedUnknownMissingTerms(): iterable
    {
        foreach (['ORM' => false, 'DBAL' => true] as $builder => $dbal) {
            yield $builder.' one wrapper' => ['(!+UTC:+)', $dbal];
            yield $builder.' two wrappers' => ['((!+UTC:+))', $dbal];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('wrappedSupportedMissingTerms')]
    public function testWrappedSupportedMissingValueNeverMatchesRows(string $query, bool $dbal): void
    {
        $qb = $dbal ? new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock) : $this->qb;
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('getSearchFilterExpression');
        $repository = $this->getMockBuilder(CommonRepository::class)->disableOriginalConstructor()
            ->onlyMethods(['isSupportedSearchCommand', 'addCatchAllWhereClause', 'addSearchCommandWhereClause'])->getMock();
        $repository->method('isSupportedSearchCommand')->willReturn(true);
        $repository->expects($this->never())->method('addCatchAllWhereClause');
        $repository->expects($this->never())->method('addSearchCommandWhereClause');
        [$expression, $parameters] = $method->invoke($repository, $qb, \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString($query)->root[0]);
        $this->assertSame('1 = 0', (string) $expression);
        $this->assertSame([], $parameters);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function wrappedSupportedMissingTerms(): iterable
    {
        foreach (['ORM' => false, 'DBAL' => true] as $builder => $dbal) {
            yield $builder.' negated modifier only' => ['!(subject:+)', $dbal];
            yield $builder.' nested modifier only' => ['!((subject:+))', $dbal];
            yield $builder.' empty positive' => ['(subject:)', $dbal];
            yield $builder.' empty negative' => ['(!subject:)', $dbal];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsupportedPrefixMatchModes')]
    public function testUnsupportedPrefixRetainsItsOriginalLiteralMatchMode(string $query, int $strict, int $not, string $value = 'clock:beta', bool $dbal = false): void
    {
        $repository = $this->getMockBuilder(CommonRepository::class)->disableOriginalConstructor()
            ->onlyMethods(['isSupportedSearchCommand', 'addCatchAllWhereClause'])->getMock();
        $repository->method('isSupportedSearchCommand')->willReturn(false);
        $repository->expects($this->once())->method('addCatchAllWhereClause')->willReturnCallback(function ($qb, $literal) use ($strict, $not, $value): array {
            $this->assertSame($value, $literal->string);
            $this->assertSame($strict, $literal->strict);
            $this->assertSame($not, $literal->not);

            return [$qb->expr()->eq('e.subject', ':subject'), ['subject' => 'clock:beta']];
        });
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('getSearchFilterExpression');
        $method->invoke($repository, $dbal ? new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock) : $this->qb, \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString($query)->root[0]);
    }

    /** @return iterable<string, array{string, int, int}|array{string, int, int, string}|array{string, int, int, string, bool}> */
    public static function unsupportedPrefixMatchModes(): iterable
    {
        yield 'DBAL quoted tail stays negated' => ['(!clock:"a"b)', 0, 1, 'clock:"a"b', true];
        yield 'DBAL quoted tail stays positive' => ['(clock:"a"b)', 0, 0, 'clock:"a"b', true];
        yield 'DBAL quoted tail stays exact' => ['(!+clock:"a"b)', 1, 1, 'clock:"a"b', true];
        yield 'quoted tail stays one negated opaque term' => ['(!clock:"a"b)', 0, 1, 'clock:"a"b'];
        yield 'quoted tail stays one positive opaque term' => ['(clock:"a"b)', 0, 0, 'clock:"a"b'];
        yield 'quoted tail keeps explicit exact mode' => ['(!+clock:"a"b)', 1, 1, 'clock:"a"b'];
        yield 'bare prefix' => ['clock:beta', 1, 0];
        yield 'bare negated prefix' => ['!clock:beta', 1, 1];
        yield 'parenthesized literal' => ['(clock:beta)', 0, 0];
        yield 'parenthesized negated literal' => ['(!clock:beta)', 0, 1];
        yield 'explicit exact parenthesized literal' => ['(+clock:beta)', 1, 0];
        yield 'nested literal' => ['((clock:beta))', 0, 0];
        yield 'legacy whitespace-reparsed command' => ['( clock:beta )', 1, 0];
        yield 'empty unsupported parenthesized literal' => ['(clock:)', 0, 0, 'clock:'];
        yield 'empty unsupported negated literal' => ['(!clock:)', 0, 1, 'clock:'];
        yield 'quoted empty unsupported literal' => ['(clock:"")', 0, 0, 'clock:""'];
        yield 'literal operator capitalization' => ['(clock:OR)', 0, 0, 'clock:OR'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('urlLikeKnownCommands')]
    public function testUrlLikeKnownCommandRetainsItsFieldScope(string $query, string $expected, int $not, bool $dbal): void
    {
        $repository = $this->getMockBuilder(CommonRepository::class)->disableOriginalConstructor()
            ->onlyMethods(['isSupportedSearchCommand', 'addSearchCommandWhereClause', 'addCatchAllWhereClause'])->getMock();
        $repository->method('isSupportedSearchCommand')->willReturnCallback(static fn (&$command, &$value): bool => 'subject' === $command);
        $repository->expects($this->never())->method('addCatchAllWhereClause');
        $repository->expects($this->once())->method('addSearchCommandWhereClause')->willReturnCallback(function ($builder, $filter) use ($expected, $not): array {
            $this->assertSame('subject', $filter->command);
            $this->assertSame($expected, $filter->string);
            $this->assertSame($not, $filter->not);

            return [$builder->expr()->eq('e.subject', ':subject'), ['subject' => $expected]];
        });
        $root = \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString($query)->root[0];
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('getSearchFilterExpression');
        [$expression, $parameters] = $method->invoke($repository, $dbal ? new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock) : $this->qb, $root);
        $this->assertStringContainsString('e.subject', (string) $expression);
        $this->assertSame(['subject' => $expected], $parameters);
    }

    /** @return iterable<string, array{string, string, int, bool}> */
    public static function urlLikeKnownCommands(): iterable
    {
        foreach (['ORM' => false, 'DBAL' => true] as $builder => $dbal) {
            yield $builder.' bare known command' => ['subject://release', '//release', 0, $dbal];
            yield $builder.' negated known command' => ['!subject://release', '//release', 1, $dbal];
            yield $builder.' parenthesized known command' => ['(subject://release)', '//release', 0, $dbal];
            yield $builder.' inherited scope' => ['subject:(subject://release)', '//release', 0, $dbal];
            yield $builder.' quoted tail keeps URL-like scope' => ['subject://release"tail"', '//release"tail"', 0, $dbal];
            yield $builder.' explicit value is not reinterpreted' => ['subject:subject://release', 'subject://release', 0, $dbal];
        }
    }

    public function testUnsupportedExplicitCommandFallsBackWithinItsInheritedScope(): void
    {
        $repository = $this->getMockBuilder(CommonRepository::class)->disableOriginalConstructor()
            ->onlyMethods(['isSupportedSearchCommand', 'addSearchCommandWhereClause', 'addCatchAllWhereClause'])->getMock();
        $repository->method('isSupportedSearchCommand')->willReturnCallback(static fn (&$command, &$value): bool => 'subject' === $command);
        $repository->expects($this->never())->method('addCatchAllWhereClause');
        $repository->expects($this->once())->method('addSearchCommandWhereClause')->willReturnCallback(function ($qb, $filter): array {
            $this->assertSame('subject', $filter->command);
            $this->assertSame('clock:12:30', $filter->string);

            return ['subject literal', []];
        });
        $filter = \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString('subject:(clock:12:30 OR name:absent)')->root[0]->children[0];
        $this->assertSame('clock', $filter->command);
        $this->assertSame('subject', $filter->inheritedCommand);
        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('getSearchFilterExpression');
        $method->invoke($repository, $this->qb, $filter);
        $this->assertSame('clock', $filter->command);
    }

    public function testSingleUnsupportedLiteralUsesTheRepositorySearchOverride(): void
    {
        $repository = $this->getMockBuilder(CommonRepository::class)
            ->disableOriginalConstructor()->onlyMethods(['parseSearchFilters', 'isSupportedSearchCommand'])->getMock();
        $repository->method('isSupportedSearchCommand')->willReturn(false);
        $repository->expects($this->once())->method('parseSearchFilters')
            ->willReturnCallback(function (\Countable|iterable $filters, $qb, $expressions, array &$parameters): void {
                $this->assertCount(1, $filters);
                $this->assertSame('clock', $filters[0]->command);
                $this->assertSame('a', $filters[0]->string);
                $this->assertSame('"a"b', $filters[0]->literalCommandValue);
                $expressions->add('e.subject = 1');
            });

        $method = (new \ReflectionClass(CommonRepository::class))->getMethod('getSearchFilterExpression');
        [$expression] = $method->invoke($repository, $this->qb, \Mautic\CoreBundle\Helper\SearchStringHelper::parseSearchString('(!clock:"a"b)')->root[0]);

        $this->assertStringContainsString('e.subject = 1', (string) $expression);
    }

    public static function mixedGroupBuilders(): iterable
    {
        yield 'ORM' => [false];
        yield 'DBAL' => [true];
    }

    #[TestDox('Check that the query is being build without providing any order statements')]
    public function testBuildingQueryWithUndefinedOrder(): void
    {
        $this->callProtectedMethod('buildClauses', [$this->qb, []]);
        $this->assertSame('SELECT e', (string) $this->qb);
    }

    #[TestDox('Check that providing orderBy and orderByDir builds the query correctly')]
    public function testBuildingQueryWithBasicOrder(): void
    {
        $args = [
            'orderBy'    => 'e.someCol',
            'orderByDir' => 'DESC',
        ];
        $this->callProtectedMethod('buildClauses', [$this->qb, $args]);
        $this->assertSame('SELECT e ORDER BY e.someCol DESC', (string) $this->qb);
    }

    #[TestDox('Check that array of ORDER statements is correct')]
    public function testBuildingQueryWithOrderArray(): void
    {
        $args = [
            'filter' => [
                'order' => [
                    [
                        'col' => 'e.someCol',
                        'dir' => 'DESC',
                    ],
                ],
            ],
        ];
        $this->callProtectedMethod('buildClauses', [$this->qb, $args]);
        $this->assertSame('SELECT e ORDER BY e.someCol DESC', (string) $this->qb);
    }

    #[TestDox('Check that order by validation will allow dots in the column name')]
    public function testValidateOrderByClauseWithColContainingAliasWillNotRemoveTheDot(): void
    {
        $provided = [
            'col' => 'e.someCol',
            'dir' => 'DESC',
        ];

        $expected = [
            'col' => 'e.someCol',
            'dir' => 'DESC',
        ];

        $result = $this->callProtectedMethod('validateOrderByClause', [$provided]);
        $this->assertSame($expected, $result);
    }

    #[TestDox('Check that order validation will remove funky characters that can be used in an attack')]
    public function testValidateOrderByClauseWillRemoveFunkyChars(): void
    {
        $provided = [
            'col' => '" DELETE * FROM users',
        ];

        $expected = [
            'col' => 'DELETEFROMusers',
            'dir' => 'ASC',
        ];

        $result = $this->callProtectedMethod('validateOrderByClause', [$provided]);
        $this->assertSame($expected, $result);
    }

    #[TestDox('Check that order validation will throw an exception if column name is missing')]
    public function testValidateOrderByClauseWithMissingCol(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->callProtectedMethod('validateOrderByClause', [[]]);
    }

    /**
     * Copy of.
     *
     * @see \Mautic\LeadBundle\Tests\Segment\RandomParameterNameTest::testGenerateRandomParameterName
     */
    public function testGenerateRandomParameterName(): void
    {
        $expectedValues = [
            'par0',
            'par1',
            'par2',
            'par3',
            'par4',
            'par5',
            'par6',
            'par7',
            'par8',
            'par9',
            'para',
            'parb',
            'parc',
            'pard',
            'pare',
            'parf',
            'parg',
            'parh',
            'pari',
            'parj',
            'park',
            'parl',
            'parm',
            'parn',
            'paro',
            'parp',
            'parq',
            'parr',
            'pars',
            'part',
            'paru',
            'parv',
            'parw',
            'parx',
            'pary',
            'parz',
            'par10',
            'par11',
        ];

        foreach ($expectedValues as $expectedValue) {
            $this->assertSame($expectedValue, $this->repo->generateRandomParameterName());
        }
    }

    /**
     * Calls a protected method from CommonRepository with provided argumetns.
     *
     * @param array<int, mixed> $args
     *
     * @throws \ReflectionException
     */
    private function callProtectedMethod(string $method, array $args): mixed
    {
        $reflection = new \ReflectionClass(CommonRepository::class);
        $methodRef  = $reflection->getMethod($method);

        return $methodRef->invokeArgs($this->repo, $args);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('emptyNegatedGroupProvider')]
    public function testEmptyNegatedGroupDoesNotCreateAnInvalidNotExpression(array $children): void
    {
        [$expression, $parameters] = $this->callProtectedMethod('getSearchFilterExpression', [
            $this->qb,
            (object) ['not' => 1, 'children' => $children],
        ]);
        $this->assertSame('', (string) $expression);
        $this->assertSame([], $parameters);
    }

    /**
     * @return iterable<string, array{array<int, object>}>
     */
    public static function emptyNegatedGroupProvider(): iterable
    {
        yield 'empty children' => [[]];
        yield 'whitespace-only children' => [[(object) [
            'type'   => 'and',
            'command' => '',
            'string' => '',
            'not'    => 0,
            'strict' => 0,
        ]]];
    }

    public function testEmptyFilterKeepsItsOrBoundary(): void
    {
        $repository = $this->getMockBuilder(CommonRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['addCatchAllWhereClause'])
            ->getMock();
        $repository->method('addCatchAllWhereClause')->willReturnCallback(
            static fn ($qb, $filter): array => [$filter->string, []]
        );
        $filters = (object) ['root' => [
            (object) ['type' => 'and', 'string' => 'first'],
            (object) ['type' => 'or', 'string' => ''],
            (object) ['type' => 'and', 'string' => 'last'],
        ]];
        $method = new \ReflectionMethod(CommonRepository::class, 'addAdvancedSearchWhereClause');
        [$expression] = $method->invoke($repository, $this->qb, $filters);

        $this->assertSame('first OR last', (string) $expression);
    }

    public function testArgumentCSVArray(): void
    {
        $qb   = new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock);
        $args = [
            [
                'col'   => 'l.user_id',
                'expr'  => 'in',
                'val'   => '"1","2","3","4"',
            ],
        ];
        $matchArgs = explode(',', $args[0]['val']);
        array_walk($matchArgs, function (string &$element): void { $element = trim($element, '"'); });

        $this->callBuildWhereClauseFromArray($qb, $args);

        $this->assertStringStartsWith('l.user_id IN (', (string) $qb->getQueryPart('where'));
        $parameters = $qb->getParameters();
        $this->assertEquals($matchArgs, array_shift($parameters));

        $qb   = new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock);
        $args = [
            [
                'col'   => 'l.user_id',
                'expr'  => 'notIn',
                'val'   => '"1","2","3","4"',
            ],
        ];
        $matchArgs = explode(',', $args[0]['val']);
        array_walk($matchArgs, function (string &$element): void { $element = trim($element, '"'); });

        $this->callBuildWhereClauseFromArray($qb, $args);

        $this->assertStringStartsWith('l.user_id NOT IN (', (string) $qb->getQueryPart('where'));
        $parameters = $qb->getParameters();
        $this->assertEquals($matchArgs, array_shift($parameters));
    }

    public function testNoEnquotedArgumentCSVArray(): void
    {
        $qb   = new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock);
        $args = [
            [
                'col'   => 'l.user_id',
                'expr'  => 'in',
                'val'   => '1,2,3,4',
            ],
        ];
        $matchArgs = explode(',', $args[0]['val']);
        array_walk($matchArgs, function (string &$element): void { $element = trim($element, '"'); });

        $this->callBuildWhereClauseFromArray($qb, $args);

        $this->assertStringStartsWith('l.user_id IN (', (string) $qb->getQueryPart('where'));

        $parameters = $qb->getParameters();
        $this->assertEquals($matchArgs, array_shift($parameters));

        $qb   = new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock);
        $args = [
            [
                'col'   => 'l.user_id',
                'expr'  => 'notIn',
                'val'   => '1,2,3,4',
            ],
        ];
        $matchArgs = explode(',', $args[0]['val']);
        array_walk($matchArgs, function (string &$element): void { $element = trim($element, '"'); });

        $this->callBuildWhereClauseFromArray($qb, $args);

        $this->assertStringStartsWith('l.user_id NOT IN (', (string) $qb->getQueryPart('where'));

        $parameters = $qb->getParameters();
        $this->assertEquals($matchArgs, array_shift($parameters));
    }

    public function testNoEnquotedStringArgumentCSVArray(): void
    {
        $qb   = new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock);
        $args = [
            [
                'col'   => 'l.firstname',
                'expr'  => 'in',
                'val'   => 'jan,alan,don,john',
            ],
        ];
        $matchArgs = explode(',', $args[0]['val']);
        array_walk($matchArgs, function (string &$element): void { $element = trim($element, '"'); });

        $this->callBuildWhereClauseFromArray($qb, $args);

        $this->assertStringStartsWith($args[0]['col'].' IN (', (string) $qb->getQueryPart('where'));

        $parameters = $qb->getParameters();
        $this->assertEquals($matchArgs, array_shift($parameters));

        $qb   = new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock);
        $args = [
            [
                'col'   => 'l.firstname',
                'expr'  => 'notIn',
                'val'   => 'jan,alan,don,john',
            ],
        ];
        $matchArgs = explode(',', $args[0]['val']);
        array_walk($matchArgs, function (string &$element): void { $element = trim($element, '"'); });

        $this->callBuildWhereClauseFromArray($qb, $args);

        $this->assertStringStartsWith($args[0]['col'].' NOT IN (', (string) $qb->getQueryPart('where'));

        $parameters = $qb->getParameters();
        $this->assertEquals($matchArgs, array_shift($parameters));
    }

    public function testStringArgumentInterpretedAsSingleValueEnquoted(): void
    {
        $qb   = new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock);
        $args = [
            [
                'col'   => 'l.firstname',
                'expr'  => 'in',
                'val'   => '"jan,alan,don,john"',
            ],
        ];

        $this->callBuildWhereClauseFromArray($qb, $args);

        $this->assertStringStartsWith($args[0]['col'].' = ', (string) $qb->getQueryPart('where'));
        $parameters = $qb->getParameters();
        $this->assertEquals(trim($args[0]['val'], '"'), array_shift($parameters));

        $qb   = new \Doctrine\DBAL\Query\QueryBuilder($this->connectionMock);
        $args = [
            [
                'col'   => 'l.firstname',
                'expr'  => 'notIn',
                'val'   => '"jan,alan,don,john"',
            ],
        ];

        $this->callBuildWhereClauseFromArray($qb, $args);

        $this->assertStringStartsWith($args[0]['col'].' <> ', (string) $qb->getQueryPart('where'));
        $parameters = $qb->getParameters();
        $this->assertEquals(trim($args[0]['val'], '"'), array_shift($parameters));
    }

    /**
     * @param array<int, mixed> $args
     */
    private function callBuildWhereClauseFromArray(\Doctrine\DBAL\Query\QueryBuilder $qb, array $args): mixed
    {
        $reflection = new \ReflectionClass(CommonRepository::class);
        $method     = $reflection->getMethod('buildWhereClauseFromArray');

        return $method->invokeArgs($this->repo, [$qb, $args]);
    }
}
