<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use Mautic\CoreBundle\Helper\SearchStringHelper;

final class SearchStringHelperTest extends \PHPUnit\Framework\TestCase
{
    public function testGroupedCommandRetainsLiteralUrlScheme(): void
    {
        $filters = SearchStringHelper::parseSearchString('subject:(https://example.com OR other)');
        $this->assertSame('subject', $filters->root[0]->children[0]->command);
        $this->assertSame('https://example.com', $filters->root[0]->children[0]->string);
        $this->assertSame('subject', $filters->root[0]->children[1]->command);
        $this->assertSame('other', $filters->root[0]->children[1]->string);
    }

    public function testParenthesizedUrlRetainsSchemePortAndPath(): void
    {
        $result = SearchStringHelper::parseSearchString('(https://example.invalid:8443/path)');
        $literal = $result->root[0]->children[0] ?? $result->root[0];
        $this->assertSame('', $literal->command);
        $this->assertSame('https://example.invalid:8443/path', $literal->string);
    }

    public function testNegatedParenthesizedUrlRetainsNegation(): void
    {
        $result = SearchStringHelper::parseSearchString('(!https://example.invalid:8443/path)');
        $literal = $result->root[0]->children[0] ?? $result->root[0];
        $this->assertSame('', $literal->command);
        $this->assertSame('https://example.invalid:8443/path', $literal->string);
        $this->assertSame(1, $literal->not);
    }

    public function testExplicitCommandsOverrideInheritedScopeWithoutReparsingValueColons(): void
    {
        $terms = SearchStringHelper::parseSearchString('subject:(alpha OR !name:beta OR subject:alpha:beta OR https://example.invalid:8443/path)')->root[0]->children;
        $this->assertSame('subject', $terms[0]->command);
        $this->assertSame('name', $terms[1]->command);
        $this->assertSame('beta', $terms[1]->string);
        $this->assertSame(1, $terms[1]->not);
        $this->assertSame('subject', $terms[1]->inheritedCommand);
        $this->assertSame('subject', $terms[2]->command);
        $this->assertSame('alpha:beta', $terms[2]->string);
        $this->assertSame('subject', $terms[3]->command);
        $this->assertSame('https://example.invalid:8443/path', $terms[3]->string);
    }

    public function testValuelessPrefixesDoNotConsumeFollowingCommands(): void
    {
        foreach (['subject:(alpha OR clock: OR name:beta)', 'subject:(alpha OR clock: AND name:beta)', 'subject:(alpha OR clock: name:beta)'] as $query) {
            $terms = SearchStringHelper::parseSearchString($query)->root[0]->children;
            $this->assertTrue($terms[1]->missingValue ?? false, $query);
            $this->assertSame('clock', $terms[1]->command);
            $this->assertSame('name', $terms[2]->command);
            $this->assertSame('beta', $terms[2]->string);
        }
        $terms = SearchStringHelper::parseSearchString('subject:(alpha OR clock: name:beta)')->root[0]->children;
        $this->assertSame('or', $terms[2]->type);
        $terms = SearchStringHelper::parseSearchString('(email: OR name:beta)')->root[0]->children;
        $this->assertTrue($terms[0]->missingValue ?? false);
        $this->assertSame('name', $terms[1]->command);
    }

    public function testWhitespaceBeforeCommandValuePreservesLiteralUrls(): void
    {
        $terms = SearchStringHelper::parseSearchString('subject:(alpha OR subject: https://example.invalid:8443/path)')->root[0]->children;
        $this->assertSame('subject', $terms[1]->command);
        $this->assertSame('https://example.invalid:8443/path', $terms[1]->string);
        $this->assertFalse($terms[1]->missingValue ?? false);
        $terms = SearchStringHelper::parseSearchString('subject:(alpha OR clock: !name:beta)')->root[0]->children;
        $this->assertTrue($terms[1]->missingValue ?? false);
        $this->assertSame('name', $terms[2]->command);
        $this->assertSame(1, $terms[2]->not);
    }

    public function testParenthesizedColonLiteralsKeepPrefixModifiers(): void
    {
        foreach (['(+12:30)' => 0, '(!+12:30)' => 1, '(+!12:30)' => 1] as $query => $negated) {
            $root = SearchStringHelper::parseSearchString($query)->root[0];
            $term = $root->children[0] ?? $root;
            $this->assertSame('12', $term->command, $query);
            $this->assertSame('30', $term->string, $query);
            $this->assertSame(1, $term->strict, $query);
            $this->assertSame($negated, $term->not, $query);
        }
    }

    public function testExplicitCommandValuesDoNotReparseModifierCharacters(): void
    {
        foreach (['name:"+tag"', 'name:"!beta"'] as $query) {
            $term = SearchStringHelper::parseSearchString($query)->root[0];
            $this->assertSame('name', $term->command);
            $this->assertSame('name:"+tag"' === $query ? '+tag' : '!beta', $term->string);
            $this->assertSame(0, $term->not);
            $this->assertSame(0, $term->strict);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('singleScopedTermModifiers')]
    public function testSingleScopedGroupRetainsTermModifiers(string $query, string $value, int $not, int $strict): void
    {
        $term = SearchStringHelper::parseSearchString($query)->root[0];
        $this->assertSame('subject', $term->command);
        $this->assertSame($value, $term->string);
        $this->assertSame($not, $term->not);
        $this->assertSame($strict, $term->strict);
    }

    /** @return iterable<string, array{string, string, int, int}> */
    public static function singleScopedTermModifiers(): iterable
    {
        yield 'negated group term' => ['subject:(!beta)', 'beta', 1, 0];
        yield 'exact group term' => ['subject:(+beta)', 'beta', 0, 1];
        yield 'outer negation and inner exact' => ['subject:!(+beta)', 'beta', 1, 1];
        yield 'nested group negations cancel' => ['subject:!(!beta)', 'beta', 0, 0];
        yield 'prefix negation outside group' => ['!subject:(!beta)', 'beta', 0, 0];
        yield 'nested exact negations cancel' => ['subject:!(+!beta)', 'beta', 0, 1];
        yield 'quoted bang stays literal under outer negation' => ['subject:!"!beta"', '!beta', 1, 0];
        yield 'quoted literal' => ['subject:"!beta"', '!beta', 0, 0];
        yield 'unquoted command negation' => ['subject:!beta', 'beta', 1, 0];
        yield 'unquoted command exact' => ['subject:+beta', 'beta', 0, 1];
        yield 'empty prefix stays literal' => ['subject:(:!+30)', ':!+30', 0, 0];
        yield 'modifier at actual start only' => ['subject:(a!+foo)', 'a!+foo', 0, 0];
        yield 'later punctuation is literal' => ['subject:+some!name', 'some!name', 0, 1];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('literalOperatorValues')]
    public function testExplicitAndQuotedValuesKeepOperatorWords(string $query, string $command, string $value): void
    {
        $terms = array_values(array_filter(SearchStringHelper::parseSearchString($query)->root,
            static fn (\stdClass $term): bool => '' !== $term->string));
        $this->assertCount(1, $terms);
        $this->assertSame($command, $terms[0]->command);
        $this->assertSame($value, $terms[0]->string);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function literalOperatorValues(): iterable
    {
        yield 'explicit operator word' => ['subject:OR', 'subject', 'or'];
        yield 'quoted command value' => ['subject:"AND"', 'subject', 'and'];
        yield 'quoted global literal' => ['"OR"', '', 'OR'];
    }

    public function testAnOperatorWordValueDoesNotConsumeTheFollowingOperator(): void
    {
        $terms = SearchStringHelper::parseSearchString('subject:OR OR name:beta')->root;
        $this->assertCount(2, $terms);
        $this->assertSame('or', $terms[0]->string);
        $this->assertSame('or', $terms[1]->type);
        $this->assertSame('name', $terms[1]->command);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('quotedFinalSegmentGroups')]
    public function testQuotedFinalTermDoesNotCreateAnEmptyInheritedCommand(string $query): void
    {
        $terms = SearchStringHelper::parseSearchString($query)->root[0]->children;
        $this->assertCount(2, $terms);
        $this->assertSame('first-list', $terms[0]->string);
        $this->assertSame('second-list', $terms[1]->string);
        $this->assertSame('segment', $terms[1]->command);
        $this->assertSame('or', $terms[1]->type);
        $explicit = SearchStringHelper::parseSearchString('segment:first-list OR segment:')->root;
        $this->assertCount(2, $explicit);
        $this->assertTrue($explicit[1]->missingValue ?? false, 'An explicit valueless command must remain a false predicate');
    }

    /** @return iterable<string, array{string}> */
    public static function quotedFinalSegmentGroups(): iterable
    {
        yield 'quote closes at end' => ['segment:(first-list OR "second-list")'];
        yield 'space before parenthesis' => ['segment:(first-list OR "second-list" )'];
        yield 'trailing whitespace' => ['segment:(first-list OR "second-list") '];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('emptyQuotedCommandValues')]
    public function testEmptyQuotedCommandRemainsAnExplicitMissingValue(string $query): void
    {
        $terms = SearchStringHelper::parseSearchString($query)->root;
        $this->assertCount(1, $terms);
        $term = $terms[0]->children[0] ?? $terms[0];
        $this->assertSame('segment', $term->command);
        $this->assertTrue($term->missingValue ?? false);
    }

    /** @return iterable<string, array{string}> */
    public static function emptyQuotedCommandValues(): iterable
    {
        yield 'explicit empty quotes' => ['segment:""'];
        yield 'empty quoted scoped term' => ['segment:("")'];
        yield 'whitespace quoted value' => ['segment:" "'];
        yield 'empty negative group' => ['segment:!()'];
        yield 'whitespace negative group' => ['segment:!( )'];
        yield 'nested whitespace negative group' => ['segment:!(( ))'];
        yield 'nested empty negative group' => ['segment:!(())'];
        yield 'deep whitespace negative group' => ['segment:!((( )))'];
        yield 'explicit scoped missing value inside global NOT' => ['!(segment:!( ))'];
        yield 'several whitespace negative group' => ['segment:!(   )'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('modifierOnlyFinalTerms')]
    public function testModifierOnlyFinalCommandTermRemainsMissing(string $modifier): void
    {
        $terms = SearchStringHelper::parseSearchString('segment:(first-list AND '.$modifier.')')->root[0]->children;
        $this->assertCount(2, $terms);
        $this->assertSame('first-list', $terms[0]->string);
        $this->assertSame('segment', $terms[1]->command);
        $this->assertTrue($terms[1]->missingValue ?? false);
    }

    /** @return iterable<string, array{string}> */
    public static function modifierOnlyFinalTerms(): iterable
    {
        yield 'strict' => ['+'];
        yield 'negated' => ['!'];
        yield 'negated strict' => ['!+'];
        yield 'strict negated' => ['+!'];
    }

    public function testNestedNegationsInASingleGlobalGroupCancel(): void
    {
        $term = SearchStringHelper::parseSearchString('!(!beta)')->root[0];
        $this->assertSame('beta', $term->string);
        $this->assertSame(0, $term->not);
    }

    public function testNegativeGroup(): void
    {
        $result = SearchStringHelper::parseSearchString('email:!(test@example.%)');

        $this->assertArrayHasKey('email', $result->commands);
        $this->assertEquals('email', $result->root[0]->command);
        $this->assertEquals('test@example.%', $result->root[0]->string);
        $this->assertEquals(1, $result->root[0]->not);
    }

    public function testSingleParenthesizedCommandIsParsed(): void
    {
        $filters = SearchStringHelper::parseSearchString('segment:first (segment_source:manually_removed) OR email:outside@example.com');
        $this->assertSame('segment_source', $filters->root[1]->children[0]->command);
        $this->assertSame('manually_removed', $filters->root[1]->children[0]->string);
        $this->assertSame('or', $filters->root[2]->type);
    }

    public function testConsecutiveParsedGroupsKeepBothBranches(): void
    {
        $result = SearchStringHelper::parseSearchString('(segment:first segment_source:manually_removed) OR (segment:second segment_source:filter_added)');
        $this->assertCount(2, $result->root);
        $this->assertSame('and', $result->root[0]->type);
        $this->assertSame('or', $result->root[1]->type);
        $this->assertSame('first', $result->root[0]->children[0]->string);
        $this->assertSame('second', $result->root[1]->children[0]->string);
    }

    public function testParsedGroupDoesNotSwallowFollowingTerm(): void
    {
        $result = SearchStringHelper::parseSearchString('(email:one@mail.tld OR email:two@mail.tld) AND email:three@mail.tld');
        $this->assertCount(2, $result->root);
        $this->assertCount(2, $result->root[0]->children);
        $this->assertSame('and', $result->root[1]->type);
        $this->assertSame('email', $result->root[1]->command);
        $this->assertSame('three@mail.tld', $result->root[1]->string);
    }

    public function testCommandWithoutValueIsMarkedAsMissing(): void
    {
        $result = SearchStringHelper::parseSearchString('form:');

        $this->assertSame('form', $result->root[0]->command);
        $this->assertSame('', $result->root[0]->string);
        $this->assertTrue($result->root[0]->missingValue);
        $this->assertSame(SearchStringHelper::COMMAND_POSIT, $result->commands['form']);
    }

    /**
     * @param array<int, array{command: string, string: string, type: string}> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('multipleSpacesProvider')]
    public function testMultipleSpacesBetweenTerms(string $searchString, array $expected): void
    {
        $result = SearchStringHelper::parseSearchString($searchString);

        $actual = array_map(
            fn (\stdClass $filter): array => [
                'command' => $filter->command,
                'string'  => $filter->string,
                'type'    => $filter->type,
            ],
            array_values($result->root)
        );

        $this->assertSame($expected, $actual);
    }

    /**
     * @return iterable<string, array{string, array<int, array{command: string, string: string, type: string}>}>
     */
    public static function multipleSpacesProvider(): iterable
    {
        yield 'three spaces' => ['a   b', [
            ['command' => '', 'string' => 'a', 'type' => 'and'],
            ['command' => '', 'string' => 'b', 'type' => 'and'],
        ]];

        yield 'three spaces followed by another term' => ['a   b c', [
            ['command' => '', 'string' => 'a', 'type' => 'and'],
            ['command' => '', 'string' => 'b', 'type' => 'and'],
            ['command' => '', 'string' => 'c', 'type' => 'and'],
        ]];

        yield 'six spaces' => ['a      b', [
            ['command' => '', 'string' => 'a', 'type' => 'and'],
            ['command' => '', 'string' => 'b', 'type' => 'and'],
        ]];

        yield 'OR followed by multiple spaces' => ['a OR   b', [
            ['command' => '', 'string' => 'a', 'type' => 'and'],
            ['command' => '', 'string' => 'b', 'type' => 'or'],
        ]];

        yield 'command followed by multiple spaces' => ['email:   b', [
            ['command' => 'email', 'string' => 'b', 'type' => 'and'],
        ]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('groupsAndQuotesProvider')]
    public function testGroupsAndQuotes(string $searchString, string $expectedTerms): void
    {
        $this->assertSame($expectedTerms, $this->describeTerms(SearchStringHelper::parseSearchString($searchString)->root));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function groupsAndQuotesProvider(): iterable
    {
        yield 'parenthesis right after a word' => ['Acme(Spain)', 'and Acme(Spain)'];
        yield 'parenthesis right after the value of a command' => ['company:Acme(Spain)', 'and company:acme(spain)'];
        yield 'parenthesis right after a word of a group' => ['(Acme(Spain) OR b)', 'and (and Acme(Spain), or b)'];
        yield 'parenthesis right after a plus' => ['+(a)', 'and +(a)'];
        yield 'parenthesis that is never closed after a word' => ['Acme(Spain', 'and Acme(Spain'];
        yield 'word before a group' => ['Acme (Spain)', 'and Acme, and Spain'];
        yield 'two spaces before a group' => ['maria  (a OR b)', 'and maria, and (and a, or b)'];
        yield 'two spaces before a negated group' => ['a  !(b c)', 'and a, and !(and b, and c)'];
        yield 'group negated twice' => ['!!(a b)', 'and !(and !(and a, and b))'];
        yield 'quote right after a word' => ['a"b c"', 'and a"b c"'];
        yield 'quote before a group' => ['"Maria Lopez" (a OR b)', 'and Maria Lopez, and (and a, or b)'];
        yield 'quote before a quote' => ['"Maria" "Lopez"', 'and Maria, and Lopez'];
        yield 'space between a command and its group' => ['email: (a OR b)', 'and email:(and email:a, or email:b)'];
        yield 'space between a command and its value in parentheses' => ['email: (a)', 'and email:a'];
        yield 'space between a command and its quote' => ['email: "a b"', 'and email:a b'];
    }

    public function testGroupAfterAnotherGroup(): void
    {
        $terms = SearchStringHelper::parseSearchString('(a OR b) (c OR d)')->root;

        $this->assertSame('and (and c, or d)', $this->describeTerms([end($terms)]));
    }

    /**
     * @param \stdClass[] $terms
     */
    private function describeTerms(array $terms): string
    {
        $descriptions = [];
        foreach ($terms as $term) {
            $text = isset($term->children) ? '('.$this->describeTerms($term->children).')' : $term->string;
            if ('' === $text) {
                continue;
            }

            $descriptions[] = $term->type.' '.($term->not ? '!' : '').($term->strict ? '+' : '').($term->command ? $term->command.':' : '').$text;
        }

        return implode(', ', $descriptions);
    }
}
