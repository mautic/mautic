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

    public function testMovedAccordionKeepsItsCollapseTargetAndLegacyMacro(): void
    {
        $context = ['items' => [['title' => 'mautic.example.title', 'content' => 'Panel content']]];
        $current = $this->twig->render('@MauticCore/Components/accordion.html.twig', $context);
        $legacy  = $this->twig->render('@MauticCore/Helper/accordion.html.twig', $context);
        $crawler = new Crawler($current);

        $this->assertSame(trim($current), trim($legacy));
        $target = $crawler->filter('button[data-bs-toggle="collapse"]')->attr('data-bs-target');
        $this->assertSame('#collapsemautic_example_title', $target);
        $this->assertSame('Panel content', $crawler->filter($target)->text());

        $macro = $this->twig->createTemplate("{% from '@MauticCore/Helper/accordion.html.twig' import generate_id as legacy %}{% from '@MauticCore/Components/accordion.html.twig' import generate_id %}{{ legacy('mautic.example.title') }}|{{ generate_id('mautic.example.title') }}");
        [$legacyId, $currentId] = explode('|', $macro->render());
        $this->assertSame($currentId, $legacyId);
        $this->assertSame('mautic_example_title', trim($legacyId));
    }

    public function testMovedButtonKeepsItsLinkAndLegacyInclude(): void
    {
        $context = ['buttons' => [['label' => 'Example', 'href' => '/example']]];
        $current = $this->twig->render('@MauticCore/Components/button.html.twig', $context);
        $legacy  = $this->twig->render('@MauticCore/Helper/button.html.twig', $context);
        $link    = new Crawler($current)->filter('a.btn');

        $this->assertSame(trim($current), trim($legacy));
        $this->assertSame('/example', $link->attr('href'));
        $this->assertSame('Example', $link->text());
    }

    public function testMovedTagSupportsBothOptionFormats(): void
    {
        $base    = ['label' => 'Example', 'attributes' => ['id' => 'example', 'class' => ['extra']]];
        $legacy  = $this->twig->render('@MauticCore/Helper/_tag.html.twig', ['tags' => [$base + ['icon' => 'example-icon', 'icon_only' => true]]]);
        $current = $this->twig->render('@MauticCore/Components/tag.html.twig', ['tags' => [$base + ['renderIcon' => 'example-icon', 'iconOnly' => true]]]);

        $this->assertSame(trim($legacy), trim($current));
        $this->assertSame('Example', new Crawler($current)->filter('#example.extra.label-icon i.example-icon[data-bs-toggle="tooltip"]')->attr('title'));

        $html = $this->twig->render('@MauticCore/Components/tag.html.twig', ['tags' => [$base + ['icon' => 'example-icon', 'icon_only' => true, 'iconOnly' => false, 'className' => 'extra-current']]]);
        $tag  = new Crawler($html)->filter('#example.extra.extra-current');

        $this->assertCount(0, $tag->filter('[data-bs-toggle="tooltip"]'));
        $this->assertSame('Example', $tag->text());
    }
}
