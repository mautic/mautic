<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Twig;

use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bridge\Twig\Form\TwigRendererEngine;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\FormRendererInterface;
use Symfony\Component\Form\Forms;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\RuntimeLoader\RuntimeLoaderInterface;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

final class FormThemeCheckboxTest extends TestCase
{
    public function testRequiredChoiceGroupAndCheckboxRequiredStateAreRenderedCorrectly(): void
    {
        $twig = $this->createTwig();

        $form = Forms::createFormFactory()->createNamedBuilder('f')
            ->add('choices', ChoiceType::class, [
                'choices'  => ['One' => '1', 'Two' => '2'],
                'expanded' => true,
                'multiple' => true,
                'required' => true,
            ])
            ->add('enabled', CheckboxType::class, ['required' => true])
            ->getForm()
            ->createView();

        $output = $twig->render('page.html.twig', ['form' => $form]);

        $this->assertSame(3, substr_count($output, 'type="checkbox"'));

        $inputFragments = array_slice(explode('<input', $output), 1);
        $inputs         = array_filter(array_map(
            static fn (string $fragment): string => substr($fragment, 0, strpos($fragment, '>') ?: strlen($fragment)),
            $inputFragments
        ));
        $choiceInputs = array_filter($inputs, static fn (string $input): bool => str_contains($input, 'id="f_choices_'));
        $requiredChoiceInputs = array_filter($choiceInputs, static fn (string $input): bool => str_contains($input, ' required'));
        $requiredCheckboxes = array_filter(
            $inputs,
            static fn (string $input): bool => str_contains($input, 'id="f_enabled"') && str_contains($input, ' required')
        );

        $this->assertCount(2, $choiceInputs);
        $this->assertCount(0, $requiredChoiceInputs);
        $this->assertCount(1, $requiredCheckboxes);
    }

    public function testYesNoToggleLeavesUnsetValueUncheckedAndNotFalse(): void
    {
        $twig = $this->createTwig();

        $unset = $this->renderYesNo($twig, null);
        $this->assertCount(0, $unset->filter('input[type="radio"]:checked'));
        $this->assertSame('false', $unset->filter('label.toggle__label')->attr('aria-checked'));
        $this->assertSame('', $unset->filter('.toggle__text')->text());
        $labelledBy = $unset->filter('label.toggle__label')->attr('aria-labelledby');
        $this->assertNotEmpty($labelledBy);
        $this->assertNotSame('', trim($unset->filter('#'.$labelledBy)->text()));

        $no = $this->renderYesNo($twig, 0);
        $this->assertCount(1, $no->filter('input[type="radio"][value="0"]:checked'));
        $this->assertSame('false', $no->filter('label.toggle__label')->attr('aria-checked'));

        $yes = $this->renderYesNo($twig, 1);
        $this->assertCount(1, $yes->filter('input[type="radio"][value="1"]:checked'));
        $this->assertSame('true', $yes->filter('label.toggle__label')->attr('aria-checked'));
    }

    private function renderYesNo(Environment $twig, ?int $value): Crawler
    {
        $form = Forms::createFormFactory()->createNamedBuilder('f')
            ->add('answer', YesNoButtonGroupType::class)
            ->getForm();
        $form->setData(['answer' => $value]);

        return new Crawler($twig->render('yesno.html.twig', ['form' => $form->createView()]));
    }

    private function createTwig(): Environment
    {
        $views  = dirname(__DIR__, 4).'/bundles/CoreBundle/Resources/views';
        $loader = new FilesystemLoader([dirname(__DIR__, 5).'/vendor/symfony/twig-bridge/Resources/views/Form']);
        $loader->addPath($views, 'MauticCore');
        $twig = new Environment(new ChainLoader([
            new ArrayLoader([
                'page.html.twig'  => '{% form_theme form "FormTheme/mautic_form_layout.html.twig" %}{{ form_row(form.choices) }}{{ form_row(form.enabled) }}',
                'yesno.html.twig' => '{% form_theme form "FormTheme/mautic_form_layout.html.twig" %}{{ form_row(form.answer) }}',
            ]),
            new FilesystemLoader([$views]),
            $loader,
        ]));
        $twig->addExtension(new TranslationExtension());
        $twig->addFilter(new TwigFilter('purify', static fn (string $value): string => $value, ['is_safe' => ['html']]));
        $twig->addFilter(new TwigFilter('trans', static fn (string $value): string => $value));
        $twig->addFilter(new TwigFilter('humanize', static fn (string $value): string => ucfirst(str_replace('_', ' ', $value))));
        $twig->addTest(new TwigTest('numeric', static fn ($value): bool => is_numeric($value)));
        $twig->addTest(new TwigTest('string', static fn ($value): bool => is_string($value)));
        $twig->addFunction(new TwigFunction('toggleYesNo', static fn (): string => ''));
        $twig->addFunction(new TwigFunction('formFieldFormatList', static fn (): string => ''));
        $twig->addFunction(new TwigFunction('path', static fn (): string => '#'));
        $twig->addFunction(new TwigFunction('asset', static fn (): string => '#'));
        $twig->addFunction(new TwigFunction('mautic_asset', static fn (): string => '#'));
        $twig->addExtension(new FormExtension());
        $renderer = new FormRenderer(new TwigRendererEngine(['form_div_layout.html.twig'], $twig));
        $twig->addRuntimeLoader(new readonly class($renderer) implements RuntimeLoaderInterface {
            public function __construct(
                private FormRendererInterface $renderer
            )
            {
            }

            public function load(string $class): ?object
            {
                return FormRenderer::class === $class ? $this->renderer : null;
            }
        });

        return $twig;
    }
}
