<?php

declare(strict_types=1);

namespace MauticPlugin\GrapesJsBuilderBundle\Tests\Unit\EventSubscriber;

use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\EmailBundle\EventListener\EmailSubscriber;
use MauticPlugin\GrapesJsBuilderBundle\EventSubscriber\EmailPreviewSubscriber;
use MauticPlugin\GrapesJsBuilderBundle\Integration\Config;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class EmailPreviewSubscriberTest extends TestCase
{
    private Config&MockObject $config;

    private EmailPreviewSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->config     = $this->createMock(Config::class);
        $this->subscriber = new EmailPreviewSubscriber($this->config);
    }

    public function testConvertedMjmlPreviewAllowsPreheaderInjection(): void
    {
        $this->config->method('isPublished')->willReturn(true);

        $preheaderText = 'Short preview summary';
        $email         = new Email();
        $email->setPreheaderText($preheaderText);

        $mjml = '<mjml><mj-body><mj-section><mj-column><mj-text>Preview body</mj-text></mj-column></mj-section></mj-body></mjml>';
        $event = new EmailSendEvent(null, [
            'content' => $mjml,
            'email'   => $email,
            'source'  => ['publicPreview' => true],
        ]);

        $this->subscriber->convertPublicMjmlPreview($event);

        $convertedHtml = $event->getContent(true);
        $this->assertStringNotContainsString('<mjml>', $convertedHtml);
        $this->assertMatchesRegularExpression('/(<body[^>]*>)/i', $convertedHtml);

        $preheaderMarkup = EmailSubscriber::PREHEADER_HTML_ELEMENT_BEFORE
            .$preheaderText
            .EmailSubscriber::PREHEADER_HTML_ELEMENT_AFTER;
        preg_match('/(<body[^>]*>)/i', $convertedHtml, $bodyMatch);
        $htmlWithPreheader = str_ireplace($bodyMatch[0], $bodyMatch[0]."\n".$preheaderMarkup, $convertedHtml);

        $this->assertStringContainsString($preheaderText, $htmlWithPreheader);
    }

    public function testConvertsPublicMjmlPreviewToHtml(): void
    {
        $this->config->method('isPublished')->willReturn(true);

        $mjml = '<mjml><mj-body><mj-section><mj-column><mj-text>Preview</mj-text></mj-column></mj-section></mj-body></mjml>';
        $event = new EmailSendEvent(null, [
            'content' => $mjml,
            'source'  => ['publicPreview' => true],
        ]);

        $this->subscriber->convertPublicMjmlPreview($event);

        $this->assertStringNotContainsString('<mjml>', $event->getContent(true));
        $this->assertStringContainsString('Preview', $event->getContent(true));
    }

    public function testDoesNotConvertWhenNotPublicPreview(): void
    {
        $this->config->method('isPublished')->willReturn(true);

        $mjml  = '<mjml><mj-body></mj-body></mjml>';
        $event = new EmailSendEvent(null, ['content' => $mjml]);

        $this->subscriber->convertPublicMjmlPreview($event);

        $this->assertSame($mjml, $event->getContent(true));
    }

    public function testDoesNotConvertHtmlContent(): void
    {
        $this->config->method('isPublished')->willReturn(true);

        $html  = '<html><body>Hello</body></html>';
        $event = new EmailSendEvent(null, [
            'content' => $html,
            'source'  => ['publicPreview' => true],
        ]);

        $this->subscriber->convertPublicMjmlPreview($event);

        $this->assertSame($html, $event->getContent(true));
    }

    public function testDoesNotConvertWhenPluginIsUnpublished(): void
    {
        $this->config->method('isPublished')->willReturn(false);

        $mjml  = '<mjml><mj-body></mj-body></mjml>';
        $event = new EmailSendEvent(null, [
            'content' => $mjml,
            'source'  => ['publicPreview' => true],
        ]);

        $this->subscriber->convertPublicMjmlPreview($event);

        $this->assertSame($mjml, $event->getContent(true));
    }
}
