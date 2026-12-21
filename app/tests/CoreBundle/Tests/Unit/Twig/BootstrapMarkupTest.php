<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Twig;

use Mautic\CoreBundle\Form\Type\ButtonGroupType;
use Mautic\CoreBundle\Form\Type\SegmentedControlType;
use Mautic\FormBundle\Form\Type\FormFieldRatingType;
use Mautic\LeadBundle\Form\Type\CompanyChangeScoreActionType;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\FormExtension;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bridge\Twig\Form\TwigRendererEngine;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\Forms;
use Symfony\Component\Validator\Validation;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\RuntimeLoader\FactoryRuntimeLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

#[AllowMockObjectsWithoutExpectations]
final class BootstrapMarkupTest extends TestCase
{
    private Environment $twig;

    private string $defaultLocale;

    protected function setUp(): void
    {
        $this->defaultLocale = \Locale::getDefault();
        $loader = new FilesystemLoader(dirname(__DIR__, 5).'/bundles/CoreBundle/Resources/views');
        $loader->addPath(dirname(__DIR__, 5).'/bundles/CoreBundle/Resources/views', 'MauticCore');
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

    protected function tearDown(): void
    {
        \Locale::setDefault($this->defaultLocale);
        parent::tearDown();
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

    public function testTabsComponentRendersSelectionAndOneRolePerElement(): void
    {
        $html = $this->twig->render('@MauticCore/Components/tabs.html.twig', [
            'tabs' => [
                ['id' => 'first', 'label' => 'first', 'content' => 'first content'],
                ['id' => 'second', 'label' => 'second', 'content' => 'second content'],
            ],
            'variant' => 'contained',
        ]);
        $crawler = new Crawler($html);

        $this->assertCount(2, $crawler->filter('.nav-link[data-bs-toggle="tab"]'));
        $this->assertSame('#first', $crawler->filter('.nav-link.active')->attr('data-bs-target'));
        $this->assertSame('true', $crawler->filter('.nav-link.active')->attr('aria-selected'));
        $this->assertSame('first', $crawler->filter('.tab-pane.active.show')->attr('id'));
        $this->assertSame(2, substr_count($html, 'role="presentation"'));
        $this->assertSame(2, substr_count($html, 'role="tabpanel"'));
    }

    public function testTabsComponentDoesNotSelectDisabledTabs(): void
    {
        $context = ['tabs' => [
            ['id' => 'first', 'label' => 'First', 'disabled' => true],
            ['id' => 'second', 'label' => 'Second'],
        ]];
        $crawler = new Crawler($this->twig->render('@MauticCore/Components/tabs.html.twig', $context));
        $this->assertSame('#second', $crawler->filter('button[aria-selected="true"]')->attr('data-bs-target'));
        $this->assertSame('second', $crawler->filter('.tab-pane.active')->attr('id'));

        $context['tabs'][1]['disabled'] = true;
        $crawler = new Crawler($this->twig->render('@MauticCore/Components/tabs.html.twig', $context));
        $this->assertCount(0, $crawler->filter('button[aria-selected="true"], .tab-pane.active'));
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

    public function testSegmentedControlSelectsOnlyTheExactChoiceValue(): void
    {
        $formFactory = Forms::createFormFactoryBuilder()
            ->addType(new ButtonGroupType())
            ->addType(new SegmentedControlType())
            ->getFormFactory();
        $form = $formFactory->createNamed('mode', SegmentedControlType::class, '0', [
            'label'                    => 'Mode',
            'choices'                  => ['Zero' => '0', 'Double zero' => '00'],
            'choice_translation_domain' => false,
        ]);
        $html = $this->twig->createTemplate('{{ form_widget(form) }}')->render(['form' => $form->createView()]);
        $checkedChoices = new Crawler($html)->filter('input.btn-check:checked');

        $this->assertCount(1, $checkedChoices);
        $this->assertSame('0', $checkedChoices->attr('value'));
    }

    public function testSegmentedControlPassesChoiceAttributesToInputs(): void
    {
        $formFactory = Forms::createFormFactoryBuilder()
            ->addType(new ButtonGroupType())
            ->addType(new SegmentedControlType())
            ->getFormFactory();
        $form = $formFactory->createNamed('mode', SegmentedControlType::class, 'a', [
            'choices'                   => ['A' => 'a', 'B' => 'b'],
            'choice_attr'               => ['B' => ['data-test' => 'choice-b', 'class' => 'custom-choice']],
            'choice_translation_domain' => false,
        ]);
        $html = $this->twig->createTemplate('{{ form_widget(form) }}')->render(['form' => $form->createView()]);

        $crawler = new Crawler($html);

        $this->assertSame('choice-b', $crawler->filter('input[value="b"]')->attr('data-test'));
        $this->assertSame('btn-check custom-choice', $crawler->filter('input[value="b"]')->attr('class'));
        $this->assertNull($crawler->filter('input[value="a"]')->attr('data-test'));
    }

    public function testSegmentedControlForwardsCallerClassToGroup(): void
    {
        $formFactory = Forms::createFormFactoryBuilder()
            ->addType(new ButtonGroupType())
            ->addType(new SegmentedControlType())
            ->getFormFactory();
        $form = $formFactory->createNamed('mode', SegmentedControlType::class, 'a', [
            'choices'                   => ['A' => 'a', 'B' => 'b'],
            'attr'                      => ['class' => 'caller-class'],
            'choice_translation_domain' => false,
        ]);
        $html = $this->twig->createTemplate('{{ form_widget(form) }}')->render(['form' => $form->createView()]);
        $crawler = new Crawler($html);

        $this->assertCount(1, $crawler->filter('.segmented-control.caller-class'));
        $this->assertCount(0, $crawler->filter('input.caller-class'));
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

    public function testPartitionBarEscapesDynamicAttributesAcrossVariants(): void
    {
        $items = [[
            'label' => 'Contacts & accounts',
            'value' => 2,
            'href'  => '/s/campaigns?name=Campaign One&owner=Anderson',
        ]];
        $expectedAttributes = [
            'legend' => ['href="&#x2F;s&#x2F;campaigns&#x3F;name&#x3D;Campaign&#x20;One&amp;owner&#x3D;Anderson"'],
            'labels' => ['title="Contacts&#x20;&amp;&#x20;accounts"'],
            'linked' => [
                'aria-label="Contacts&#x20;&amp;&#x20;accounts&#x3A;&#x20;2"',
                'data-bs-title="Contacts&#x20;&amp;&#x20;accounts&#x3A;&#x20;2"',
            ],
        ];

        foreach ($expectedAttributes as $variant => $attributes) {
            $html = $this->twig->render('Components/partition-bar.html.twig', [
                'items'   => $items,
                'variant' => $variant,
            ]);

            foreach ($attributes as $attribute) {
                $this->assertStringContainsString($attribute, $html);
            }

            $this->assertSame($items[0]['href'], new Crawler($html)->filter('a[href]')->attr('href'));

            if ('linked' !== $variant) {
                $this->assertStringContainsString('Contacts &amp; accounts', $html);
            }
        }
    }

    public function testPartitionBarEscapesVariantInClassAttribute(): void
    {
        $html = $this->twig->render('Components/partition-bar.html.twig', [
            'items'   => [['label' => 'Campaign', 'value' => 1]],
            'variant' => 'labels" data-test="injected',
        ]);

        $this->assertStringNotContainsString(' data-test="injected"', $html);
    }

    public function testNumberStepperRoundTripsIntegersInNonAsciiLocale(): void
    {
        \Locale::setDefault('fa_IR');
        $form = Forms::createFormFactory()->createNamed('score', NumberType::class, 1234, [
            'block_prefix' => 'quantity_stepper',
            'html5'        => true,
            'scale'        => 0,
            'attr'         => ['size' => 'sm', 'digits' => 5],
        ]);
        $html = $this->twig->createTemplate('{{ form_widget(form) }}')->render(['form' => $form->createView()]);
        $input = new Crawler($html)->filter('input[type="number"]');

        $this->assertSame('1234', $input->attr('value'));
        $this->assertSame('1', $input->attr('step'));
        $form->submit($input->attr('value'));
        $this->assertTrue($form->isSynchronized());
        $this->assertSame(1234, $form->getData());
    }

    public function testCompanyScoreRendersAndSubmitsNegativePoints(): void
    {
        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory();
        $form = $factory->createNamed('action', CompanyChangeScoreActionType::class);
        $html = $this->twig->createTemplate('{{ form_row(form.score) }}')->render(['form' => $form->createView()]);
        $crawler = new Crawler($html);

        $this->assertCount(1, $crawler->filter('label[for="action_score"]'));
        $this->assertCount(0, $crawler->filter('input[tabindex="-1"], input[type="hidden"]'));
        $this->assertCount(1, $crawler->filter('.quantity-stepper--sm input[type="number"][name="action[score]"]'));
        $this->assertCount(0, $crawler->filter('input[min], input[max]'));
        $this->assertSame('1', $crawler->filter('input[name="action[score]"]')->attr('step'));
        $form->submit(['score' => '-125']);
        $this->assertTrue($form->isValid());
        $this->assertEquals(-125, $form->getData()['score']);
    }

    public function testCompanyScoreRoundTripsIntegersInNonAsciiLocale(): void
    {
        \Locale::setDefault('fa_IR');
        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory();
        $form = $factory->createNamed('action', CompanyChangeScoreActionType::class, ['score' => 1234]);
        $html = $this->twig->createTemplate('{{ form_row(form.score) }}')->render(['form' => $form->createView()]);
        $input = new Crawler($html)->filter('input[name="action[score]"]');

        $this->assertSame('1234', $input->attr('value'));
        $this->assertSame('1', $input->attr('step'));
        $form->submit(['score' => '-125']);
        $this->assertTrue($form->isSynchronized());
        $this->assertEquals(-125, $form->getData()['score']);
    }

    public function testRatingRetainsItsRangeAndSubmittedValue(): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $factory = Forms::createFormFactoryBuilder()->addType(new FormFieldRatingType($translator))->getFormFactory();
        $form = $factory->createNamed('rating', FormFieldRatingType::class);
        $html = $this->twig->createTemplate('{{ form_widget(form.star_count) }}')->render(['form' => $form->createView()]);
        $crawler = new Crawler($html);

        $this->assertCount(1, $crawler->filter('.quantity-stepper--sm input[min="1"][max="10"][value="5"]'));
        $form->submit(['star_count' => '8', 'symbol' => '★']);
        $this->assertTrue($form->isSynchronized());
        $this->assertSame(8, $form->getData()['star_count']);
    }

    public function testNativeAttributesAndPercentSuffixAreKept(): void
    {
        $form = Forms::createFormFactory()->createNamed('weight', IntegerType::class, 10, [
            'block_prefix' => 'quantity_stepper',
            'attr' => ['readonly' => true, 'data-show-on' => '{"enabled":"checked"}', 'postaddon_text' => '%', 'size' => 'sm', 'digits' => 3],
        ]);
        $html = $this->twig->createTemplate('{{ form_widget(form) }}')->render(['form' => $form->createView()]);
        $crawler = new Crawler($html);

        $this->assertCount(1, $crawler->filter('input[readonly][data-show-on]'));
        $this->assertSame('{"enabled":"checked"}', $crawler->filter('input')->attr('data-show-on'));
        $this->assertCount(2, $crawler->filter('button:disabled'));
        $this->assertCount(2, $crawler->filter('.quantity-stepper__button.btn.btn-ghost.btn--icon-only.btn-nospin'));
        $this->assertStringContainsString('<span>%</span>', $html);
        $this->assertCount(0, $crawler->filter('input[size], input[digits], input[postaddon_text]'));
    }

    public function testRendersNativeNumberInputWithDefaults(): void
    {
        $output = $this->render(['name' => 'qty']);

        $this->assertStringContainsString('type="number"', $output);
        $this->assertStringContainsString('name="qty"', $output);
        $this->assertStringContainsString('value="1"', $output);
        $this->assertStringContainsString('min="0" max="99" step="1"', $output);
        $this->assertStringContainsString('quantity-stepper--md', $output);
        $this->assertStringContainsString('data-quantity-step="-1"', $output);
        $this->assertStringContainsString('data-quantity-step="1"', $output);
        $this->assertStringContainsString('<span class="quantity-stepper__digit">1</span>', $output);
        $this->assertStringContainsString('role="group"', $output);
    }

    public function testValueZeroIsKept(): void
    {
        $this->assertStringContainsString('value="0"', $this->render(['name' => 'qty', 'value' => 0]));
    }

    public function testEmptyUnboundedValuesAreNotReplaced(): void
    {
        $output = $this->render(['name' => 'qty', 'value' => '', 'min' => null, 'max' => null]);

        $this->assertStringContainsString('value=""', $output);
        $this->assertStringNotContainsString(' min="', $output);
        $this->assertStringNotContainsString(' max="', $output);
    }

    public function testDisabledDisablesAllControls(): void
    {
        $output = $this->render(['name' => 'qty', 'disabled' => true]);

        $this->assertSame(3, substr_count($output, ' disabled'));
    }

    public function testSizeAndBoundsAreConfigurable(): void
    {
        $output = $this->render(['name' => 'qty', 'size' => 'sm', 'min' => 2, 'max' => 10, 'step' => 2, 'value' => 4]);

        $this->assertStringContainsString('quantity-stepper--sm', $output);
        $this->assertStringContainsString('min="2" max="10" step="2"', $output);
        $this->assertStringContainsString('value="4"', $output);
    }

    public function testDefaultValueStaysInsideNegativeBounds(): void
    {
        $this->assertStringContainsString('value="-1"', $this->render(['name' => 'qty', 'min' => -10, 'max' => -1]));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(array $context): string
    {
        return $this->twig->render('Components/quantity-stepper.html.twig', $context);
    }

    public function testFieldSliderRendersNativeRangeInputWithSuffix(): void
    {
        $form = Forms::createFormFactory()->createNamedBuilder('variant', FormType::class)
            ->add('weight', IntegerType::class, [
                'block_prefix' => 'field_slider',
                'attr'         => ['min' => 0, 'max' => 100, 'postaddon_text' => '%'],
            ])
            ->getForm();
        $form->get('weight')->setData(30);
        $html    = $this->twig->createTemplate('{{ form_widget(form.weight) }}')->render(['form' => $form->createView()]);
        $crawler = new Crawler($html);
        $input   = $crawler->filter('.field-slider input[type="range"].field-slider__input');

        $this->assertCount(1, $input);
        $this->assertCount(1, $crawler->filter('.field-slider input'));
        $this->assertSame('variant[weight]', $input->attr('name'));
        $this->assertSame('variant_weight', $input->attr('id'));
        $this->assertSame('30', $input->attr('value'));
        $this->assertSame('0', $input->attr('min'));
        $this->assertSame('100', $input->attr('max'));
        $this->assertSame('variant_weight', $crawler->filter('output.field-slider__value')->attr('for'));
        $this->assertSame('30%', trim($crawler->filter('output.field-slider__value')->text()));
    }

    public function testFieldSliderRetainsReadonlyValueWithoutAllowingChanges(): void
    {
        $form = Forms::createFormFactory()->createNamedBuilder('variant', FormType::class)
            ->add('weight', IntegerType::class, [
                'block_prefix' => 'field_slider',
                'attr'         => ['min' => 0, 'max' => 100, 'readonly' => true],
            ])
            ->getForm();
        $form->get('weight')->setData(30);
        $crawler = new Crawler($this->twig->createTemplate('{{ form_widget(form.weight) }}')->render(['form' => $form->createView()]));

        $this->assertSame('disabled', $crawler->filter('input[type="range"]')->attr('disabled'));
        $this->assertSame('30', $crawler->filter('input[type="range"]')->attr('value'));
        $this->assertSame('variant[weight]', $crawler->filter('input[type="hidden"]')->attr('name'));
        $this->assertSame('30', $crawler->filter('input[type="hidden"]')->attr('value'));
        $this->assertNull($crawler->filter('input[type="range"]')->attr('name'));
    }

    public function testFieldSliderStartsAtMinimumWithoutValue(): void
    {
        $form = Forms::createFormFactory()->createNamedBuilder('variant', FormType::class)
            ->add('weight', IntegerType::class, ['block_prefix' => 'field_slider', 'attr' => ['min' => 0, 'max' => 100]])
            ->getForm();
        $html = $this->twig->createTemplate('{{ form_widget(form.weight) }}')->render(['form' => $form->createView()]);

        $this->assertSame('0', new Crawler($html)->filter('input[type="range"]')->attr('value'));
    }

    public function testSegmentedControlGetsLockedClassWhenReadonly(): void
    {
        $formFactory = Forms::createFormFactoryBuilder()
            ->addType(new ButtonGroupType())
            ->addType(new SegmentedControlType())
            ->getFormFactory();
        $options = ['choice_translation_domain' => false, 'choices' => ['A' => 'a', 'B' => 'b']];
        $render = fn (array $formOptions): Crawler => new Crawler(
            $this->twig->createTemplate('{{ form_widget(form) }}')->render([
                'form' => $formFactory->createNamed('mode', SegmentedControlType::class, 'a', $formOptions + $options)->createView(),
            ])
        );

        $locked = $render(['attr' => ['readonly' => 'readonly']]);
        $this->assertCount(1, $locked->filter('.segmented-control.segmented-control--locked'));
        $this->assertCount(2, $locked->filter('input.btn-check:disabled'));
        $this->assertCount(0, $locked->filter('input.btn-check[tabindex="-1"]'));
        $this->assertSame('mode', $locked->filter('input[type="hidden"]')->attr('name'));
        $this->assertSame('a', $locked->filter('input[type="hidden"]')->attr('value'));

        $disabled = $render(['attr' => ['disabled' => 'disabled']]);
        $this->assertCount(2, $disabled->filter('input.btn-check:disabled'));
        $this->assertCount(0, $disabled->filter('input[type="hidden"]'));

        $unlocked = $render([]);
        $this->assertCount(0, $unlocked->filter('.segmented-control--locked'));
        $this->assertCount(0, $unlocked->filter('input.btn-check:disabled'));
        $this->assertCount(0, $unlocked->filter('input.btn-check[tabindex="-1"]'));
    }

    public function testSegmentedControlRendersDisabledOnceWhenAttributeAndChoiceAreDisabled(): void
    {
        $formFactory = Forms::createFormFactoryBuilder()
            ->addType(new ButtonGroupType())
            ->addType(new SegmentedControlType())
            ->getFormFactory();
        $html = $this->twig->createTemplate('{{ form_widget(form) }}')->render([
            'form' => $formFactory->createNamed('mode', SegmentedControlType::class, 'a', [
                'choice_translation_domain' => false,
                'choices'                   => ['A' => 'a', 'B' => 'b'],
                'attr'                      => ['disabled' => 'disabled'],
            ])->createView(),
        ]);

        preg_match_all('/<input[^>]*>/', $html, $inputs);
        $this->assertCount(2, $inputs[0]);
        foreach ($inputs[0] as $input) {
            $this->assertSame(1, substr_count($input, ' disabled'));
        }
    }

    public function testSegmentedControlComponentRendersSizeEqualWidthDurationAndIcons(): void
    {
        $html = $this->twig->render('@MauticCore/Components/segmented-control.html.twig', [
            'id'         => 'mode',
            'name'       => 'mode',
            'size'       => 'lg',
            'equalWidth' => true,
            'duration'   => '0.2',
            'value'      => 'b',
            'options'    => [
                ['value' => 'a', 'label' => 'A', 'icon' => 'ri-star-line', 'translation_domain' => false],
                ['value' => 'b', 'label' => 'B', 'translation_domain' => false],
            ],
        ]);
        $crawler = new Crawler($html);

        $this->assertCount(1, $crawler->filter('.segmented-control.segmented-control--lg.segmented-control--equal'));
        $this->assertSame('--segmented-control-duration: 0.2s', $crawler->filter('.segmented-control')->attr('style'));
        $this->assertCount(1, $crawler->filter('label.btn > i.ri-star-line'));
        $this->assertCount(1, $crawler->filter('input.btn-check[value="b"]:checked'));
        $this->assertCount(0, $crawler->filter('input.btn-check[value="a"]:checked'));
    }

    public function testSegmentedControlComponentChecksFirstOptionWhenValueIsOmitted(): void
    {
        $html = $this->twig->render('@MauticCore/Components/segmented-control.html.twig', [
            'id'      => 'mode',
            'name'    => 'mode',
            'options' => [
                ['value' => 'a', 'label' => 'A', 'translation_domain' => false],
                ['value' => 'b', 'label' => 'B', 'translation_domain' => false],
            ],
        ]);
        $crawler = new Crawler($html);

        $this->assertCount(1, $crawler->filter('input.btn-check[value="a"]:checked'));
        $this->assertCount(0, $crawler->filter('input.btn-check[value="b"]:checked'));
    }

    public function testSegmentedControlComponentExposesReadonlyState(): void
    {
        $html = $this->twig->render('@MauticCore/Components/segmented-control.html.twig', [
            'id'       => 'mode',
            'name'     => 'mode',
            'value'    => 'b',
            'readonly' => true,
            'options'  => [
                ['value' => 'a', 'label' => 'A', 'translation_domain' => false],
                ['value' => 'b', 'label' => 'B', 'translation_domain' => false],
            ],
        ]);
        $crawler = new Crawler($html);

        $this->assertCount(1, $crawler->filter('.segmented-control.segmented-control--locked[aria-readonly="true"]'));
        $this->assertCount(2, $crawler->filter('input.btn-check:disabled'));
        $this->assertCount(1, $crawler->filter('input[type="hidden"][name="mode"][value="b"]'));
        $this->assertCount(1, $crawler->filter('input.btn-check[value="b"]:checked'));
        $this->assertCount(0, $crawler->filter('input.btn-check[value="a"]:checked'));
    }
}
