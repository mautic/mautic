<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use Mautic\CoreBundle\Helper\UrlHelper;
use PHPUnit\Framework\Attributes\DataProvider;

final class UrlHelperTest extends \PHPUnit\Framework\TestCase
{
    public function testAppendQueryToUrl(): void
    {
        $appendQueryString = 'utm_source=mautic.org';

        $urls = [
            'https://mautic.org'               => 'https://mautic.org?'.$appendQueryString,
            'https://mautic.org?'              => 'https://mautic.org?'.$appendQueryString,
            'https://mautic.org?0'             => 'https://mautic.org?0&'.$appendQueryString,
            'https://mautic.org?test=1'        => 'https://mautic.org?test=1&'.$appendQueryString,
            'https://mautic.org?test=1&'       => 'https://mautic.org?test=1&'.$appendQueryString,
            'https://mautic.org?test=1#anchor' => 'https://mautic.org?test=1&'.$appendQueryString.'#anchor',
            'https://mautic.org?#anchor'       => 'https://mautic.org?'.$appendQueryString.'#anchor',
            'https://mautic.org#anchor'        => 'https://mautic.org?'.$appendQueryString.'#anchor',
            'https://mautic.org?label=what?'   => 'https://mautic.org?label=what?&'.$appendQueryString,
            'https://mautic.org?label=what??'  => 'https://mautic.org?label=what??&'.$appendQueryString,
            'https://mautic.org?test=1&&b=2'   => 'https://mautic.org?test=1&&b=2&'.$appendQueryString,
        ];
        foreach ($urls as $url=>$expectedUrl) {
            $this->assertSame(UrlHelper::appendQueryToUrl($url, $appendQueryString), $expectedUrl);
        }
    }

    public function testSanitizeAbsoluteUrlDoesNotModifyCorrectFullUrl(): void
    {
        $this->assertEquals(
            'http://username:password@hostname:9090/path?arg=value#anchor',
            UrlHelper::sanitizeAbsoluteUrl('http://username:password@hostname:9090/path?arg=value#anchor')
        );
    }

    public function testSanitizeAbsoluteUrlSetHttpIfSchemeIsMissing(): void
    {
        $this->assertEquals(
            'http://username:password@hostname:9090/path?arg=value#anchor',
            UrlHelper::sanitizeAbsoluteUrl('username:password@hostname:9090/path?arg=value#anchor')
        );
    }

    public function testSanitizeAbsoluteUrlSetHttpIfSchemeIsRelative(): void
    {
        $this->assertEquals(
            '//username:password@hostname:9090/path?arg=value#anchor',
            UrlHelper::sanitizeAbsoluteUrl('//username:password@hostname:9090/path?arg=value#anchor')
        );
    }

    public function testSanitizeAbsoluteUrlDoNotSetHttpIfSchemeIsRelative(): void
    {
        $this->assertEquals(
            '//username:password@hostname:9090/path?arg=value#anchor',
            UrlHelper::sanitizeAbsoluteUrl('//username:password@hostname:9090/path?arg=value#anchor')
        );
    }

    public function testSanitizeAbsoluteUrlWithHttps(): void
    {
        $this->assertEquals(
            'https://username:password@hostname:9090/path?arg=value#anchor',
            UrlHelper::sanitizeAbsoluteUrl('https://username:password@hostname:9090/path?arg=value#anchor')
        );
    }

    public function testSanitizeAbsoluteUrlWithHttp(): void
    {
        $this->assertEquals(
            'http://username:password@hostname:9090/path?arg=value#anchor',
            UrlHelper::sanitizeAbsoluteUrl('http://username:password@hostname:9090/path?arg=value#anchor')
        );
    }

    public function testSanitizeAbsoluteUrlWithFtp(): void
    {
        $this->assertEquals(
            'ftp://username:password@hostname:9090/path?arg=value#anchor',
            UrlHelper::sanitizeAbsoluteUrl('ftp://username:password@hostname:9090/path?arg=value#anchor')
        );
    }

    public function testSanitizeAbsoluteUrlSanitizeQuery(): void
    {
        $this->assertEquals(
            'http://username:password@hostname:9090/path?ar%20g1=value&arg2=some%20email%40address.com#anchor',
            UrlHelper::sanitizeAbsoluteUrl(
                'http://username:password@hostname:9090/path?ar g1=value&arg2=some+email@address.com#anchor'
            )
        );

        $this->assertEquals(
            'http://username:password@hostname:9090/path?a',
            UrlHelper::sanitizeAbsoluteUrl(
                'http://username:password@hostname:9090/path?a'
            )
        );
    }

    public function testSanitizeAbsoluteUrlSanitizePathWhitespace(): void
    {
        $this->assertEquals(
            'http://username:password@hostname:9090/some%20path%20with%20whitespace',
            UrlHelper::sanitizeAbsoluteUrl('http://username:password@hostname:9090/some path with whitespace')
        );
    }

    #[DataProvider('provideUrlsForSanitizeQueryParameters')]
    public function testSanitizeQueryParameters(string $url, string $expected): void
    {
        $this->assertSame($expected, UrlHelper::sanitizeAbsoluteUrl($url));
    }

    public static function provideUrlsForSanitizeQueryParameters(): \Generator
    {
        yield 'With array list parameter' => [
            'https://some.test.url/asset/1:examplefilejpg?par[]=one&par[]=two&ct=parameter',
            'https://some.test.url/asset/1:examplefilejpg?par%5B%5D=one&par%5B%5D=two&ct=parameter',
        ];

        yield 'With array hash parameter' => [
            'https://some.test.url/asset/1:examplefilejpg?par[a]=one&par[b]=two&ct=parameter',
            'https://some.test.url/asset/1:examplefilejpg?par%5Ba%5D=one&par%5Bb%5D=two&ct=parameter',
        ];

        yield 'With duplicated parameter' => [
            'https://some.test.url/asset/1:examplefilejpg?ct=parameter&ct=dummy_click_through',
            'https://some.test.url/asset/1:examplefilejpg?ct=dummy_click_through',
        ];
    }

    public function testGetUrlsFromPlaintextWithHttp(): void
    {
        $this->assertSame(
            ['http://mautic.org'],
            UrlHelper::getUrlsFromPlaintext('Hello there, http://mautic.org!')
        );
    }

    public function testGetUrlsFromPlaintextSkipDefaultTokenValues(): void
    {
        $this->assertSame(
            // 1 is skipped because it's set as the token default
            [0 => 'https://find.this', 2 => '{contactfield=website|http://skip.this}'],
            UrlHelper::getUrlsFromPlaintext(
                'Find this url: https://find.this, but allow this token because we know its a url: {contactfield=website|http://skip.this}! '
            )
        );
    }

    public function testGetUrlsFromPlaintextWith2Urls(): void
    {
        $this->assertSame(
            ['http://mautic.org', 'http://mucktick.org'],
            UrlHelper::getUrlsFromPlaintext(
                'Hello there, http://mautic.org is the correct URL. Not http://mucktick.org.'
            )
        );
    }

    public function testGetUrlsFromPlaintextWithSymbols(): void
    {
        $this->assertSame(
            [
                'https://example.org/with/square/brackets',
                'https://example.org/square/brackets/with/slash/and/comma/',
                'https://example.org/with/parentheses',
                'https://example.org/with/braces',
                'https://example.org/with/greater-than-symbol',
                'https://example.org/with/comma',
                'https://example.org/with/dot',
                'https://example.org/with/colon',
                'https://example.org/with/semi-colon',
                'https://example.org/with/simple-quotes',
                'https://example.org/with/double-quotes',
                'https://example.org/with/exclamation',
                'https://example.org/with/quotation',
                'https://example.org/with/query?utm_campaign=hello',
                'https://example.org/with/tokenized-query?foo={contactfield=bar}&bar=foo',
                'https://example.org/with/just-tokenized-query?foo={contactfield=bar}',
                'https://example.org/with/query?utm_campaign=_hello#_underscore-test',
            ],
            UrlHelper::getUrlsFromPlaintext(
                <<<STRING
This text contains URL with the square brackets [https://example.org/with/square/brackets]
also the square brackets with a slash and a comma [https://example.org/square/brackets/with/slash/and/comma/],
or parentheses (https://example.org/with/parentheses),
or braces {https://example.org/with/braces}
or greater than symbol <https://example.org/with/greater-than-symbol>
even with just a comma: https://example.org/with/comma,
or with a dot: https://example.org/with/dot.
https://example.org/with/colon: It is cool!
This website https://example.org/with/semi-colon; Very awesome!
A single example 'https://example.org/with/simple-quotes'
A double example "https://example.org/with/double-quotes"
Thanks for this https://example.org/with/exclamation!
Someone said “https://example.org/with/quotation”
Checkout my UTM tags https://example.org/with/query?utm_campaign=hello.
Hey what about https://example.org/with/tokenized-query?foo={contactfield=bar}&bar=foo.
What happens with this https://example.org/with/just-tokenized-query?foo={contactfield=bar}?
Underscore test https://example.org/with/query?utm_campaign=_hello#_underscore-test
STRING
            )
        );
    }

    public function testUrlValid(): void
    {
        $this->assertTrue(UrlHelper::isValidUrl('https://domain.tld/e'));
        $this->assertTrue(UrlHelper::isValidUrl('https://domain.tld/é'));
        $this->assertFalse(UrlHelper::isValidUrl('notvalidurl'));
        $this->assertFalse(UrlHelper::isValidUrl('notvalidurlé'));
    }

    #[DataProvider('dataDecodeAmpersands')]
    public function testDecodeAmpersands(string $value, string $expected): void
    {
        $this->assertSame($expected, UrlHelper::decodeAmpersands($value));
    }

    /**
     * @return iterable<array<string>>
     */
    public static function dataDecodeAmpersands(): iterable
    {
        yield 'With html encoded ampersands' => ['https://example.org/?utm_source=mautic&amp;utm_medium=phpunit&amp;utm_campaign=tests', 'https://example.org/?utm_source=mautic&utm_medium=phpunit&utm_campaign=tests'];
        yield 'With decimal encoded ampersands' => ['https://example.org/?utm_source=mautic&#38;utm_medium=phpunit&#38;utm_campaign=tests', 'https://example.org/?utm_source=mautic&utm_medium=phpunit&utm_campaign=tests'];
        yield 'With hex encoded ampersands' => ['https://example.org/?utm_source=mautic&#x26;utm_medium=phpunit&#x26;utm_campaign=tests', 'https://example.org/?utm_source=mautic&utm_medium=phpunit&utm_campaign=tests'];
        yield 'With mixed encoded ampersands' => ['https://example.org/?utm_source=mautic&amp;utm_medium=phpunit&#38;utm_campaign=tests', 'https://example.org/?utm_source=mautic&utm_medium=phpunit&utm_campaign=tests'];
        yield 'With double encoded ampersands' => ['https://example.org/?utm_source=mautic&#38;amp;utm_medium=phpunit&#38;amp;utm_campaign=tests', 'https://example.org/?utm_source=mautic&utm_medium=phpunit&utm_campaign=tests'];
        yield 'With other encoded characters' => ['https://example.org/?utm_source=mautic&utm_medium=phpunit&utm_campaign=&#60;tests&#62;', 'https://example.org/?utm_source=mautic&utm_medium=phpunit&utm_campaign=&#60;tests&#62;'];
        yield 'Without encoded ampersands' => ['https://example.org/?utm_source=mautic&utm_medium=phpunit&utm_campaign=tests', 'https://example.org/?utm_source=mautic&utm_medium=phpunit&utm_campaign=tests'];
    }
}
