<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\Tests\Unit\Twig;

use Mautic\MarketplaceBundle\Twig\MarkdownExtension;
use PHPUnit\Framework\TestCase;

final class MarkdownExtensionTest extends TestCase
{
    public function testPlainTextRemovesMarkupAndDecodesEntities(): void
    {
        $extension = new MarkdownExtension();

        $this->assertSame(
            'Manage your leads & more',
            $extension->plainText('## **Manage** your [leads](https://example.com) &amp; more')
        );
    }

    public function testPlainTextCollapsesWhitespace(): void
    {
        $extension = new MarkdownExtension();

        $this->assertSame('First line Second line', $extension->plainText("First line\n\n\nSecond   line"));
    }

    public function testPlainTextKeepsTextWhenItIsNotValidUtf8(): void
    {
        $extension = new MarkdownExtension();

        $this->assertStringContainsString('byte', $extension->plainText("Bad \xB1 byte"));
    }

    public function testPlainTextIsEmptyForBlankInput(): void
    {
        $extension = new MarkdownExtension();

        $this->assertSame('', $extension->plainText('   '));
        $this->assertSame('', $extension->plainText(null));
    }
}
