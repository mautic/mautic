<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Twig;

use Mautic\CoreBundle\Form\Type\ButtonGroupType;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bridge\Twig\Form\TwigRendererEngine;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\Forms;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\RuntimeLoader\FactoryRuntimeLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

final class BootstrapMarkupTest extends TestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        $loader = new FilesystemLoader(__DIR__.'/../../../Resources/views');
        $loader->addPath(__DIR__.'/../../../Resources/views', 'MauticCore');
        $loader->addPath(dirname(new \ReflectionClass(FormExtension::class)->getFileName(), 2).'/Resources/views/Form');
        $this->twig = new Environment($loader, ['autoescape' => 'html']);
        $this->twig->addExtension(new TranslationExtension());
        $this->twig->addExtension(new FormExtension());
        $this->twig->addFilter(new TwigFilter('purify', static fn (string $value): string => $value));
        $this->twig->addTest(new TwigTest('numeric', is_numeric(...)));
        $this->twig->addTest(new TwigTest('string', is_string(...)));
        $this->twig->addFunction(new TwigFunction('formFieldFormatList', static fn (): string => ''));
        $renderer = new FormRenderer(new TwigRendererEngine(['form_div_layout.html.twig', 'FormTheme/mautic_form_layout.html.twig'], $this->twig));
        $this->twig->addRuntimeLoader(new FactoryRuntimeLoader([FormRenderer::class => static fn (): FormRenderer => $renderer]));
    }

    public function testTabsRenderNativeSelectionAndFadeState(): void
    {
        $html = $this->twig->render('Helper/nav_tabs.html.twig', [
            'tabs' => [
                ['id' => 'first', 'title' => 'first', 'content' => 'first content'],
                ['id' => 'second', 'title' => 'second', 'content' => 'second content'],
            ],
        ]);
        $crawler = new Crawler($html);

        $this->assertCount(2, $crawler->filter('.nav-link[data-bs-toggle="tab"]'));
        $this->assertSame('#first', $crawler->filter('.nav-link.active')->attr('href'));
        $this->assertSame('true', $crawler->filter('.nav-link.active')->attr('aria-selected'));
        $this->assertSame('first', $crawler->filter('.tab-pane.active.show')->attr('id'));
        $this->assertCount(0, $crawler->filter('[data-toggle], .tab-pane.in'));
    }

    public function testTabsHelperIgnoresRemovedVerticalLayoutOptions(): void
    {
        $context = [
            'tabs' => [
                ['id' => 'first', 'name' => 'First', 'content' => 'first content', 'active' => true],
            ],
            'button' => [
                'id' => 'add-tab',
                'icon' => 'ri-add-line',
                'text' => 'Add tab',
                'attr' => '',
                'extra' => '',
            ],
        ];
        $defaultHtml = $this->twig->render('Helper/tabs.html.twig', $context);
        $html = $this->twig->render('Helper/tabs.html.twig', $context + ['vertical' => 'left', 'verticalTabColWidth' => 4]);
        $crawler = new Crawler($html);

        $this->assertSame($defaultHtml, $html);
        $this->assertCount(1, $crawler->filter('.nav-tabs.tabs-horizontal'));
        $this->assertCount(1, $crawler->filter('.tab-button'));
        $this->assertSame('first', $crawler->filter('.tab-pane.active.show')->attr('id'));
    }

    public function testButtonGroupUsesSiblingInputsAndLabelsWithoutJavascript(): void
    {
        $form = Forms::createFormFactory()->createNamed('direction', ButtonGroupType::class, 'outgoing', [
            'choices' => ['Incoming' => 'incoming', 'Outgoing' => 'outgoing'],
        ]);
        $html = $this->twig->createTemplate('{{ form_widget(form) }}')->render(['form' => $form->createView()]);
        $crawler = new Crawler($html);

        $this->assertCount(2, $crawler->filter('input.btn-check + label.btn'));
        $this->assertSame('outgoing', $crawler->filter('input.btn-check:checked')->attr('value'));
        $this->assertSame('direction_1', $crawler->filter('input.btn-check:checked + label')->attr('for'));
        $this->assertCount(0, $crawler->filter('[data-toggle="buttons"], label input'));
    }

    public function testDisabledButtonGroupRetainsDisabledInputs(): void
    {
        $form = Forms::createFormFactory()->createNamed('direction', ButtonGroupType::class, 'outgoing', [
            'choices' => ['Incoming' => 'incoming', 'Outgoing' => 'outgoing'],
            'disabled' => true,
        ]);
        $html = $this->twig->createTemplate('{{ form_widget(form) }}')->render(['form' => $form->createView()]);

        $this->assertCount(2, new Crawler($html)->filter('input.btn-check:disabled + label.btn'));
    }

    public function testComponentOptionsRenderNativeAttributes(): void
    {
        $html = $this->twig->render('@MauticCore/Components/button.html.twig', ['buttons' => [[
            'id'         => 'show-preview',
            'type'       => 'button',
            'label'      => 'Show preview',
            'renderIcon' => 'ri-eye-line',
            'className'  => 'preview-action',
            'iconOnly'   => true,
            'attributes' => ['data-bs-toggle' => 'modal'],
        ]]]);

        $button = new Crawler($html)->filter('button#show-preview.preview-action.btn--icon-only[aria-label="Show preview"]');
        $this->assertSame('button', $button->attr('type'));
        $this->assertSame('modal', $button->attr('data-bs-toggle'));
        $this->assertCount(1, $button->filter('i.ri-eye-line'));
        $this->assertCount(0, $button->filter('span'));
    }

    public function testTagRendersAnAnchorOnlyWithADestination(): void
    {
        $html = $this->twig->render('@MauticCore/Components/tag.html.twig', ['tags' => [
            ['id' => 'linked-tag', 'label' => 'Linked', 'href' => '/tags/1', 'className' => ['extra-class']],
            ['id' => 'static-tag', 'label' => 'Static', 'href' => null],
        ]]);

        $crawler = new Crawler($html);
        $this->assertSame('/tags/1', $crawler->filter('a#linked-tag.extra-class')->attr('href'));
        $this->assertCount(1, $crawler->filter('div#static-tag:not([href])'));
    }

    public function testCodeSnippetDisplaysAndCopiesTheSameLiteralText(): void
    {
        $text = "{\"enabled\": true}\n  <p>A &amp; B</p>";

        foreach (['inline', 'single', 'multi'] as $variant) {
            $html = $this->twig->render('@MauticCore/Components/code-snippet.html.twig', [
                'variant' => $variant,
                'text'    => $text,
            ]);

            $crawler = new Crawler($html);
            $this->assertSame($text, trim($crawler->filter('.code-snippet__code')->text('', false)));
            $this->assertSame($text, $crawler->filter('[data-copy]')->attr('data-copy'));
        }
    }
}
