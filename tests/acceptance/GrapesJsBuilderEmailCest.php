<?php

declare(strict_types=1);

use Codeception\Attribute\Examples;
use Codeception\Example;
use Facebook\WebDriver\WebDriverKeys;
use Page\Acceptance\EmailsPage;
use Step\Acceptance\SegmentStep;

final class GrapesJsBuilderEmailCest
{
    private const EDITED_CONTENT = 'GrapesJS email recovery content';
    private const EMAIL_FORM = 'form[name="emailform"]';
    private const VALIDATION_MODAL_BODY = '.gjs-mdl-dialog .panel-body';
    private const ACTIVE_BUILDER = '.builder.builder-active';
    private const EDITABLE_CONTENT = '[contenteditable="true"]';

    public function _before(AcceptanceTester $I): void
    {
        $I->login();
    }

    public function emailContentSurvivesValidationErrorAndRecovery(AcceptanceTester $I, SegmentStep $segment): void
    {
        $segmentName = 'Issue 17552 '.date('YmdHis');
        $emailName   = 'Issue 17552 recovery '.date('YmdHis');

        $segment->createAContactSegment($segmentName);
        $I->waitForElementNotVisible('form[name="leadlist"]', AcceptanceTester::TIMEOUT);

        $I->amOnPage('/s/emails/new');
        $I->waitForElementVisible(EmailsPage::SELECT_SEGMENT_EMAIL, AcceptanceTester::TIMEOUT);
        $I->click(EmailsPage::SELECT_SEGMENT_EMAIL);
        $I->waitForElementVisible(self::EMAIL_FORM, AcceptanceTester::TIMEOUT);
        $I->fillField(EmailsPage::SUBJECT_FIELD, $emailName);
        $I->fillField('emailform[name]', $emailName);
        $this->selectConflictingSegments($I, $segmentName);

        $this->openBuilder($I);
        $this->editCanvasText($I);

        $I->click('#btn-views-apply');
        $I->waitForElementVisible(self::VALIDATION_MODAL_BODY, AcceptanceTester::TIMEOUT);
        $I->see('excludedLists: The same segment cannot be excluded and included in the same time.', self::VALIDATION_MODAL_BODY);
        $I->see(
            'Your builder content is preserved in this form, but has not been saved. Close the builder, correct the form errors, and save again.',
            self::VALIDATION_MODAL_BODY
        );

        $I->click('.gjs-mdl-dialog .panel-footer button');
        $I->waitForElementNotVisible('.gjs-mdl-dialog', AcceptanceTester::TIMEOUT);
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);
        $html = (string) $I->executeJS("return document.querySelector('textarea.builder-html').value;");
        $I->assertStringContainsString(self::EDITED_CONTENT, $html);

        $I->executeJS(
            <<<'JS'
mQuery('#emailform_excludedLists')
    .val([])
    .trigger('change')
    .trigger('chosen:updated');
JS
        );
        $I->click(EmailsPage::SAVE_AND_CLOSE);
        $I->waitForText($emailName, AcceptanceTester::TIMEOUT, 'h1.page-header-title');
        $I->waitForElementClickable(EmailsPage::EDIT_BUTTON, AcceptanceTester::TIMEOUT);
        $I->click(EmailsPage::EDIT_BUTTON);
        $I->waitForElementVisible(self::EMAIL_FORM, AcceptanceTester::TIMEOUT);
        $I->reloadPage();
        $I->waitForElementVisible(self::EMAIL_FORM, AcceptanceTester::TIMEOUT);
        $html = (string) $I->executeJS("return document.querySelector('textarea.builder-html').value;");
        $I->assertStringContainsString(self::EDITED_CONTENT, $html);

        $this->openBuilder($I);
        $this->waitForCanvasContent($I);
        $I->switchToIFrame('iframe.gjs-frame');
        $I->see(self::EDITED_CONTENT);
        $I->switchToIFrame();
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);
    }

    public function pastedParagraphsKeepTheSameFontFamily(AcceptanceTester $I): void
    {
        $this->openFontPasteEditor($I);

        $pasteDispatched = $this->pasteCanvasHtml(
            $I,
            '<p>Hello from ChatGPT</p><p style="font-family: Arial;">This is the first body paragraph.</p><p style="font-family: Arial;">This is the second body paragraph.</p>'
        );
        $I->assertTrue($pasteDispatched);
        $I->waitForJS(
            <<<'JS'
const families = Array.from(document.querySelectorAll('[contenteditable="true"] > p'))
    .map((paragraph) => paragraph.style.fontFamily);

return families.length === 3 && families.every((family) => family === 'Arial');
JS,
            AcceptanceTester::TIMEOUT
        );
        $families = $I->executeJS(
            "return Array.from(document.querySelectorAll('[contenteditable=\"true\"] > p')).map((paragraph) => paragraph.style.fontFamily);"
        );
        $I->assertSame(['Arial', 'Arial', 'Arial'], $families);
        $I->switchToIFrame();
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);

        $savedHtml = (string) $I->executeJS("return document.querySelector('textarea.builder-html').value;");
        $document = new DOMDocument();
        $document->loadHTML($savedHtml, LIBXML_NOERROR | LIBXML_NOWARNING);
        $paragraphs = [];
        foreach ($document->getElementsByTagName('p') as $paragraph) {
            $paragraphs[trim($paragraph->textContent)] = $paragraph->getAttribute('style');
        }
        foreach (['Hello from ChatGPT', 'This is the first body paragraph.', 'This is the second body paragraph.'] as $text) {
            $I->assertArrayHasKey($text, $paragraphs);
            $I->assertMatchesRegularExpression('/font-family:\s*Arial/i', $paragraphs[$text]);
        }
    }

    public function pastedMixedHeadingAndInlineFontFamiliesArePreserved(AcceptanceTester $I): void
    {
        $this->openFontPasteEditor($I);
        $I->assertTrue($this->pasteCanvasHtml(
            $I,
            '<p>First</p><h2 style="font-family: Times New Roman"><span style="font-family: Arial">Second</span></h2>'
        ));
        $I->waitForJS(
            "return document.querySelector('[contenteditable=\"true\"] > h2')?.textContent === 'Second';",
            AcceptanceTester::TIMEOUT
        );
        $families = $I->executeJS(
            <<<'JS'
const editable = document.querySelector('[contenteditable="true"]');
return [
    editable.querySelector('p').style.fontFamily,
    editable.querySelector('h2').style.fontFamily,
    editable.querySelector('h2 span').style.fontFamily,
];
JS
        );
        $I->assertSame('', $families[0]);
        $I->assertStringContainsString('Times New Roman', $families[1]);
        $I->assertSame('Arial', $families[2]);
        $I->switchToIFrame();
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);

        $savedHtml = (string) $I->executeJS("return document.querySelector('textarea.builder-html').value;");
        $I->assertSame(1, preg_match('/<p\b([^>]*)>First<\/p>/', $savedHtml, $firstParagraph));
        $I->assertDoesNotMatchRegularExpression('/font-family:\s*Arial\s*(?:;|["\'])/i', $firstParagraph[1]);
    }

    public function unformattedPasteDoesNotPropagateTheDestinationFont(AcceptanceTester $I): void
    {
        $this->openFontPasteEditor($I);
        $I->executeJS(<<<'JS'
const editor = window.grapesjsCkeditorData.editor;
editor.setData('<p style="font-family:Georgia">Existing</p>');
editor.model.change(writer => writer.setSelection(editor.model.document.getRoot().getChild(0), 'end'));
const data = new DataTransfer();
data.setData('text/html', '<p>First</p><p>Second</p><p>Third</p>');
editor.ui.getEditableElement().dispatchEvent(new ClipboardEvent('paste', {clipboardData:data, bubbles:true, cancelable:true}));
JS);
        $I->waitForJS("return document.querySelectorAll('[contenteditable=\"true\"] > p').length === 3;", AcceptanceTester::TIMEOUT);
        $families = $I->executeJS("return Array.from(document.querySelectorAll('[contenteditable=\"true\"] > p')).map(node => node.style.fontFamily);");
        $I->assertSame(['Georgia', '', ''], $families);
        $I->switchToIFrame();
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);
        $savedFamilies = $I->executeJS(<<<'JS'
const doc = new DOMParser().parseFromString(document.querySelector('textarea.builder-html').value, 'text/html');
return Array.from(doc.querySelectorAll('p')).filter(node => ['Second', 'Third'].includes(node.textContent)).map(node => node.style.fontFamily);
JS);
        $I->assertSame(['', ''], $savedFamilies);
    }

    #[Examples(offset: 2)]
    #[Examples(offset: 5)]
    public function pastedFontDoesNotRestyleSurvivingText(AcceptanceTester $I, Example $example): void
    {
        $this->openFontPasteEditor($I);
        $I->executeJS(<<<'JS'
const editor = window.grapesjsCkeditorData.editor;
editor.setData('<p>Intro</p>');
editor.model.change(writer => writer.setSelection(editor.model.document.getRoot().getChild(0), arguments[0]));
JS, [$example['offset']]);
        $I->assertTrue($this->pasteCanvasHtml($I, '<p>First</p><h2 style="font-family:Arial">Second</h2><p style="font-family:Arial">Third</p>', false));
        $I->waitForJS("return document.querySelector('[contenteditable=\"true\"] > h2')?.textContent === 'Second';", AcceptanceTester::TIMEOUT);
        $html = (string) $I->executeJS('return window.grapesjsCkeditorData.editor.getData();');
        $I->switchToIFrame();
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);
        $savedHtml = (string) $I->executeJS("return document.querySelector('textarea.builder-html').value;");
        foreach ([$html, $savedHtml] as $content) {
            $document = new DOMDocument();
            $document->loadHTML($content, LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $first = $xpath->query('//p[contains(., "First")]');
            $I->assertSame(1, $first->length);
            $blocks = $xpath->query('self::p | following-sibling::*[position() <= 2]', $first->item(0));
            $expected = 2 === $example['offset'] ? ['InFirst', 'Second', 'Thirdtro'] : ['IntroFirst', 'Second', 'Third'];
            $I->assertSame($expected, array_map(static fn (DOMNode $node): string => trim($node->textContent), iterator_to_array($blocks)));
            $I->assertSame(0, $xpath->query('//p[contains(., "First") or contains(., "Third")]/descendant-or-self::*[contains(@style, "font-family")][contains(., "Intro") or contains(., "In") or contains(., "tro")]')->length);
            foreach (['First', 'Second', 'Third'] as $index => $text) {
                $nodes = $xpath->query('.//text()[normalize-space(.)="'.$text.'"]', $blocks->item($index));
                $I->assertSame(1, $nodes->length);
                $element = $nodes->item(0)->parentNode;
                $family = '';
                while ($element instanceof DOMElement) {
                    if (preg_match('/(?:^|;)\s*font-family:\s*([^;]+)/i', $element->getAttribute('style'), $match)) {
                        $family = trim(preg_replace('/!\s*important\s*$/i', '', $match[1]), " \"'");
                        break;
                    }
                    if ($element === $blocks->item($index)) {
                        break;
                    }
                    $element = $element->parentNode;
                }
                $I->assertSame('Arial', $family, 'Expected Arial on the authored '.$text.' run');
            }
        }
    }

    public function pastedMixedPrioritiesStillUseOneFontFamily(AcceptanceTester $I): void
    {
        $this->openFontPasteEditor($I);
        $I->assertTrue($this->pasteCanvasHtml($I, '<p>First</p><h2 style="font-family:Arial !important">Second</h2><p style="font-family:Arial">Third</p>'));
        $I->waitForJS("return document.querySelector('[contenteditable=\"true\"] > h2')?.textContent === 'Second';", AcceptanceTester::TIMEOUT);
        $html = (string) $I->executeJS('return window.grapesjsCkeditorData.editor.getData();');
        $I->switchToIFrame();
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);
        $savedHtml = (string) $I->executeJS("return document.querySelector('textarea.builder-html').value;");
        foreach ([$html, $savedHtml] as $content) {
            $document = new DOMDocument();
            $document->loadHTML($content, LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            foreach (['First', 'Second', 'Third'] as $text) {
                $nodes = $xpath->query('//*[self::p or self::h2][text()="'.$text.'"]');
                $I->assertSame(1, $nodes->length);
                $I->assertMatchesRegularExpression('/font-family:\s*Arial/i', $nodes->item(0)->getAttribute('style'));
            }
            $I->assertStringContainsString('!important', str_replace(' ', '', $xpath->query('//h2[text()="Second"]')->item(0)->getAttribute('style')));
            $I->assertStringNotContainsString('!important', str_replace(' ', '', $xpath->query('//p[text()="Third"]')->item(0)->getAttribute('style')));
        }
    }

    #[Examples(tag: 'p')]
    #[Examples(tag: 'h2')]
    public function quotedFontNamesPreserveInternalSpaces(AcceptanceTester $I, Example $example): void
    {
        $this->openFontPasteEditor($I);
        $tag = $example['tag'];
        $I->assertTrue($this->pasteCanvasHtml($I, '<p>First</p><'.$tag.' style="font-family:&quot;Sales  Snap&quot;">Second</'.$tag.'><p style="font-family:&quot;Sales Snap&quot;">Third</p>'));
        $I->waitForJS("return document.querySelectorAll('[contenteditable=\"true\"] > p, [contenteditable=\"true\"] > h2').length === 3;", AcceptanceTester::TIMEOUT);
        $html = (string) $I->executeJS('return window.grapesjsCkeditorData.editor.getData();');
        $I->switchToIFrame();
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);
        $savedHtml = (string) $I->executeJS("return document.querySelector('textarea.builder-html').value;");
        foreach ([$html, $savedHtml] as $content) {
            $document = new DOMDocument();
            $document->loadHTML($content, LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            $first = $xpath->query('//p[text()="First"]')->item(0);
            $I->assertStringNotContainsString('font-family', $first->getAttribute('style'));
            $I->assertStringContainsString('Sales  Snap', $xpath->query('//*[self::p or self::h2][text()="Second"]')->item(0)->getAttribute('style'));
            $I->assertStringContainsString('Sales Snap', $xpath->query('//p[text()="Third"]')->item(0)->getAttribute('style'));
        }
    }

    public function fontNameWithLiteralQuotesSurvivesExport(AcceptanceTester $I): void
    {
        $this->openFontPasteEditor($I);
        $I->assertTrue($this->pasteCanvasHtml($I, '<p style="font-family:\'Studio &quot;Display&quot;\', Arial">Quoted family</p>'));
        $I->waitForJS("return document.querySelector('[contenteditable=\"true\"]')?.textContent === 'Quoted family';", AcceptanceTester::TIMEOUT);
        $liveHtml = (string) $I->executeJS('return window.grapesjsCkeditorData.editor.getData();');
        $I->switchToIFrame();
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);
        $savedHtml = (string) $I->executeJS("return document.querySelector('textarea.builder-html').value;");
        foreach ([$liveHtml, $savedHtml] as $content) {
            $font = $I->executeJS(<<<'JS'
const expected = document.createElement('span');
expected.style.fontFamily = `'Studio "Display"', Arial`;
const doc = new DOMParser().parseFromString(arguments[0], 'text/html');
const authored = [...doc.querySelectorAll('p')].find((node) => node.textContent === 'Quoted family');
return {expected: expected.style.fontFamily, actual: authored?.style.fontFamily};
JS, [$content]);
            $I->assertNotEmpty($font['expected']);
            $I->assertSame($font['expected'], $font['actual']);
        }
    }

    public function pastedGeneralHtmlSupportLinkFontPreventsPropagation(AcceptanceTester $I): void
    {
        $this->openFontPasteEditor($I);
        $I->assertTrue($this->pasteCanvasHtml($I, '<p>First</p><h2><span style="font-family:Arial">Second</span><a href="https://example.invalid" style="font-family:Georgia">Link</a></h2>'));
        $I->waitForJS("return document.querySelector('[contenteditable=\"true\"] > h2 a')?.textContent === 'Link';", AcceptanceTester::TIMEOUT);
        $families = $I->executeJS(<<<'JS'
const editable = document.querySelector('[contenteditable="true"]');
return [editable.querySelector('p').style.fontFamily, editable.querySelector('h2 span[style*="font-family"]').style.fontFamily, editable.querySelector('h2 a').style.fontFamily];
JS);
        $I->assertSame(['', 'Arial', 'Georgia'], $families);
        $I->switchToIFrame();
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);
        $firstFamily = $I->executeJS(<<<'JS'
const doc = new DOMParser().parseFromString(document.querySelector('textarea.builder-html').value, 'text/html');
return Array.from(doc.querySelectorAll('p')).find(node => node.textContent === 'First')?.style.fontFamily;
JS);
        $I->assertSame('', $firstFamily);
    }

    public function pastedHeadingsKeepTheSameFontFamily(AcceptanceTester $I): void
    {
        $this->openFontPasteEditor($I);
        $I->assertTrue($this->pasteCanvasHtml(
            $I,
            '<h2>First</h2><h3 style="font-family:Arial !important">Second</h3>'
        ));
        $I->waitForJS(
            <<<'JS'
const headings = Array.from(document.querySelectorAll('[contenteditable="true"] > h2, [contenteditable="true"] > h3'));
return headings.length === 2 && headings.every((heading) => heading.style.fontFamily === 'Arial');
JS,
            AcceptanceTester::TIMEOUT
        );
        $priorities = $I->executeJS(
            "return Array.from(document.querySelectorAll('[contenteditable=\"true\"] > h2, [contenteditable=\"true\"] > h3')).map((heading) => heading.style.getPropertyPriority('font-family'));"
        );
        $I->assertSame(['important', 'important'], $priorities);
        $I->switchToIFrame();
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);

        $savedHtml = (string) $I->executeJS("return document.querySelector('textarea.builder-html').value;");
        $I->assertSame(2, preg_match_all('/<h[23]\\b[^>]*font-family:\\s*Arial\\s*!\\s*important/i', $savedHtml));
    }

    public function pastedHeadingCssWideFontKeywordIsNotPropagated(AcceptanceTester $I): void
    {
        $this->openFontPasteEditor($I);
        $I->assertTrue($this->pasteCanvasHtml(
            $I,
            '<h2>First</h2><h3 style="font-family:initial !important">Second</h3>'
        ));
        $I->waitForJS(
            "return document.querySelector('[contenteditable=\"true\"] > h3')?.textContent === 'Second';",
            AcceptanceTester::TIMEOUT
        );
        $families = $I->executeJS(
            "return Array.from(document.querySelectorAll('[contenteditable=\"true\"] > h2, [contenteditable=\"true\"] > h3')).map((heading) => heading.style.fontFamily);"
        );
        $I->assertSame(['', 'initial'], $families);
        $I->switchToIFrame();
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);

        $savedHtml = (string) $I->executeJS("return document.querySelector('textarea.builder-html').value;");
        $I->assertSame(1, preg_match('/<h2\b([^>]*)>First<\/h2>/', $savedHtml, $firstHeading));
        $I->assertDoesNotMatchRegularExpression('/font-family:\s*initial\s*(?:;|["\'])/i', $firstHeading[1]);
    }

    #[Examples(keyword: 'initial', siblingTag: 'h2')]
    #[Examples(keyword: 'inherit', siblingTag: 'h2')]
    #[Examples(keyword: 'unset', siblingTag: 'h2')]
    #[Examples(keyword: 'revert', siblingTag: 'h2')]
    #[Examples(keyword: 'revert-layer', siblingTag: 'h2')]
    #[Examples(keyword: 'initial', siblingTag: 'h3')]
    #[Examples(keyword: 'inherit', siblingTag: 'h3')]
    #[Examples(keyword: 'unset', siblingTag: 'h3')]
    #[Examples(keyword: 'revert', siblingTag: 'h3')]
    #[Examples(keyword: 'revert-layer', siblingTag: 'h3')]
    public function pastedExplicitCssWideDeclarationsArePreserved(AcceptanceTester $I, Example $example): void
    {
        $this->openFontPasteEditor($I);
        $keyword = (string) $example['keyword'];
        $siblingTag = (string) $example['siblingTag'];
        $I->assertTrue($this->pasteCanvasHtml(
            $I,
            "<h2 style=\"font-family:{$keyword} !important\">Reset</h2><{$siblingTag}>Missing</{$siblingTag}><{$siblingTag} style=\"font-family:Arial !important\">Source</{$siblingTag}>"
        ));
        $I->waitForJS(
            "return document.querySelectorAll('[contenteditable=\"true\"] > h2, [contenteditable=\"true\"] > h3').length === 3;",
            AcceptanceTester::TIMEOUT
        );
        $families = $I->executeJS(
            "return Array.from(document.querySelectorAll('[contenteditable=\"true\"] > h2, [contenteditable=\"true\"] > h3')).map(heading => heading.style.fontFamily);"
        );
        $I->assertSame([$keyword, 'Arial', 'Arial'], $families);
        $priorities = $I->executeJS(
            "return Array.from(document.querySelectorAll('[contenteditable=\"true\"] > h2, [contenteditable=\"true\"] > h3')).map(heading => heading.style.getPropertyPriority('font-family'));"
        );
        $I->assertSame(['important', 'important', 'important'], $priorities);

        $I->switchToIFrame();
        $I->click('.gjs-pn-btn[title="Close"]');
        $I->waitForElementNotVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);
        $savedDeclarations = $I->executeJS(<<<'JS'
const saved = new DOMParser().parseFromString(document.querySelector('textarea.builder-html').value, 'text/html');
return [...saved.querySelectorAll('h2, h3')].filter(heading => ['Reset', 'Missing', 'Source'].includes(heading.textContent.trim())).map(heading => ({family: heading.style.fontFamily, priority: heading.style.getPropertyPriority('font-family')}));
JS
        );
        $I->assertSame([
            ['family' => $keyword, 'priority' => 'important'],
            ['family' => 'Arial', 'priority' => 'important'],
            ['family' => 'Arial', 'priority' => 'important'],
        ], $savedDeclarations);
    }

    public function emptyPasteDoesNotNormalizeLaterContent(AcceptanceTester $I): void
    {
        $this->openFontPasteEditor($I);
        $I->executeJS(<<<'JS'
const target = document.querySelector('[contenteditable="true"]');
target.dispatchEvent(new ClipboardEvent('paste', { clipboardData: new DataTransfer(), bubbles: true, cancelable: true }));
JS
        );
        $unchanged = $I->executeJS(<<<'JS'
const editor = window.grapesjsCkeditorData.editor;
editor.setData('<p>Unchanged</p><p><span style="font-family:Arial">Existing</span></p>');
const parsed = new DOMParser().parseFromString(editor.getData(), 'text/html');
return parsed.querySelector('p')?.style.fontFamily === '';
JS
        );
        $I->assertTrue($unchanged);
    }

    public function pastedTableKeepsIndependentCellFonts(AcceptanceTester $I): void
    {
        $this->openFontPasteEditor($I);
        $I->assertTrue($this->pasteCanvasHtml($I, '<table><tbody><tr><td><p><span style="font-family:Arial">First</span></p></td><td><p>Second</p></td></tr></tbody></table>'));
        $I->waitForJS(
            <<<'JS'
return document.querySelectorAll('[contenteditable="true"] td').length === 2;
JS,
            AcceptanceTester::TIMEOUT
        );
        $I->assertSame('Arial', $I->executeJS("return document.querySelector('[contenteditable=\"true\"] td span[style*=\"font-family\"]')?.style.fontFamily || '';"));
        $I->assertTrue($I->executeJS(<<<'JS'
const cell = document.querySelectorAll('[contenteditable="true"] td')[1];
return !cell.style.fontFamily && [...cell.querySelectorAll('[style]')].every(node => !node.style.fontFamily);
JS
        ));
    }

    public function pastedListKeepsIndependentItemFonts(AcceptanceTester $I): void
    {
        $this->openFontPasteEditor($I);
        $I->assertTrue($this->pasteCanvasHtml($I, '<ul><li><p><span style="font-family:Arial">First</span></p></li><li><p>Second</p></li></ul>'));
        $I->waitForJS(
            <<<'JS'
return document.querySelectorAll('[contenteditable="true"] li').length === 2;
JS,
            AcceptanceTester::TIMEOUT
        );
        $I->assertSame('Arial', $I->executeJS("return document.querySelector('[contenteditable=\"true\"] li span[style*=\"font-family\"]')?.style.fontFamily || '';"));
        $I->assertTrue($I->executeJS(<<<'JS'
const item = document.querySelectorAll('[contenteditable="true"] li')[1];
return !item.style.fontFamily && [...item.querySelectorAll('[style]')].every(node => !node.style.fontFamily);
JS
        ));
    }

    private function openFontPasteEditor(AcceptanceTester $I): void
    {
        $emailName = 'Issue 18543 font paste '.date('YmdHis');

        $I->amOnPage('/s/emails/new');
        $I->waitForElementVisible(EmailsPage::SELECT_TRIGGERED_EMAIL, AcceptanceTester::TIMEOUT);
        $I->click(EmailsPage::SELECT_TRIGGERED_EMAIL);
        $I->waitForElementVisible(self::EMAIL_FORM, AcceptanceTester::TIMEOUT);
        $I->fillField(EmailsPage::SUBJECT_FIELD, $emailName);
        $I->fillField('emailform[name]', $emailName);

        $I->waitForElementClickable('.theme-list [data-theme="brienz"]', AcceptanceTester::TIMEOUT);
        $I->click('.theme-list [data-theme="brienz"]');
        $I->waitForJS(
            "return document.querySelector('#emailform_template').value === 'brienz';",
            AcceptanceTester::TIMEOUT
        );

        $I->waitForJS('return mQuery.active === 0;', AcceptanceTester::TIMEOUT);
        $I->waitForJS(
            "return Boolean(document.querySelector('textarea.builder-mjml')?.value || document.querySelector('textarea.builder-html')?.value);",
            AcceptanceTester::TIMEOUT
        );

        $this->openBuilder($I);
        $this->waitForCanvasContent($I);
        $I->switchToIFrame('iframe.gjs-frame');
        $I->waitForJS(
            'return Boolean(window.CKEDITOR?.ClassicEditor || window.ClassicEditor);',
            AcceptanceTester::TIMEOUT
        );
        // Template comment markers are hidden canvas nodes, not editable text.
        $I->doubleClick('[data-gjs-type="mj-text"]');
        $I->waitForElementVisible(self::EDITABLE_CONTENT, AcceptanceTester::TIMEOUT);
        $I->waitForJS(
            'return Boolean(window.grapesjsCkeditorData?.editor);',
            AcceptanceTester::TIMEOUT
        );
    }

    private function pasteCanvasHtml(AcceptanceTester $I, string $html, bool $replaceSelection = true): bool
    {
        return (bool) $I->executeJS(
            <<<'JS'
const html = arguments[0];
const target = document.querySelector('[contenteditable="true"]');
if (!target) {
    return false;
}

if (arguments[1]) {
target.focus();
const range = document.createRange();
range.selectNodeContents(target);
const selection = window.getSelection();
selection.removeAllRanges();
selection.addRange(range);
const editor = window.grapesjsCkeditorData.editor;
editor.model.change((writer) => writer.setSelection(editor.model.document.getRoot(), 'in'));
}

const data = new DataTransfer();
data.setData('text/html', html);
const plainText = document.createElement('div');
plainText.innerHTML = html;
data.setData('text/plain', plainText.textContent);
target.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));

return true;
JS,
            [$html, $replaceSelection]
        );
    }

    private function editCanvasText(AcceptanceTester $I): void
    {
        $this->waitForCanvasContent($I);
        $I->switchToIFrame('iframe.gjs-frame');
        $I->doubleClick('(//*[normalize-space(text()) and not(self::script) and not(self::style) and not(self::html) and not(self::head) and not(self::body)])[1]');
        $I->waitForElementVisible(self::EDITABLE_CONTENT, AcceptanceTester::TIMEOUT);
        $I->pressKey(self::EDITABLE_CONTENT, [WebDriverKeys::CONTROL, 'a']);
        $I->pressKey(self::EDITABLE_CONTENT, self::EDITED_CONTENT);
        $I->see(self::EDITED_CONTENT, self::EDITABLE_CONTENT);
        $I->switchToIFrame();
    }

    private function openBuilder(AcceptanceTester $I): void
    {
        $I->waitForJS("return typeof Mautic.launchBuilder === 'function' && Mautic.launchBuilder.toString().includes('builder-active') && document.querySelector('#emailform_buttons_builder') !== null;", AcceptanceTester::TIMEOUT);
        $I->waitForJS("return document.querySelector('#emailform_buttons_builder').disabled === false;", AcceptanceTester::TIMEOUT);
        $I->executeJS("document.querySelector('#emailform_buttons_builder').click();");
        $I->waitForElementVisible(self::ACTIVE_BUILDER, AcceptanceTester::TIMEOUT);
    }

    private function waitForCanvasContent(AcceptanceTester $I): void
    {
        $I->waitForElementVisible('iframe.gjs-frame', AcceptanceTester::TIMEOUT);
        $I->switchToIFrame('iframe.gjs-frame');
        $I->waitForElementVisible('body', AcceptanceTester::TIMEOUT);
        $I->switchToIFrame();
    }

    private function selectConflictingSegments(AcceptanceTester $I, string $segmentName): void
    {
        $segmentFound = $I->executeJS(
            <<<'JS'
const segmentName = arguments[0];
const included = document.querySelector('#emailform_lists');
const excluded = document.querySelector('#emailform_excludedLists');

const option = Array.from(included.options).find(
    (item) => item.text.trim().startsWith(`${segmentName} (`)
);

if (!option) {
    return false;
}

mQuery(included)
    .val([option.value])
    .trigger('change')
    .trigger('chosen:updated');

mQuery(excluded)
    .val([option.value])
    .trigger('change')
    .trigger('chosen:updated');

return true;
JS,
            [$segmentName]
        );

        $I->assertTrue((bool) $segmentFound);
    }
}
