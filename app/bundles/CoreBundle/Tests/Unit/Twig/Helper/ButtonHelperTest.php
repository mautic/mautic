<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Twig\Helper;

use Mautic\CoreBundle\Twig\Helper\ButtonHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class ButtonHelperTest extends TestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../../../Resources/views', 'MauticCore');
        $this->twig = new Environment($loader);
        $this->twig->addExtension(new TranslationExtension());
    }

    /**
     * @param array<string, mixed> $button
     */
    private function renderDropdownItem(array $button): string
    {
        $helper = new ButtonHelper($this->twig, new Translator('en'), new EventDispatcher());
        $helper->reset(new Request(), ButtonHelper::LOCATION_PAGE_ACTIONS, ButtonHelper::TYPE_DROPDOWN)->addButton($button);

        return $helper->renderButtons();
    }

    private function openingAnchorTag(string $html): string
    {
        $this->assertMatchesRegularExpression('/<a\b[^>]*>/', $html);
        preg_match('/<a\b[^>]*>/', $html, $matches);

        return $matches[0];
    }

    public function testConfirmItemWithoutButtonClassRendersDropdownItemAsOnlyClassAttribute(): void
    {
        $html = $this->renderDropdownItem([
            'confirm' => [
                'btnText'       => 'Delete',
                'confirmText'   => 'Are you sure?',
                'confirmAction' => '/delete/1',
                'iconClass'     => 'ri-delete-bin-line',
            ],
        ]);

        $anchor = $this->openingAnchorTag($html);
        $this->assertSame(1, substr_count($anchor, 'class="'));
        $this->assertStringContainsString('class="dropdown-item"', $anchor);
        $this->assertStringNotContainsString('btn-ghost', $anchor);
    }

    public function testConfirmItemWithButtonClassStripsButtonClassesInDropdown(): void
    {
        $html = $this->renderDropdownItem([
            'confirm' => [
                'btnText'       => 'Delete',
                'btnClass'      => 'btn btn-danger',
                'confirmText'   => 'Are you sure?',
                'confirmAction' => '/delete/1',
            ],
        ]);

        $anchor = $this->openingAnchorTag($html);
        $this->assertSame(1, substr_count($anchor, 'class="'));
        $this->assertStringContainsString('class="dropdown-item"', $anchor);
    }

    public function testDeleteTemplateItemKeepsDropdownItemClass(): void
    {
        $html = $this->renderDropdownItem([
            'confirm' => [
                'btnText'       => 'Delete',
                'template'      => 'delete',
                'confirmText'   => 'Are you sure?',
                'confirmAction' => '/delete/1',
            ],
        ]);

        $anchor = $this->openingAnchorTag($html);
        $this->assertSame(1, substr_count($anchor, 'class="'));
        $this->assertStringContainsString('dropdown-item', $anchor);
        $this->assertStringContainsString('danger', $anchor);
    }

    public function testPlainDropdownItemKeepsDropdownItemClass(): void
    {
        $html = $this->renderDropdownItem([
            'btnText' => 'Edit',
            'href'    => '/edit/1',
        ]);

        $anchor = $this->openingAnchorTag($html);
        $this->assertSame(1, substr_count($anchor, 'class="'));
        $this->assertStringContainsString('dropdown-item', $anchor);
    }
}
