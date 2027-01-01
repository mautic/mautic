<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Helper;

use Mautic\EmailBundle\Helper\ForwardTokenHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ForwardTokenHelperTest extends TestCase
{
    private const string VIEW = '<a href="{webview_url}">View in browser</a>';

    private const string CONTACT = '<a href="#">Contact</a>';

    private const string UNSUBSCRIBE = '<a style="color: #bbb" href="{unsubscribe_url}" target="_blank">Unsubscribe</a>';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function recipientLinkProvider(): iterable
    {
        yield 'between two links' => [self::VIEW.' | '.self::UNSUBSCRIBE.' | '.self::CONTACT, self::VIEW.' | '.self::CONTACT];
        yield 'last link' => [self::VIEW.' | '.self::UNSUBSCRIBE, self::VIEW];
        yield 'first link' => [self::UNSUBSCRIBE.' | '.self::CONTACT, self::CONTACT];
        yield 'only link' => ['<p>'.self::UNSUBSCRIBE.'</p>', '<p></p>'];
        yield 'separator in a span with non-breaking spaces' => [
            self::CONTACT."\n".'<span style="color:#ddd">&nbsp;|&nbsp;</span>'."\n".self::UNSUBSCRIBE.'</div>',
            self::CONTACT.'</div>',
        ];
        yield 'no separator, text before and after stays' => ['Before '.self::UNSUBSCRIBE.' after', 'Before  after'];
        yield 'single quotes and spaces in the attribute' => ["<a href = ' {dnc_url} '>No contact</a>", ''];
        yield 'no quotes around the address' => [self::VIEW.' | <a href={unsubscribe_url}>Unsubscribe</a> | '.self::CONTACT, self::VIEW.' | '.self::CONTACT];
        yield 'no quotes, more attributes and spaces' => ['<a class=link href = {dnc_url} target=_blank>No contact</a>'.self::VIEW, self::VIEW];
        yield 'no quotes, upper case and a line break after the address' => ["<A HREF={UNSUBSCRIBE_URL}\n\tclass=link>Unsubscribe</A>".self::VIEW, self::VIEW];
        yield 'no quotes and a slash that HTML reads as part of the address stays' => [
            '<a href={unsubscribe_url}/>Elsewhere</a>',
            '<a href={unsubscribe_url}/>Elsewhere</a>',
        ];
        yield 'no quotes around an address that only starts with the token stays' => [
            '<a href={unsubscribe_url}/more>Elsewhere</a>',
            '<a href={unsubscribe_url}/more>Elsewhere</a>',
        ];
        yield 'resubscribe link' => ['<a href="{resubscribe_url}">Back <b>in</b></a>'.self::VIEW, self::VIEW];
        yield 'two recipient links in a row' => [
            self::VIEW.' | '.self::UNSUBSCRIBE.' | <a href="{dnc_url}">No contact</a> | '.self::CONTACT,
            self::VIEW.' | '.self::CONTACT,
        ];
        yield 'a bar that is not next to the link stays' => ['A | B '.self::UNSUBSCRIBE, 'A | B '];
        yield 'a recipient link that is never closed stays, the links after it too' => [
            '<a href="{unsubscribe_url}">Unsubscribe '.self::VIEW.' | '.self::CONTACT,
            '<a href="{unsubscribe_url}">Unsubscribe '.self::VIEW.' | '.self::CONTACT,
        ];
        yield 'a recipient link after one that is never closed is still left out' => [
            '<a href="{dnc_url}">No contact '.self::UNSUBSCRIBE.self::CONTACT,
            '<a href="{dnc_url}">No contact '.self::CONTACT,
        ];
        yield 'a recipient link around a long text' => [
            self::VIEW.' | <a href="{unsubscribe_url}"><img src="data:image/png;base64,'.str_repeat('A', 60000).'"></a>',
            self::VIEW,
        ];
        yield 'other links stay' => [self::VIEW.' | '.self::CONTACT, self::VIEW.' | '.self::CONTACT];
        yield 'the token outside a link stays for the token replacement' => ['{unsubscribe_url}', '{unsubscribe_url}'];
    }

    #[DataProvider('recipientLinkProvider')]
    public function testRecipientLinksAreLeftOutWithOneSeparator(string $content, string $expected): void
    {
        $this->assertSame($expected, ForwardTokenHelper::removeRecipientLinks($content));
    }

    /**
     * @return iterable<string, array{array<mixed>, bool}>
     */
    public static function slotProvider(): iterable
    {
        $name = 'Dynamic Content 1';

        yield 'default content' => [[['tokenName' => $name, 'content' => '{forward_text}', 'filters' => []]], true];
        yield 'content of a variant' => [[['tokenName' => $name, 'content' => 'Hello', 'filters' => [['content' => '{forward_url}', 'filters' => []]]]], true];
        yield 'default slot without variant content' => [[['tokenName' => $name, 'content' => '{forward_text}', 'filters' => [['content' => null, 'filters' => []]]]], true];
        yield 'no forward token' => [[['tokenName' => $name, 'content' => 'Hello', 'filters' => []]], false];
        yield 'another slot' => [[['tokenName' => 'Dynamic Content 2', 'content' => '{forward_text}', 'filters' => []]], false];
        yield 'slot that is a text' => [['{forward_text}'], false];
        yield 'content that is a list' => [[['tokenName' => $name, 'content' => ['{forward_text}'], 'filters' => []]], false];
        yield 'content that is a number' => [[['tokenName' => $name, 'content' => 1, 'filters' => []]], false];
        yield 'variants that are a text' => [[['tokenName' => $name, 'content' => 'Hello', 'filters' => '{forward_text}']], false];
        yield 'variant content that is a list' => [[['tokenName' => $name, 'content' => 'Hello', 'filters' => [['content' => ['{forward_text}']]]]], false];
        yield 'name that is a list' => [[['tokenName' => [$name], 'content' => '{forward_text}', 'filters' => []]], false];
        yield 'no name' => [[['content' => '{forward_text}', 'filters' => []]], false];
    }

    /**
     * @param array<mixed> $slots
     */
    #[DataProvider('slotProvider')]
    public function testSlotOffersTheCopyOnlyWhenItIsUsedAndWellFormed(array $slots, bool $expected): void
    {
        $this->assertSame($expected, ForwardTokenHelper::isOfferedInSlots($slots, '<p>{dynamiccontent="Dynamic Content 1"}</p>', null));
    }

    public function testContentThatCannotBeSearchedIsReturnedAsItIs(): void
    {
        $content = '<a href="{unsubscribe_url}">'.str_repeat('<b>x</b>', 5000).'</a>';
        $this->assertSame('', ForwardTokenHelper::removeRecipientLinks($content));

        $limit = (string) ini_get('pcre.backtrack_limit');
        $jit   = (string) ini_get('pcre.jit');
        ini_set('pcre.backtrack_limit', '100');
        ini_set('pcre.jit', '0');

        try {
            // The tokens of these links are emptied for the copy anyway, so the page is shown instead of a blank one
            $this->assertSame($content, ForwardTokenHelper::removeRecipientLinks($content));
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }
    }
}
