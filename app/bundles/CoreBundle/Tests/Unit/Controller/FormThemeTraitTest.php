<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Controller;

use Mautic\CoreBundle\Controller\FormThemeTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\FormView;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\RuntimeLoader\FactoryRuntimeLoader;

final class FormThemeTraitTest extends TestCase
{
    use FormThemeTrait;

    public function testSetsThemesOnFormRendererRuntime(): void
    {
        $form = Forms::createFormFactory()
            ->createBuilder(FormType::class)
            ->add('name', TextType::class)
            ->getForm();

        $formRenderer = $this->createMock(FormRenderer::class);
        $formRenderer->expects($this->once())
            ->method('setTheme')
            ->with($this->isInstanceOf(FormView::class), ['first.html.twig', 'second.html.twig']);

        $twig = new Environment(new ArrayLoader());
        $twig->addRuntimeLoader(new FactoryRuntimeLoader([
            FormRenderer::class => fn (): FormRenderer => $formRenderer,
        ]));

        $formView = $this->setFormTheme($form, $twig, ['first.html.twig', 'second.html.twig', 'first.html.twig']);

        $this->assertTrue($formView->offsetExists('name'));
    }
}
