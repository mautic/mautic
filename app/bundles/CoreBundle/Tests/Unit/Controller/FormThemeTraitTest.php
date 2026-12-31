<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Controller;

use Mautic\CoreBundle\Controller\FormThemeTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Form\TwigRendererEngine;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\Forms;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\RuntimeLoader\FactoryRuntimeLoader;

final class FormThemeTraitTest extends TestCase
{
    use FormThemeTrait;

    public function testReturnedViewIsRenderedWithCustomThemes(): void
    {
        $form = Forms::createFormFactory()
            ->createNamedBuilder('custom', FormType::class)
            ->add('first', TextType::class)
            ->add('second', TextType::class)
            ->add('third', TextType::class)
            ->getForm();

        $twig = new Environment(new ArrayLoader([
            'default.html.twig' => '{% block form_row %}default {{ name }}{% endblock %}',
            'first.html.twig'   => '{% block _custom_first_row %}first theme {{ name }}{% endblock %}',
            'second.html.twig'  => '{% block _custom_second_row %}second theme {{ name }}{% endblock %}',
        ]));

        $formRenderer = new FormRenderer(new TwigRendererEngine(['default.html.twig'], $twig));
        $twig->addRuntimeLoader(new FactoryRuntimeLoader([
            FormRenderer::class => static fn (): FormRenderer => $formRenderer,
        ]));

        $formView = $this->setFormTheme($form, $twig, ['first.html.twig', 'second.html.twig']);

        $this->assertSame('first theme first', $formRenderer->searchAndRenderBlock($formView['first'], 'row'));
        $this->assertSame('second theme second', $formRenderer->searchAndRenderBlock($formView['second'], 'row'));
        $this->assertSame('default third', $formRenderer->searchAndRenderBlock($formView['third'], 'row'));
    }
}
