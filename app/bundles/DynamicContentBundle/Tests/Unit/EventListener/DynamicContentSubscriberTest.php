<?php

declare(strict_types=1);

namespace Mautic\DynamicContentBundle\Tests\Unit\EventListener;

use Mautic\AssetBundle\Helper\TokenHelper as AssetTokenHelper;
use Mautic\CoreBundle\Event\TokenReplacementEvent;
use Mautic\CoreBundle\Model\AuditLogModel;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\DynamicContentBundle\Entity\DynamicContent;
use Mautic\DynamicContentBundle\EventListener\DynamicContentSubscriber;
use Mautic\DynamicContentBundle\Helper\DynamicContentHelper;
use Mautic\DynamicContentBundle\Model\DynamicContentModel;
use Mautic\FormBundle\Helper\TokenHelper as FormTokenHelper;
use Mautic\LeadBundle\Entity\CompanyLeadRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\PageBundle\Event\PageDisplayEvent;
use Mautic\PageBundle\Helper\TokenHelper as PageTokenHelper;
use Mautic\PageBundle\Model\TrackableModel;
use MauticPlugin\MauticFocusBundle\Helper\TokenHelper as FocusTokenHelper;
use PHPUnit\Framework\MockObject\MockObject;

final class DynamicContentSubscriberTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var MockObject&TrackableModel
     */
    private MockObject $trackableModel;

    /**
     * @var MockObject&PageTokenHelper
     */
    private MockObject $pageTokenHelper;

    /**
     * @var MockObject&AssetTokenHelper
     */
    private MockObject $assetTokenHelper;

    /**
     * @var MockObject&FormTokenHelper
     */
    private MockObject $formTokenHelper;

    /**
     * @var MockObject&FocusTokenHelper
     */
    private MockObject $focusTokenHelper;

    /**
     * @var MockObject&DynamicContentHelper
     */
    private MockObject $dynamicContentHelper;

    /**
     * @var MockObject&DynamicContentModel
     */
    private MockObject $dynamicContentModel;

    /**
     * @var MockObject&CorePermissions
     */
    private MockObject $security;

    /**
     * @var MockObject&ContactTracker
     */
    private MockObject $contactTracker;

    /**
     * @var MockObject&CompanyLeadRepository
     */
    private MockObject $companyLeadRepositoryMock;

    private DynamicContentSubscriber $subscriber;

    /**
     * @var MockObject&CompanyModel
     */
    private MockObject $companyModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->trackableModel            = $this->createMock(TrackableModel::class);
        $this->pageTokenHelper           = $this->createMock(PageTokenHelper::class);
        $this->assetTokenHelper          = $this->createMock(AssetTokenHelper::class);
        $this->formTokenHelper           = $this->createMock(FormTokenHelper::class);
        $this->focusTokenHelper          = $this->createMock(FocusTokenHelper::class);
        $this->contactTracker            = $this->createMock(ContactTracker::class);
        $this->dynamicContentHelper      = $this->createMock(DynamicContentHelper::class);
        $this->dynamicContentModel       = $this->createMock(DynamicContentModel::class);
        $this->security                  = $this->createMock(CorePermissions::class);
        $this->contactTracker            = $this->createMock(ContactTracker::class);
        $this->companyModel              = $this->createMock(CompanyModel::class);
        $this->companyLeadRepositoryMock = $this->createMock(CompanyLeadRepository::class);
        $this->subscriber                = new DynamicContentSubscriber(
            $this->trackableModel,
            $this->pageTokenHelper,
            $this->assetTokenHelper,
            $this->formTokenHelper,
            $this->focusTokenHelper,
            $this->createStub(AuditLogModel::class),
            $this->dynamicContentHelper,
            $this->dynamicContentModel,
            $this->security,
            $this->contactTracker,
            $this->companyModel
        );
    }

    /**
     * This test is ensuring this error won't happen again:.
     *
     * DOMDocumentFragment::appendXML(): Entity: line 1: parser error : xmlParseEntityRef: no name
     *
     * It happens when there is an ampersand in the DWC content.
     */
    public function testDecodeTokensWithAmpersandDataAttribute(): void
    {
        $content = <<< HTML
<!DOCTYPE html>
<html>
    <head></head>
    <body>
        <h2>Hello there!</h2>
        <div data-slot="dwc" data-param-slot-name="test-token"></div>
    </body>
</html>

HTML;

        $expected = <<< HTML
<!DOCTYPE html>
<html>
    <head></head>
    <body>
        <h2>Hello there!</h2>
        <a href="https://john.doe&amp;son">Link</a>
    </body>
</html>

HTML;
        $dwcContent = '<a href="https://john.doe&son">Link</a>';
        $event      = $this->createMock(PageDisplayEvent::class);
        $contact    = new Lead();

        $event->expects($this->once())
            ->method('getContent')
            ->willReturn($content);

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $this->contactTracker->expects($this->once())
            ->method('getContact')
            ->willReturn($contact);

        $this->dynamicContentHelper->expects($this->never())
            ->method('convertLeadToArray');

        $this->dynamicContentHelper->expects($this->never())
            ->method('findDwcTokens');

        $this->dynamicContentHelper->expects($this->once())
            ->method('getDynamicContentForLead')
            ->with('test-token', $contact)
            ->willReturn($dwcContent);

        $event->expects($this->once())
            ->method('setContent')
            ->with($expected);

        $this->subscriber->decodeTokens($event);
    }

    /**
     * This test is ensuring this error won't happen again:.
     *
     * DOMDocumentFragment::appendXML(): Entity: line 1: parser error : xmlParseEntityRef: no name
     *
     * It happens when there is an ampersand in the DWC content.
     */
    public function testDecodeTokensWithAmpersandInlineDwc(): void
    {
        $content = <<< HTML
<!DOCTYPE html>
<html>
    <head></head>
    <body>
        <h2>Hello there!</h2>
        {dwc=test-token}
    </body>
</html>

HTML;

        $expected = <<< HTML
<!DOCTYPE html>
<html>
    <head></head>
    <body>
        <h2>Hello there!</h2>
        <a href="https://john.doe&son">Link</a>
    </body>
</html>

HTML;
        $dwcContent = '<a href="https://john.doe&son">Link</a>';
        $event      = $this->createMock(PageDisplayEvent::class);
        $contact    = new Lead();

        $event->expects($this->once())
            ->method('getContent')
            ->willReturn($content);

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $this->contactTracker->expects($this->once())
            ->method('getContact')
            ->willReturn($contact);

        $this->dynamicContentHelper->expects($this->never())
            ->method('convertLeadToArray');

        $this->dynamicContentHelper->expects($this->once())
            ->method('findDwcTokens')
            ->with('{dwc=test-token}', $contact)
            ->willReturn([
                '{dwc=test-token}'  => [
                    'content' => $dwcContent,
                    'filters' => [
                        [
                            'field'    => 'email',
                            'operator' => '!empty',
                            'filter'   => '',
                            'type'     => 'email',
                        ],
                    ],
                ],
            ]);

        $this->dynamicContentHelper->expects($this->never())
            ->method('getDynamicContentForLead');

        $event->expects($this->once())
            ->method('setContent')
            ->with($expected);

        $this->subscriber->decodeTokens($event);
    }

    public function testDecodeTokensWithDwcTokenInHrefAttribute(): void
    {
        $content = <<< HTML
<!DOCTYPE html>
<html>
    <head></head>
    <body>
        <h2>Hello there!</h2>
        <a href="{dwc=link-token}">Click here</a>
        {dwc=link-token}
    </body>
</html>

HTML;

        $expected = <<< HTML
<!DOCTYPE html>
<html>
    <head></head>
    <body>
        <h2>Hello there!</h2>
        <a href="https://example.com/path">Click here</a>
        <p>https://example.com/path</p>
    </body>
</html>

HTML;
        $dwcContent = '<p>https://example.com/path</p>';
        $event      = $this->createMock(PageDisplayEvent::class);
        $contact    = new Lead();

        $event->expects($this->once())
            ->method('getContent')
            ->willReturn($content);

        $event->method('getLead')
            ->willReturn(null);

        $this->security->expects($this->once())
            ->method('isAnonymous')
            ->willReturn(true);

        $this->contactTracker->expects($this->once())
            ->method('getContact')
            ->willReturn($contact);

        $this->dynamicContentHelper->expects($this->once())
            ->method('findDwcTokens')
            ->with('{dwc=link-token}', $contact)
            ->willReturn([
                '{dwc=link-token}' => [
                    'content' => $dwcContent,
                    'filters' => [],
                ],
            ]);

        $this->dynamicContentHelper->expects($this->never())
            ->method('getDynamicContentForLead');

        $event->expects($this->once())
            ->method('setContent')
            ->with($expected);

        $this->subscriber->decodeTokens($event);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hrefTokenFormatProvider(): iterable
    {
        yield 'url-encoded token' => ['%7Bdwc=link-token%7D', 'https://example.com/path'];
        yield 'plain token' => ['{dwc=link-token}', 'https://example.com/path'];
        yield 'url-encoded token inside url' => ['https://example.com/?a=%7Bdwc=link-token%7D&b=1', 'https://example.com/?a=https://example.com/path&b=1'];
        yield 'plain token inside url' => ['https://example.com/?a={dwc=link-token}&b=1', 'https://example.com/?a=https://example.com/path&b=1'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hrefTokenFormatProvider')]
    public function testDecodeTokensReplacesHrefTokenInAnyEncoding(string $href, string $expectedHref): void
    {
        $content = '<html><body><a href="'.$href.'">Click here</a></body></html>';
        $contact = new Lead();
        $event   = $this->createMock(PageDisplayEvent::class);

        $event->method('getLead')->willReturn($contact);
        $event->method('getContent')->willReturn($content);

        $this->dynamicContentHelper->method('findDwcTokens')
            ->willReturn([
                '{dwc=link-token}' => [
                    'content' => '<p>https://example.com/path</p>',
                    'filters' => [],
                ],
            ]);

        $event->expects($this->once())
            ->method('setContent')
            ->willReturnCallback(function (string $output) use ($expectedHref): void {
                $dom = new \DOMDocument();
                $dom->loadHTML($output, LIBXML_NOERROR | LIBXML_NOWARNING);
                $link = $dom->getElementsByTagName('a')->item(0);

                $this->assertInstanceOf(\DOMElement::class, $link);
                $this->assertSame($expectedHref, $link->getAttribute('href'));
            });

        $this->subscriber->decodeTokens($event);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('srcActionTokenProvider')]
    public function testDecodeTokensReplacesSrcAndActionTokens(string $html, string $tag, string $attribute): void
    {
        $contact = new Lead();
        $event   = $this->createMock(PageDisplayEvent::class);

        $event->method('getLead')->willReturn($contact);
        $event->method('getContent')->willReturn($html);

        $this->dynamicContentHelper->method('findDwcTokens')
            ->willReturn([
                '{dwc=link-token}' => [
                    'content' => '<p>https://example.com/path</p>',
                    'filters' => [],
                ],
            ]);

        $event->expects($this->once())
            ->method('setContent')
            ->willReturnCallback(function (string $output) use ($tag, $attribute): void {
                $dom = new \DOMDocument();
                $dom->loadHTML($output, LIBXML_NOERROR | LIBXML_NOWARNING);
                $element = $dom->getElementsByTagName($tag)->item(0);

                $this->assertInstanceOf(\DOMElement::class, $element);
                $this->assertSame('https://example.com/path', $element->getAttribute($attribute));
            });

        $this->subscriber->decodeTokens($event);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function srcActionTokenProvider(): iterable
    {
        yield 'plain src' => ['<html><body><img src="{dwc=link-token}"></body></html>', 'img', 'src'];
        yield 'encoded src' => ['<html><body><img src="%7Bdwc=link-token%7D"></body></html>', 'img', 'src'];
        yield 'plain action' => ['<html><body><form action="{dwc=link-token}"></form></body></html>', 'form', 'action'];
        yield 'encoded action' => ['<html><body><form action="%7Bdwc=link-token%7D"></form></body></html>', 'form', 'action'];
    }

    public function testDecodeTokensEscapesHrefAttributeContent(): void
    {
        $content    = '<html><body><a href="{dwc=link-token}">Click here</a>{dwc=link-token}</body></html>';
        $dwcContent = '<p>https://example.com/?q=" onmouseover="alert(1)&raw=1&amp;encoded=2&quot;quoted</p>';
        $contact    = new Lead();
        $event      = $this->createMock(PageDisplayEvent::class);

        $event->method('getLead')->willReturn($contact);
        $event->method('getContent')->willReturn($content);

        $this->dynamicContentHelper->expects($this->once())
            ->method('findDwcTokens')
            ->with('{dwc=link-token}', $contact)
            ->willReturn([
                '{dwc=link-token}' => [
                    'content' => $dwcContent,
                    'filters' => [],
                ],
            ]);

        $event->expects($this->once())
            ->method('setContent')
            ->willReturnCallback(function (string $output) use ($dwcContent): void {
                $dom = new \DOMDocument();
                $dom->loadHTML($output, LIBXML_NOERROR | LIBXML_NOWARNING);
                $link = $dom->getElementsByTagName('a')->item(0);

                $this->assertInstanceOf(\DOMElement::class, $link);
                $this->assertSame(1, $link->attributes->length);
                $this->assertFalse($link->hasAttribute('onmouseover'));
                $this->assertSame('https://example.com/?q=" onmouseover="alert(1)&raw=1&encoded=2"quoted', $link->getAttribute('href'));
                $this->assertStringContainsString('href="https://example.com/?q=&quot; onmouseover=&quot;alert(1)&amp;raw=1&amp;encoded=2&quot;quoted"', $output);
                $this->assertStringContainsString($dwcContent, $output);
            });

        $this->subscriber->decodeTokens($event);
    }

    public function testDecodeTokensDoesNotExpandNestedTokensInsideHrefAttributes(): void
    {
        $content = '<html><body><a href="{dwc=outer}">{dwc=inner}</a></body></html>';
        $contact = new Lead();
        $event   = $this->createMock(PageDisplayEvent::class);

        $event->method('getLead')->willReturn($contact);
        $event->method('getContent')->willReturn($content);

        $this->dynamicContentHelper->expects($this->once())
            ->method('findDwcTokens')
            ->with('{dwc=outer} {dwc=inner}', $contact)
            ->willReturn([
                '{dwc=outer}' => [
                    'content' => '<p>{dwc=inner}</p>',
                    'filters'  => [],
                ],
                '{dwc=inner}' => [
                    'content' => '<img src=x onerror=alert(1)>',
                    'filters'  => [],
                ],
            ]);

        $event->expects($this->once())
            ->method('setContent')
            ->willReturnCallback(function (string $output): void {
                $dom = new \DOMDocument();
                $dom->loadHTML($output, LIBXML_NOERROR | LIBXML_NOWARNING);
                $link = $dom->getElementsByTagName('a')->item(0);

                $this->assertInstanceOf(\DOMElement::class, $link);
                $this->assertFalse($link->hasAttribute('onerror'));
                $this->assertSame('{dwc=inner}', trim($link->getAttribute('href')));
            });

        $this->subscriber->decodeTokens($event);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('opaqueReplacementProvider')]
    public function testDecodeTokensPreservesOpaqueReplacements(array $tokens, array $expected, string $content): void
    {
        $contact = new Lead();
        $event   = $this->createMock(PageDisplayEvent::class);

        $event->method('getLead')->willReturn($contact);
        $event->method('getContent')->willReturn($content);
        $this->dynamicContentHelper->method('findDwcTokens')->willReturn($tokens);

        $event->expects($this->once())
            ->method('setContent')
            ->willReturnCallback(function (string $output) use ($expected): void {
                foreach ($expected as $value) {
                    $this->assertStringContainsString($value, $output);
                }
            });

        $this->subscriber->decodeTokens($event);
    }

    /**
     * @return iterable<string, array{array<string, array{content: string, filters: array<mixed>}>, list<string>, string}>
     */
    public static function opaqueReplacementProvider(): iterable
    {
        yield 'UTF-8 text' => [
            [
                '{dwc=first}'  => ['content' => '<p>Привет, José</p>', 'filters' => []],
                '{dwc=second}' => ['content' => '<p>second</p>', 'filters' => []],
            ],
            ['Привет, José'],
            '<html><body>{dwc=first} {dwc=second}</body></html>',
        ];
        yield 'script body' => [
            [
                '{dwc=first}'  => ['content' => '<script>document.write("<div>visible</div>");</script>', 'filters' => []],
                '{dwc=second}' => ['content' => '<p>second</p>', 'filters' => []],
            ],
            ['document.write("<div>visible</div>");', '<p>second</p>'],
            '<html><body>{dwc=first} {dwc=second}</body></html>',
        ];
        yield 'inserted marker is not rescanned' => [
            [
                '{dwc=first}' => ['content' => 'MAUTIC_DWC_OPAQUE_0_replacement_1__', 'filters' => []],
                '{dwc=second}' => ['content' => 'Second value', 'filters' => []],
            ],
            ['MAUTIC_DWC_OPAQUE_0_replacement_1__', 'Second value'],
            '<p>{dwc=first} {dwc=second}</p>',
        ];
        yield 'placeholder-looking text is preserved' => [
            [
                '{dwc=first}'  => ['content' => '<p>__MAUTIC_DWC_OPAQUE_replacement_0__</p>', 'filters' => []],
                '{dwc=second}' => ['content' => '<p>second</p>', 'filters' => []],
            ],
            ['__MAUTIC_DWC_OPAQUE_replacement_0__'],
            '<html><body>{dwc=first} {dwc=second}</body></html>',
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('attributeCollisionProvider')]
    public function testDecodeTokensKeepsLiteralPlaceholdersInAttributes(string $content, array $tokens, string $attribute, string $expected): void
    {
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn($content);
        $this->dynamicContentHelper->method('findDwcTokens')->willReturn($tokens);
        $event->expects($this->once())->method('setContent')->willReturnCallback(function (string $output) use ($attribute, $expected): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($output, LIBXML_NOERROR | LIBXML_NOWARNING);
            $element = $dom->getElementsByTagName('a')->item(0);
            $this->assertInstanceOf(\DOMElement::class, $element);
            $this->assertSame($expected, $element->getAttribute($attribute));
            $this->assertFalse($element->hasAttribute('data-broken'));
        });
        $this->subscriber->decodeTokens($event);
    }

    /**
     * @return iterable<string, array{string, array<string, array{content: string, filters: array<mixed>}>, string, string}>
     */
    public static function attributeCollisionProvider(): iterable
    {
        yield 'literal title placeholder' => [
            '<html><body><a title="__MAUTIC_DWC_OPAQUE_replacement_0__">{dwc=a}</a></body></html>',
            ['{dwc=a}' => ['content' => '<p" data-broken="yes</p>', 'filters' => []]],
            'title',
            '__MAUTIC_DWC_OPAQUE_replacement_0__',
        ];
        yield 'inserted attribute marker is not rescanned' => [
            '<a href="{dwc=outer}">{dwc=inner}</a>',
            [
                '{dwc=outer}' => ['content' => '<b>MAUTIC_DWC_OPAQUE_0_replacement_2__</b>', 'filters' => []],
                '{dwc=inner}' => ['content' => 'Inner value', 'filters' => []],
            ],
            'href',
            'MAUTIC_DWC_OPAQUE_0_replacement_2__',
        ];
        yield 'placeholder returned by attribute token' => [
            '<html><body><a href="{dwc=outer}">{dwc=inner}</a></body></html>',
            [
                '{dwc=outer}' => ['content' => '__MAUTIC_DWC_OPAQUE_replacement_0__', 'filters' => []],
                '{dwc=inner}' => ['content' => '<p" data-broken="yes</p>', 'filters' => []],
            ],
            'href',
            '__MAUTIC_DWC_OPAQUE_replacement_0__',
        ];
        yield 'single-quoted non-URL attribute' => [
            "<html><body><a title='{dwc=a}'>{dwc=a}</a></body></html>",
            ['{dwc=a}' => ['content' => '<p>safe" data-broken="yes</p>', 'filters' => []]],
            'title',
            'safe" data-broken="yes',
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('fakeScriptSlotProvider')]
    public function testFakeScriptMarkersCannotHideSlotAttributes(string $slotContent): void
    {
        $content = '<div data-slot="dwc" data-param-slot-name="slot"></div>{dwc=a}';
        $this->dynamicContentHelper->method('getDynamicContentForLead')->willReturn($slotContent);
        $this->dynamicContentHelper->method('findDwcTokens')->willReturn(['{dwc=a}' => ['content' => '<p>https://example.com/?q=" onmouseover="alert(1)</p>', 'filters' => []]]);
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn($content);
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $result): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($result, LIBXML_NOERROR | LIBXML_NOWARNING);
            $link = $dom->getElementsByTagName('a')->item(0);
            self::assertInstanceOf(\DOMElement::class, $link);
            self::assertFalse($link->hasAttribute('onmouseover'));
            self::assertSame('https://example.com/?q=" onmouseover="alert(1)', $link->getAttribute('href'));
        });
        $this->subscriber->decodeTokens($event);
    }

    /** @return iterable<string, array{string}> */
    public static function fakeScriptSlotProvider(): iterable
    {
        yield 'comments' => ['<!-- <script> --> <a href="{dwc=a}">link</a> <!-- </script> -->'];
        yield 'quoted attributes' => ['<div data-template="<script>"><a href="{dwc=a}">link</a><span data-template="</script>"></span></div>'];
    }

    public function testSlotScriptBodiesStayLiteralWithDwcTokens(): void
    {
        $content = '<div data-slot="dwc" data-param-slot-name="slot"></div>{dwc=a}';
        $this->dynamicContentHelper->method('getDynamicContentForLead')->willReturn('<script data-check="a>b">document.write("<div>visible</div>"); const label = "<span>{dwc=a}</span>";</script><a href="{dwc=a}">link</a>');
        $this->dynamicContentHelper->method('findDwcTokens')->willReturn(['{dwc=a}' => ['content' => 'https://example.com', 'filters' => []]]);
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn($content);
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $result): void {
            self::assertStringContainsString('document.write("<div>visible</div>");', $result);
            self::assertStringContainsString('const label = "<span>https://example.com</span>";', $result);
            self::assertStringContainsString('<a href="https://example.com">link</a>', $result);
        });
        $this->subscriber->decodeTokens($event);
    }

    public function testSlotAttributesEscapeReplacementHtml(): void
    {
        $content = '<div data-slot="dwc" data-param-slot-name="slot"></div>';
        $this->dynamicContentHelper->method('getDynamicContentForLead')->willReturn('<a href="{dwc=link}">{dwc=link}</a>');
        $this->dynamicContentHelper->method('findDwcTokens')->willReturn(['{dwc=link}' => ['content' => '<p>https://example.com/?q=" onmouseover="alert(1)</p>']]);
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn($content);
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $result): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($result);
            $link = $dom->getElementsByTagName('a')->item(0);
            self::assertInstanceOf(\DOMElement::class, $link);
            self::assertFalse($link->hasAttribute('onmouseover'));
            self::assertSame('https://example.com/?q=" onmouseover="alert(1)', $link->getAttribute('href'));
            self::assertCount(1, $link->getElementsByTagName('p'));
        });
        $this->subscriber->decodeTokens($event);
    }

    public function testOpaqueGenerationPreservesSourceAndInsertedMarkerText(): void
    {
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<p>MAUTIC_DWC_OPAQUE_0_replacement_1__</p><p>MAUTIC_DWC_OPAQUE_1_attribute_0__</p><a href="{dwc=a}">{dwc=b}</a>');
        $this->dynamicContentHelper->method('findDwcTokens')->willReturn([
            '{dwc=a}' => ['content' => '<b>MAUTIC_DWC_OPAQUE_2_attribute_0__</b>', 'filters' => []],
            '{dwc=b}' => ['content' => 'Body value', 'filters' => []],
        ]);
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $content): void {
            self::assertStringContainsString('MAUTIC_DWC_OPAQUE_0_replacement_1__', $content);
            self::assertStringContainsString('MAUTIC_DWC_OPAQUE_1_attribute_0__', $content);
            $dom = new \DOMDocument();
            $dom->loadHTML($content, LIBXML_NOERROR);
            self::assertSame('MAUTIC_DWC_OPAQUE_2_attribute_0__', $dom->getElementsByTagName('a')->item(0)->getAttribute('href'));
            self::assertSame('Body value', $dom->getElementsByTagName('a')->item(0)->textContent);
        });
        $this->subscriber->decodeTokens($event);
    }

    public function testOpaqueMarkerCannotOverlapInsertionBoundary(): void
    {
        $content = '<p>__MAUTIC_DWC_OPAQUE_replacement_0{dwc=a}</p>';
        $this->dynamicContentHelper->method('findDwcTokens')->willReturn(['{dwc=a}' => ['content' => 'X']]);
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn($content);
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $result): void {
            self::assertStringContainsString('__MAUTIC_DWC_OPAQUE_replacement_0X', $result);
        });
        $this->subscriber->decodeTokens($event);
    }

    public function testDecodeTokensDoesNotMistakeQuotedScriptTextForAnAttribute(): void
    {
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<html><body>__MAUTIC_DWC_ATTRIBUTE_0__<a title="unchanged"></a><script>var value = "{dwc=a}";</script></body></html>');
        $this->dynamicContentHelper->method('findDwcTokens')->willReturn([
            '{dwc=a}' => ['content' => 'replaced', 'filters' => []],
        ]);
        $event->expects($this->once())->method('setContent')->willReturnCallback(function (string $output): void {
            $this->assertStringContainsString('var value = "replaced";', $output);
            $this->assertStringContainsString('__MAUTIC_DWC_ATTRIBUTE_0__', $output);
        });
        $this->subscriber->decodeTokens($event);
    }

    public function testDistinctSvgHrefAttributesRemainUnchangedWithoutTokens(): void
    {
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<div data-slot="dwc" data-param-slot-name="slot"></div>{dwc=seed}');
        $this->dynamicContentHelper->method('getDynamicContentForLead')->willReturn('<svg xmlns:xlink="http://www.w3.org/1999/xlink"><a href="plain" xlink:href="namespaced">link</a></svg>');
        $this->dynamicContentHelper->method('findDwcTokens')->willReturn(['{dwc=seed}' => ['content' => 'Seed']]);
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $result): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($result, LIBXML_NOERROR);
            $link = $dom->getElementsByTagName('a')->item(0);
            self::assertInstanceOf(\DOMElement::class, $link);
            self::assertSame('plain', $link->getAttribute('href'));
            self::assertSame('namespaced', $link->getAttribute('xlink:href'));
        });
        $this->subscriber->decodeTokens($event);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('discoveryOnlyTokens')]
    public function testDiscoveryIncludesEncodedOnlyAndSlotOnlyTokens(string $content, ?string $slotContent, string $slotName = 'link', string $expectedHref = 'https://example.com/?a=1&b=2'): void
    {
        // Keep real findDwcTokens discovery; only model/slot resolution is stubbed.
        $helper = $this->getMockBuilder(DynamicContentHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead', 'getDynamicContentForLead', 'findDwcTokensBySlotNames'])
            ->getMock();
        $dwc = new DynamicContent();
        $dwc->setSlotName($slotName);
        $dwc->setIsCampaignBased(false);
        $helper->method('getDwcsBySlotName')->willReturnCallback(static fn (string $name): array => $name === $slotName ? [$dwc] : []);
        $helper->method('getDynamicContentSlotForLead')->willReturn('<b>https://example.com/?a=1&b=2</b>');
        $helper->method('findDwcTokensBySlotNames')->willReturnCallback(static function (array $slotNames): array {
            if (!in_array('link', $slotNames, true)) {
                return [];
            }

            return ['{dwc=link}' => ['content' => '', 'filters' => []]];
        });
        $helper->method('getDynamicContentForLead')->willReturn($slotContent ?? '');
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn($content);
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $result) use ($expectedHref): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($result, LIBXML_NOERROR);
            $link = $dom->getElementById('target') ?? $dom->getElementsByTagName('a')->item(0);
            self::assertInstanceOf(\DOMElement::class, $link);
            $actualHref = $link->getAttribute('href');
            if (str_starts_with($expectedHref, '%7Bdwc=broken%0')) {
                // libxml versions differ in escaping the incomplete literal
                // brace. Preserve the prefix and exact line break either way.
                $actualHref = str_ireplace('%7B', '{', $actualHref);
                $expectedHref = str_ireplace('%7B', '{', $expectedHref);
            }
            self::assertSame($expectedHref, $actualHref);
            self::assertStringNotContainsString('{dwc=link}', $result);
            self::assertStringNotContainsString('%7Bdwc=link%7D', $result);
        });
        $subscriber->decodeTokens($event);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('slotFallbackStates')]
    public function testDiscoveryDoesNotRenderReplacedFallbackContent(bool $replace): void
    {
        $helper = $this->getMockBuilder(DynamicContentHelper::class)->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead', 'getDynamicContentForLead', 'findDwcTokensBySlotNames'])->getMock();
        $rendered = [];
        $helper->method('getDwcsBySlotName')->willReturnCallback(static function (string $name): array {
            $dwc = new DynamicContent();
            $dwc->setSlotName($name);
            $dwc->setIsCampaignBased(false);

            return [$dwc];
        });
        $helper->method('getDynamicContentSlotForLead')->willReturnCallback(static function (string $name) use (&$rendered): string {
            $rendered[] = $name;

            return 'https://example.invalid/'.$name;
        });
        $helper->method('getDynamicContentForLead')->willReturn($replace ? '<a href="%7Bdwc=visible%7D">visible</a>' : '');
        $helper->method('findDwcTokensBySlotNames')->willReturn([]);
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<a href="%7Bdwc=outside%7D">outside</a><div data-slot="dwc" data-param-slot-name="slot"><a href="%7Bdwc=hidden%7D">fallback</a></div>');
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $content) use ($replace): void {
            self::assertStringContainsString('https://example.invalid/outside', $content);
            self::assertStringContainsString('https://example.invalid/'.($replace ? 'visible' : 'hidden'), $content);
            if ($replace) {
                self::assertStringNotContainsString('hidden', $content);
            }
        });
        $subscriber->decodeTokens($event);
        $this->assertSame(['outside', $replace ? 'visible' : 'hidden'], $rendered);
    }

    /** @return iterable<array{bool}> */
    public static function slotFallbackStates(): iterable
    {
        yield [true];
        yield [false];
    }

    public function testEncodedPlainTextDoesNotRenderAnUnreplacedToken(): void
    {
        $helper = $this->getMockBuilder(DynamicContentHelper::class)->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead', 'findDwcTokensBySlotNames'])->getMock();
        $rendered = [];
        $helper->method('getDwcsBySlotName')->willReturnCallback(static function (string $name): array {
            $dwc = new DynamicContent();
            $dwc->setSlotName($name);
            $dwc->setIsCampaignBased(false);

            return [$dwc];
        });
        $helper->method('getDynamicContentSlotForLead')->willReturnCallback(static function (string $name) use (&$rendered): string {
            $rendered[] = $name;

            return 'https://example.invalid/'.$name;
        });
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<p>%7Bdwc=hidden%7D</p><a href="%7Bdwc=visible%7D">visible</a><p>{dwc=literal}</p>');
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $content): void {
            self::assertStringContainsString('%7Bdwc=hidden%7D', $content);
            self::assertStringContainsString('https://example.invalid/visible', $content);
            self::assertStringContainsString('https://example.invalid/literal', $content);
            self::assertStringNotContainsString('https://example.invalid/hidden', $content);
        });
        $subscriber->decodeTokens($event);
        $this->assertSame(['visible', 'literal'], $rendered);
    }

    public function testSlotDiscoveryAndReplacementKeepCompleteNestedNames(): void
    {
        $helper = $this->getMockBuilder(DynamicContentHelper::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead', 'getDynamicContentForLead'])
            ->getMock();
        $seen = [];
        $helper->method('getDwcsBySlotName')->willReturnCallback(static function (string $name) use (&$seen): array {
            $seen[] = $name;
            $dwc = new DynamicContent();
            $dwc->setSlotName($name);
            $dwc->setIsCampaignBased(false);

            return [$dwc];
        });
        $helper->method('getDynamicContentSlotForLead')->willReturnCallback(static fn (string $name): string => 'link' === $name ? 'https://example.com/short' : 'https://example.com/archive');
        $helper->method('getDynamicContentForLead')->willReturn('<a id="archive" href="{dwc=archive{dwc=link}">archive</a><p>{dwc=archive{dwc=link}</p><a id="encoded-archive" href="%7Bdwc=archive%7Bdwc=link%7D">encoded archive</a>');
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<a id="short" href="{dwc=link}">short</a><div data-slot="dwc" data-param-slot-name="slot"></div>');
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $result): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($result, LIBXML_NOERROR);
            self::assertSame('https://example.com/short', $dom->getElementById('short')->getAttribute('href'));
            self::assertSame('https://example.com/archive', $dom->getElementById('archive')->getAttribute('href'));
            self::assertSame('https://example.com/archive', $dom->getElementById('encoded-archive')->getAttribute('href'));
            self::assertSame('https://example.com/archive', $dom->getElementsByTagName('p')->item(0)->textContent);
            self::assertStringNotContainsString('{dwc=', $result);
        });
        $subscriber->decodeTokens($event);
        $this->assertSame(['link', 'archive{dwc=link'], $seen);
    }

    public function testRecoveryCannotCreateTokensByJoiningAroundResolvedValues(): void
    {
        $helper = $this->getMockBuilder(DynamicContentHelper::class)->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead', 'getDynamicContentForLead', 'findDwcTokensBySlotNames'])->getMock();
        $rendered = [];
        $helper->method('getDwcsBySlotName')->willReturnCallback(static function (string $name): array {
            if (!in_array($name, ['known', 'phantom'], true)) {
                return [];
            }
            $dwc = new DynamicContent();
            $dwc->setSlotName($name);
            $dwc->setIsCampaignBased(false);

            return [$dwc];
        });
        $helper->method('getDynamicContentSlotForLead')->willReturnCallback(static function (string $name) use (&$rendered): string {
            $rendered[] = $name;

            return strtoupper($name);
        });
        $helper->method('findDwcTokensBySlotNames')->willReturn([]);
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<em>{dwc=known}</em><a href="%7Bdwc=phan%7Bdwc=known%7Dtom%7D">link</a>');
        $event->expects($this->once())->method('setContent');
        $subscriber->decodeTokens($event);
        $this->assertSame(['known'], $rendered, 'Recovery must not render a phantom slot absent from the original values');
    }

    public function testResolvedTextLookupRemainsExactWithThousandsOfDistinctTokens(): void
    {
        $names = array_map(static fn (int $i): string => 'slot_'.$i, range(0, 2999));
        $values = array_map(static fn (string $name): string => 'VALUE_'.$name, $names);
        $rendered = [];
        $helper = $this->getMockBuilder(DynamicContentHelper::class)->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead'])->getMock();
        $helper->method('getDwcsBySlotName')->willReturnCallback(static function (string $name): array {
            if (!str_starts_with($name, 'slot_')) {
                return [];
            }
            $dwc = new DynamicContent();
            $dwc->setSlotName($name);
            $dwc->setIsCampaignBased(false);

            return [$dwc];
        });
        $helper->method('getDynamicContentSlotForLead')->willReturnCallback(static function (string $name) use (&$rendered): string {
            $rendered[] = $name;

            return 'VALUE_'.$name;
        });
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $content = '<p>'.implode(' ', array_map(static fn (string $name): string => '{dwc='.$name.'}', $names)).' {dwc=SLOT_2999} {dwc=unresolved}</p>';
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn($content);
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $output) use ($values): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($output, LIBXML_NOERROR);
            self::assertSame(implode(' ', $values).' {dwc=SLOT_2999} {dwc=unresolved}', $dom->getElementsByTagName('p')->item(0)->textContent);
        });
        $subscriber->decodeTokens($event);
        $this->assertSame($names, $rendered);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('escapedTokenExamples')]
    public function testEscapedExamplesDoNotActivateDwc(string $content): void
    {
        $this->dynamicContentHelper->expects($this->never())->method('findDwcTokens');
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn($content);
        $event->expects($this->once())->method('setContent')->with($content);
        $this->subscriber->decodeTokens($event);
    }

    /** @return iterable<string, array{string}> */
    public static function escapedTokenExamples(): iterable
    {
        yield 'decimal example' => ['<pre>&#123;dwc=link&#125;</pre>'];
        yield 'hexadecimal example' => ['<pre>&#x7B;dwc=link&#x7D;</pre>'];
        yield 'named example' => ['<pre>&lbrace;dwc=link&rbrace;</pre>'];
        yield 'encoded text is not an attribute' => ['<p>%7Bdwc=link%7D</p><pre>&#123;dwc=link&#125;</pre>'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mixedEscapedExamples')]
    public function testEscapedExampleKeepsItsOriginBesideRealContent(string $content, ?string $slotContent = null, string $example = 'real', string $replacement = 'https://example.com/real', string $preserved = 'MAUTIC_DWC_OPAQUE_0_escaped_0__'): void
    {
        $rendered = [];
        $helper = $this->getMockBuilder(DynamicContentHelper::class)->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead', 'getDynamicContentForLead'])->getMock();
        $helper->method('getDwcsBySlotName')->willReturnCallback(static function (string $name): array {
            $dwc = new DynamicContent();
            $dwc->setSlotName($name);
            $dwc->setIsCampaignBased(false);

            return [$dwc];
        });
        $helper->method('getDynamicContentSlotForLead')->willReturnCallback(static function (string $name) use (&$rendered, $replacement): string {
            $rendered[] = $name;

            return $replacement;
        });
        $helper->method('getDynamicContentForLead')->willReturn($slotContent ?? '');
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn($content);
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $output) use ($example, $replacement, $preserved): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($output, LIBXML_NOERROR);
            self::assertSame('{dwc='.$example.'}', html_entity_decode($dom->getElementById('example')->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            self::assertSame($replacement, $dom->getElementById('real')->getAttribute('href'));
            if ($preserve = $dom->getElementById('preserve')) {
                self::assertSame($preserved, $preserve->hasAttribute('data-marker') ? $preserve->getAttribute('data-marker') : $preserve->textContent);
            }
        });
        $subscriber->decodeTokens($event);
        $this->assertSame(['real'], $rendered, 'The escaped example must not render or count another slot');
    }

    /** @return iterable<string, array{string, ?string, string, string, string}|array{string, ?string, string, string}|array{string}|array{string, string}> */
    public static function mixedEscapedExamples(): iterable
    {
        yield 'same name' => ['<pre id="example">&#123;dwc=real&#125;</pre><a id="real" href="{dwc=real}">Link</a>'];
        yield 'escaped outer delimiter owns inner raw opener' => ['<pre id="example">&#123;dwc=archive{dwc=link}</pre><a id="real" href="{dwc=real}">Link</a>', null, 'archive{dwc=link', 'https://example.com/real'];
        yield 'encoded protocol character' => ['<pre id="example">&#123;&#100;wc=real&#125;</pre><a id="real" href="{dwc=real}">Link</a>'];
        yield 'an incomplete token in another node does not own the example' => ['<span>{dwc=broken</span><pre id="example">&#123;dwc=real&#125;</pre><a id="real" href="{dwc=real}">Link</a>'];
        yield 'different name' => ['<pre id="example">&#123;dwc=example&#125;</pre><a id="real" href="{dwc=real}">Link</a>', null, 'example', 'https://example.com/real'];
        yield 'hexadecimal' => ['<pre id="example">&#x7B;dwc=real&#x7D;</pre><a id="real" href="{dwc=real}">Link</a>'];
        yield 'numeric without semicolon' => ['<pre id="example">&#123dwc=real&#125;</pre><a id="real" href="{dwc=real}">Link</a>'];
        yield 'named entity' => ['<pre id="example">&lbrace;dwc=real&rbrace;</pre><a id="real" href="{dwc=real}">Link</a>'];
        yield 'inserted slot markup' => ['<div data-slot="dwc" data-param-slot-name="outer"></div>', '<pre id="example">&#123;dwc=real&#125;</pre><a id="real" href="{dwc=real}">Link</a>'];
        yield 'retained slot fallback' => ['<div data-slot="dwc" data-param-slot-name="outer"><pre id="example">&#123;dwc=real&#125;</pre></div><a id="real" href="{dwc=real}">Link</a>'];
        yield 'source and inserted marker strings stay literal' => ['<p id="preserve">MAUTIC_DWC_OPAQUE_0_escaped_0__</p><pre id="example">&#123;dwc=real&#125;</pre><a id="real" href="{dwc=real}">Link</a>', null, 'real', 'MAUTIC_DWC_OPAQUE_1_escaped_0__'];
        yield 'entity-decoded source marker stays literal' => ['<p id="preserve">MAUTIC&#95;DWC_OPAQUE_0_escaped_0__</p><pre id="example">&#123;dwc=real&#125;</pre><a id="real" href="{dwc=real}">Link</a>', null, 'real', 'MAUTIC_DWC_OPAQUE_1_escaped_0__'];
        yield 'numeric reference without semicolon in page text' => ['<p id="preserve">MAUTIC&#95DWC_OPAQUE_0_escaped_0__</p><pre id="example">&#123;dwc=real&#125;</pre><a id="real" href="{dwc=real}">Link</a>'];
        yield 'numeric reference without semicolon in attribute' => ['<span id="preserve" data-marker="MAUTIC&#95DWC_OPAQUE_0_escaped_0__"></span><pre id="example">&#123;dwc=real&#125;</pre><a id="real" href="{dwc=real}">Link</a>'];
        yield 'numeric reference without semicolon in inserted slot' => ['<div data-slot="dwc" data-param-slot-name="outer"></div>', '<p id="preserve">MAUTIC&#95DWC_OPAQUE_0_escaped_0__</p><pre id="example">&#123;dwc=real&#125;</pre><a id="real" href="{dwc=real}">Link</a>', 'real', 'https://example.com/real', 'MAUTIC&#95DWC_OPAQUE_0_escaped_0__'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('realNamesWithEscapedBraces')]
    public function testEscapedBraceInsideARealNameIsDecodedOnlyWithinThatToken(string $target, bool $includeBody): void
    {
        $name = 'archive{dwc=link';
        $dwc = new DynamicContent();
        $dwc->setSlotName($name);
        $dwc->setIsCampaignBased(false);
        $helper = $this->getMockBuilder(DynamicContentHelper::class)->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead'])->getMock();
        $helper->expects($this->once())->method('getDwcsBySlotName')->with($name)->willReturn([$dwc]);
        $helper->expects($this->once())->method('getDynamicContentSlotForLead')->with($name)->willReturn('<b>https://example.com/nested</b>');
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<pre id="example">&#123;dwc=archive&#123;dwc=link&#125;</pre><a id="target" href="'.$target.'">Link</a>'.($includeBody ? '<p id="body">{dwc=archive&#123;dwc=link}</p>' : ''));
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $output) use ($includeBody): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($output, LIBXML_NOERROR);
            self::assertSame('{dwc=archive{dwc=link}', $dom->getElementById('example')->textContent);
            self::assertSame('https://example.com/nested', $dom->getElementById('target')->getAttribute('href'));
            if ($includeBody) {
                self::assertSame('https://example.com/nested', $dom->getElementById('body')->textContent);
            }
        });
        $subscriber->decodeTokens($event);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function realNamesWithEscapedBraces(): iterable
    {
        yield 'literal name with body occurrence' => ['{dwc=archive&#123;dwc=link}', true];
        yield 'mixed-escape name with body occurrence' => ['%7Bdwc=archive&#123;dwc=link%7D', true];
        yield 'mixed-escape name without body occurrence' => ['%7Bdwc=archive&#123;dwc=link%7D', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mixedBraceOccurrences')]
    public function testMixedBraceNameStaysDistinctFromLiteralPercentName(bool $includeBody): void
    {
        $rendered = [];
        $helper = $this->getMockBuilder(DynamicContentHelper::class)->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead'])->getMock();
        $helper->method('getDwcsBySlotName')->willReturnCallback(static function (string $name): array {
            $dwc = new DynamicContent();
            $dwc->setSlotName($name);
            $dwc->setIsCampaignBased(false);

            return [$dwc];
        });
        $helper->method('getDynamicContentSlotForLead')->willReturnCallback(static function (string $name) use (&$rendered): string {
            $rendered[] = $name;

            return match ($name) {
                'archive{dwc=link' => 'https://example.com/brace',
                'archive%7Bdwc=link' => 'https://example.com/percent',
                default => throw new \RuntimeException('Unexpected token '.$name),
            };
        });
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<p id="percent">{dwc=archive%7Bdwc=link}</p><a id="target" href="%7Bdwc=archive&#123;dwc=link%7D">Link</a>'.($includeBody ? '<p id="body">{dwc=archive&#123;dwc=link}</p>' : ''));
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $output) use ($includeBody): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($output, LIBXML_NOERROR);
            self::assertSame('https://example.com/percent', $dom->getElementById('percent')->textContent);
            self::assertSame('https://example.com/brace', $dom->getElementById('target')->getAttribute('href'));
            if ($includeBody) {
                self::assertSame('https://example.com/brace', $dom->getElementById('body')->textContent);
            }
        });
        $subscriber->decodeTokens($event);
        sort($rendered);
        $this->assertSame(['archive%7Bdwc=link', 'archive{dwc=link'], $rendered);
    }

    /** @return iterable<string, array{bool}> */
    public static function mixedBraceOccurrences(): iterable
    {
        yield 'separate brace body occurrence' => [true];
        yield 'mixed link is sole brace occurrence' => [false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mixedBraceAndPercentNames')]
    public function testOneNameKeepsRealBracesAndLiteralPercentText(string $name, string $href, bool $includeBody): void
    {
        $dwc = new DynamicContent();
        $dwc->setSlotName($name);
        $dwc->setIsCampaignBased(false);
        $helper = $this->getMockBuilder(DynamicContentHelper::class)->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead'])->getMock();
        $helper->expects($this->once())->method('getDwcsBySlotName')->with($name)->willReturn([$dwc]);
        $helper->expects($this->once())->method('getDynamicContentSlotForLead')->with($name)->willReturn('https://example.com/combined');
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn(($includeBody ? '<p id="body">{dwc='.$name.'}</p>' : '').'<a id="target" href="'.$href.'">Link</a>');
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $output) use ($includeBody): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($output, LIBXML_NOERROR);
            self::assertSame('https://example.com/combined', $dom->getElementById('target')->getAttribute('href'));
            if ($includeBody) {
                self::assertSame('https://example.com/combined', $dom->getElementById('body')->textContent);
            }
        });
        $subscriber->decodeTokens($event);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function mixedBraceAndPercentNames(): iterable
    {
        $cases = [
            'literal percent opener after real brace' => ['archive{dwc=link%7Btail', '%7Bdwc=archive&#123;dwc=link%7Btail%7D'],
            'literal percent opener before real brace' => ['archive%7B{dwc=link', '%7Bdwc=archive%7B&#123;dwc=link%7D'],
            'literal percent closer after real brace' => ['archive{dwc=link%7Dtail', '%7Bdwc=archive&#123;dwc=link%7Dtail%7D'],
            'literal percent closer before real brace' => ['archive%7Dtail{dwc=link', '%7Bdwc=archive%7Dtail&#123;dwc=link%7D'],
            'both percent delimiters after real brace' => ['archive{dwc=link%7Btail%7Dmore', '%7Bdwc=archive&#123;dwc=link%7Btail%7Dmore%7D'],
            'complete mixed name owns an encoded inner opener' => ['archive{tail%7Bdwc=link', '%7Bdwc=archive&#123;tail%7Bdwc=link%7D'],
        ];
        foreach ($cases as $label => [$name, $href]) {
            yield $label.' with body' => [$name, $href, true];
            yield $label.' without body' => [$name, $href, false];
        }
    }

    public function testUnresolvedMixedExtentRecoversSeparateCompleteTokensOnce(): void
    {
        $rendered = [];
        $helper = $this->getMockBuilder(DynamicContentHelper::class)->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead', 'findDwcTokensBySlotNames'])->getMock();
        $helper->method('getDwcsBySlotName')->willReturnCallback(static function (string $name): array {
            if (!in_array($name, ['first%7Dtail{brace', 'second'], true)) {
                return [];
            }
            $dwc = new DynamicContent();
            $dwc->setSlotName($name);
            $dwc->setIsCampaignBased(false);

            return [$dwc];
        });
        $helper->method('getDynamicContentSlotForLead')->willReturnCallback(static function (string $name) use (&$rendered): string {
            $rendered[] = $name;

            return 'first%7Dtail{brace' === $name ? 'FIRST' : 'SECOND';
        });
        $helper->method('findDwcTokensBySlotNames')->willReturnCallback(static function (array $slotNames): array {
            $tokens = [];
            foreach (['first%7Dtail{brace', 'second'] as $name) {
                if (in_array($name, $slotNames, true)) {
                    $tokens['{dwc='.$name.'}'] = ['content' => '', 'filters' => []];
                }
            }

            return $tokens;
        });
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<a href="%7Bdwc=first%7Dtail&#123;brace%7D-%7Bdwc=second%7D">Link</a>');
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $output): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($output, LIBXML_NOERROR);
            self::assertSame('FIRST-SECOND', $dom->getElementsByTagName('a')->item(0)->getAttribute('href'));
        });
        $subscriber->decodeTokens($event);
        $this->assertSame(['first%7Dtail{brace', 'second'], $rendered);
    }

    public function testRecoveredOuterNameWinsWithoutRenderingItsInnerAlias(): void
    {
        $outer = 'outer%7Dtail{part%7Bdwc=inner';
        $contents = [$outer => 'OUTER', 'inner' => 'INNER', 'last' => 'LAST'];
        $rendered = [];
        $helper = $this->getMockBuilder(DynamicContentHelper::class)->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead', 'findDwcTokensBySlotNames'])->getMock();
        $helper->method('getDwcsBySlotName')->willReturnCallback(static function (string $name) use ($contents): array {
            if (!isset($contents[$name])) {
                return [];
            }
            $dwc = new DynamicContent();
            $dwc->setSlotName($name);
            $dwc->setIsCampaignBased(false);

            return [$dwc];
        });
        $helper->method('getDynamicContentSlotForLead')->willReturnCallback(static function (string $name) use ($contents, &$rendered): string {
            $rendered[] = $name;

            return $contents[$name];
        });
        $helper->method('findDwcTokensBySlotNames')->willReturnCallback(static function (array $slotNames) use ($contents): array {
            $tokens = [];
            foreach ($slotNames as $name) {
                if (isset($contents[$name])) {
                    $tokens['{dwc='.$name.'}'] = ['content' => '', 'filters' => []];
                }
            }

            return $tokens;
        });
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<a href="%7Bdwc=outer%7Dtail&#123;part%7Bdwc=inner%7D-%7Bdwc=last%7D">Link</a>');
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $output): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($output, LIBXML_NOERROR);
            self::assertSame('OUTER-LAST', $dom->getElementsByTagName('a')->item(0)->getAttribute('href'));
        });
        $subscriber->decodeTokens($event);
        $this->assertSame([$outer, 'last'], $rendered);
    }

    public function testRecoveryLengthMatchesPersistedSlotNameLength(): void
    {
        $metadata = new \Doctrine\ORM\Mapping\ClassMetadata(DynamicContent::class);
        DynamicContent::loadMetadata($metadata);
        $this->assertSame(DynamicContent::SLOT_NAME_MAX_LENGTH, $metadata->getFieldMapping('slotName')['length']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unfinishedMixedPrefixes')]
    public function testUnfinishedMixedPrefixCannotHideALaterCompleteEncodedToken(string $href, string $prefix, string $slotName = 'link'): void
    {
        $dwc = new DynamicContent();
        $dwc->setSlotName($slotName);
        $dwc->setIsCampaignBased(false);
        $helper = $this->getMockBuilder(DynamicContentHelper::class)->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead', 'findDwcTokensBySlotNames'])->getMock();
        $helper->method('getDwcsBySlotName')->willReturnCallback(static fn (string $name): array => $slotName === $name ? [$dwc] : []);
        $helper->expects($this->once())->method('getDynamicContentSlotForLead')->with($slotName)->willReturn('https://example.com/real');
        $helper->method('findDwcTokensBySlotNames')->willReturnCallback(static function (array $slotNames) use ($slotName): array {
            if (!in_array($slotName, $slotNames, true)) {
                return [];
            }

            return ['{dwc='.$slotName.'}' => ['content' => 'https://example.com/real', 'filters' => []]];
        });
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<a href="'.$href.'">Link</a>');
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $output) use ($prefix): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($output, LIBXML_NOERROR);
            self::assertSame($prefix.'https://example.com/real', str_ireplace('%7B', '{', $dom->getElementsByTagName('a')->item(0)->getAttribute('href')));
        });
        $subscriber->decodeTokens($event);
    }

    /** @return iterable<string, array{string, string}|array{string, string, string}> */
    public static function unfinishedMixedPrefixes(): iterable
    {
        yield 'recovered name keeps an internal percent closer' => ['%7Bdwc=broken&#123;prefix%7Bdwc=archive%7Dtail&#123;name%7D', '{dwc=broken{prefix', 'archive%7Dtail{name'];
        yield 'nested recovered name keeps percent closers' => ['%7Bdwc=broken&#123;prefix%7Bdwc=missing%7Bdwc=archive%7Dtail&#123;name%7D', '{dwc=broken{prefix{dwc=missing', 'archive%7Dtail{name'];
        foreach (['ASCII' => 'a', 'Unicode' => '語'] as $label => $character) {
            $name = str_repeat($character, 243).'%7Dtail{name';
            yield $label.' recovered name at persisted length limit' => ['%7Bdwc=broken&#123;prefix%7Bdwc='.htmlspecialchars($name).'%7D', '{dwc=broken{prefix', $name];
        }
        yield 'real brace in incomplete outer name' => ['%7Bdwc=broken&#123;tail%7Bdwc=link%7D', '{dwc=broken{tail'];
        yield 'raw inner opener-like name' => ['%7Bdwc=broken&#123;dwc=oops%7Bdwc=link%7D', '{dwc=broken{dwc=oops'];
        yield 'several unfinished encoded openers' => ['%7Bdwc=broken&#123;tail%7Bdwc=missing%7Bdwc=link%7D', '{dwc=broken{tail{dwc=missing'];
    }

    public function testEscapedSourceOffsetsBeforeAndInsideRealTokensRemainCorrect(): void
    {
        $name = 'archive{dwc=link';
        $dwc = new DynamicContent();
        $dwc->setSlotName($name);
        $dwc->setIsCampaignBased(false);
        $helper = $this->getMockBuilder(DynamicContentHelper::class)->disableOriginalConstructor()
            ->onlyMethods(['getDwcsBySlotName', 'getDynamicContentSlotForLead'])->getMock();
        $helper->expects($this->once())->method('getDwcsBySlotName')->with($name)->willReturn([$dwc]);
        $helper->expects($this->once())->method('getDynamicContentSlotForLead')->with($name)->willReturn('<b>VALUE</b>');
        $subscriber = new DynamicContentSubscriber(
            $this->trackableModel, $this->pageTokenHelper, $this->assetTokenHelper,
            $this->formTokenHelper, $this->focusTokenHelper, $this->createStub(AuditLogModel::class),
            $helper, $this->dynamicContentModel, $this->security, $this->contactTracker, $this->companyModel,
        );
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<span id="target" title="&#123;x{dwc=archive&#123;dwc=link}tail"></span><p id="body">&#123;x{dwc=archive&#123;dwc=link}tail</p>');
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $output): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($output, LIBXML_NOERROR);
            self::assertSame('{xVALUEtail', $dom->getElementById('target')->getAttribute('title'));
            self::assertSame('{xVALUEtail', $dom->getElementById('body')->textContent);
            self::assertSame(1, $dom->getElementById('body')->getElementsByTagName('b')->length);
        });
        $subscriber->decodeTokens($event);
    }

    public function testTokenFreePageRetainsInsertedSlotMarkup(): void
    {
        $this->dynamicContentHelper->method('getDynamicContentForLead')->willReturn('<strong id="inserted">Plain &amp; safe</strong>');
        $this->dynamicContentHelper->expects($this->never())->method('findDwcTokens');
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<main><div data-slot="dwc" data-param-slot-name="plain">Old</div><a href="/plain">Link</a></main>');
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $output): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($output, LIBXML_NOERROR);
            self::assertSame('Plain & safe', $dom->getElementById('inserted')->textContent);
            self::assertSame('/plain', $dom->getElementsByTagName('a')->item(0)->getAttribute('href'));
            self::assertStringNotContainsString('Old', $output);
        });
        $this->subscriber->decodeTokens($event);
    }

    public function testThousandsOfResolvedSlotsDoNotGrowTheMatcherPattern(): void
    {
        $tokens = [];
        for ($i = 0; $i < 3000; ++$i) {
            $tokens['{dwc=slot_'.$i.'}'] = ['content' => 'https://example.invalid/'.$i, 'filters' => []];
        }
        $this->dynamicContentHelper->method('findDwcTokens')->willReturn($tokens);
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<a href="{dwc=slot_2999}">link</a>');
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $content): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($content, LIBXML_NOERROR);
            self::assertSame('https://example.invalid/2999', $dom->getElementsByTagName('a')->item(0)->getAttribute('href'));
        });
        $this->subscriber->decodeTokens($event);
    }

    public function testMatchingFailureLeavesTheOriginalAttributeValue(): void
    {
        $calls = 0;
        $originalLimit = ini_get('pcre.backtrack_limit');
        $this->dynamicContentHelper->method('findDwcTokens')->willReturnCallback(static function () use (&$calls): array {
            if (1 === ++$calls) {
                return [];
            }

            return ['{dwc=one}' => ['content' => 'https://example.invalid/one', 'filters' => []]];
        });
        $this->dynamicContentHelper->method('findDwcTokensBySlotNames')->willReturnCallback(static function () use (&$calls): array {
            ++$calls;
            ini_set('pcre.backtrack_limit', '1');

            return [];
        });
        $event = $this->createMock(PageDisplayEvent::class);
        $event->method('getLead')->willReturn(new Lead());
        $event->method('getContent')->willReturn('<a href="%7Bdwc=broken%7Bdwc=one%7D">link</a>');
        $event->expects($this->once())->method('setContent')->willReturnCallback(static function (string $content): void {
            $dom = new \DOMDocument();
            $dom->loadHTML($content, LIBXML_NOERROR);
            self::assertSame('%7Bdwc=broken%7Bdwc=one%7D', $dom->getElementsByTagName('a')->item(0)->getAttribute('href'));
        });
        try {
            $this->subscriber->decodeTokens($event);
            $this->assertSame(2, $calls);
        } finally {
            ini_set('pcre.backtrack_limit', $originalLimit);
        }
    }

    public static function discoveryOnlyTokens(): iterable
    {
        yield 'incomplete encoded opener cannot cross elements' => ['<a href="%7Bdwc=broken">broken</a><a id="target" href="{dwc=link}">link</a><span title="tail%7D"></span>', null];
        yield 'incomplete opener cannot consume next-line encoded token' => ["<a id=\"target\" href=\"%7Bdwc=broken\n%7Bdwc=link%7D\">link</a>", null, 'link', '%7Bdwc=broken%0Ahttps://example.com/?a=1&b=2'];
        yield 'literal opener cannot consume next-line literal token' => ["<a id=\"target\" href=\"{dwc=broken\n{dwc=link}\">link</a>", null, 'link', '%7Bdwc=broken%0Ahttps://example.com/?a=1&b=2'];
        yield 'literal CR literal' => ['<a id="target" href="{dwc=broken&#13;{dwc=link}">link</a>', null, 'link', '%7Bdwc=broken%0Dhttps://example.com/?a=1&b=2'];
        yield 'literal CR encoded' => ['<a id="target" href="{dwc=broken&#13;%7Bdwc=link%7D">link</a>', null, 'link', '%7Bdwc=broken%0Dhttps://example.com/?a=1&b=2'];
        yield 'encoded CR literal' => ['<a id="target" href="%7Bdwc=broken&#13;{dwc=link}">link</a>', null, 'link', '%7Bdwc=broken%0Dhttps://example.com/?a=1&b=2'];
        yield 'encoded CR encoded' => ['<a id="target" href="%7Bdwc=broken&#13;%7Bdwc=link%7D">link</a>', null, 'link', '%7Bdwc=broken%0Dhttps://example.com/?a=1&b=2'];
        yield 'literal opener cannot consume next-line encoded token' => ["<a id=\"target\" href=\"{dwc=broken\n%7Bdwc=link%7D\">link</a>", null, 'link', '%7Bdwc=broken%0Ahttps://example.com/?a=1&b=2'];
        yield 'encoded opener cannot consume next-line literal token' => ["<a id=\"target\" href=\"%7Bdwc=broken\n{dwc=link}\">link</a>", null, 'link', '%7Bdwc=broken%0Ahttps://example.com/?a=1&b=2'];
        yield 'literal name retains opener-like text' => ['<a href="{dwc=link{dwc=archive}">link</a>', null, 'link{dwc=archive'];
        yield 'escaped inner opener remains part of a real name' => ['<a href="{dwc=archive&#123;dwc=link}">link</a>', null, 'archive{dwc=link'];
        yield 'literal opening brace remains part of slot name' => ['<a href="{dwc=link{archive}">link</a>', null, 'link{archive'];
        yield 'literal name retains encoded opener text' => ['<a href="{dwc=link%7Bdwc=archive}">link</a>', null, 'link%7Bdwc=archive'];
        yield 'literal name retains encoded brace text' => ['<a href="{dwc=link%7Darchive}">link</a>', null, 'link%7Darchive'];
        yield 'complete nested encoded name is the only occurrence' => ['<a href="%7Bdwc=archive%7Bdwc=link%7D">link</a>', null, 'archive{dwc=link'];
        yield 'unknown complete encoded name falls back to inner token' => ['<a href="%7Bdwc=broken%7Bdwc=link%7D">link</a>', null, 'link', '%7Bdwc=brokenhttps://example.com/?a=1&b=2'];
        yield 'known literal percent closing name in encoded link' => ['<p>{dwc=link%7Darchive}</p><a id="target" href="%7Bdwc=link%7Darchive%7D">link</a>', null, 'link%7Darchive'];
        yield 'known percent closing name introduced by slot' => ['<p>{dwc=link%7Darchive}</p><div data-slot="dwc" data-param-slot-name="slot"></div>', '<a id="target" href="%7Bdwc=link%7Darchive%7D">link</a>', 'link%7Darchive'];
        yield 'multiple literal percent closings in known name' => ['<p>{dwc=link%7Darchive%7Dtail}</p><a id="target" href="%7Bdwc=link%7Darchive%7Dtail%7D">link</a>', null, 'link%7Darchive%7Dtail'];
        yield 'encoded token is the only page occurrence' => ['<a href="%7Bdwc=link%7D">link</a>', null];
        yield 'literal token exists only in inserted slot' => ['<div data-slot="dwc" data-param-slot-name="slot"></div>', '<a href="{dwc=link}">link</a>'];
        yield 'encoded token exists only in inserted slot' => ['<div data-slot="dwc" data-param-slot-name="slot"></div>', '<a href="%7bdwc=link%7d">link</a>'];
    }

    public function testOnTokenReplacement(): void
    {
        $content = <<< HTML
<!DOCTYPE html>
<html>
    <head></head>
    <body>
        <h2>Hello there!</h2>
        Company name    : {contactfield=companyname}
        Company Country : {contactfield=companycountry}
        Company website : {contactfield=companywebsite}
    </body>
</html>
HTML;
        $expected = <<< HTML
<!DOCTYPE html>
<html>
    <head></head>
    <body>
        <h2>Hello there!</h2>
        Company name    : Doe Corp
        Company Country : India
        Company website : https://www.doe.corp
    </body>
</html>
HTML;
        $contact = $this->createMock(Lead::class);
        $event   = $this->createMock(TokenReplacementEvent::class);

        $event
            ->expects($this->once())
            ->method('getContent')
            ->willReturn($content);

        $event
            ->expects($this->once())
            ->method('getLead')
            ->willReturn($contact);

        $event
            ->expects($this->once())
            ->method('getClickthrough')
            ->willReturn([
                'slot'               => 'slotOne',
                'dynamic_content_id' => 1,
                'lead'               => 1,
            ]);

        $contact
            ->expects($this->once())
            ->method('getProfileFields')
            ->willReturn([
                'id'        => 1,
                'firstname' => 'John',
                'lastname'  => 'Doe',
                'company'   => 'Doe Corp',
                'email'     => 'john@doe.com',
            ]);

        $this->companyModel
            ->expects($this->once())
            ->method('getCompanyLeadRepository')
            ->willReturn($this->companyLeadRepositoryMock);

        $this->companyLeadRepositoryMock->expects($this->once())
            ->method('getPrimaryCompanyByLeadId')
            ->willReturn(
                [
                    'id'             => 1,
                    'companyname'    => 'Doe Corp',
                    'companycountry' => 'India',
                    'companywebsite' => 'https://www.doe.corp',
                    'is_primary'     => true,
                ]
            );

        $this->pageTokenHelper
            ->method('findPageTokens')
            ->willReturn([]);
        $this->assetTokenHelper
            ->method('findAssetTokens')
            ->willReturn([]);
        $this->formTokenHelper
            ->method('findFormTokens')
            ->willReturn([]);
        $this->focusTokenHelper
            ->method('findFocusTokens')
            ->willReturn([]);

        $this->trackableModel
            ->method('parseContentForTrackables')
            ->willReturn([
                $content,
                [],
            ]);

        $dwc = new DynamicContent();
        $dwc->setContent($content);

        $this->dynamicContentModel
            ->expects($this->once())
            ->method('getEntity')
            ->willReturn($dwc);

        $event->expects($this->once())
            ->method('setContent')
            ->with($expected);

        $this->subscriber->onTokenReplacement($event);
    }
}
