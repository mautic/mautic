<?php

namespace Mautic\LeadBundle\Form\Type;

use Mautic\CategoryBundle\Form\Type\CategoryListType;
use Mautic\CoreBundle\Form\EventListener\CleanFormSubscriber;
use Mautic\CoreBundle\Form\EventListener\FormExitSubscriber;
use Mautic\CoreBundle\Form\Type\FormButtonsType;
use Mautic\CoreBundle\Form\Type\SortableListType;
use Mautic\CoreBundle\Form\Type\SortableLocaleValueListType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use Mautic\CoreBundle\Form\Validator\Constraints\CircularDependency;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Form\DataTransformer\FieldFilterTransformer;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\LeadBundle\Provider\TypeOperatorProviderInterface;
use Mautic\LeadBundle\Segment\RelativeDate;
use Mautic\LeadBundle\Validator\Constraints\SegmentDate;
use Mautic\ProjectBundle\Form\Type\ProjectType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractType<LeadList>
 */
final class ListType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly ListModel $listModel,
        private readonly RelativeDate $relativeDate,
        TypeOperatorProviderInterface $typeOperatorProvider,
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
        $typeOperatorProvider->setContext('segment');
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventSubscriber(new CleanFormSubscriber([
            'description' => 'html',
            'name'        => 'string',
            'publicName'  => 'string',
            'filter'      => 'raw',
        ]));
        $builder->addEventSubscriber(new FormExitSubscriber('lead.list', $options));

        $builder->add(
            'name',
            TextType::class,
            [
                'label'      => 'mautic.core.name',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => ['class' => 'form-control'],
            ]
        );

        $systemLocale = (string) $this->coreParametersHelper->get('locale');
        if ($options['localize_public_name']) {
            $builder->add('publicName', SortableListType::class, [
                'label'            => 'mautic.lead.list.form.publicname',
                'label_attr'       => ['class' => 'form-label'],
                'attr'             => ['tooltip' => 'mautic.lead.list.form.publicname.tooltip'],
                'required'         => false,
                'option_required'  => false,
                'option_notblank'  => false,
                'entry_type'       => SortableLocaleValueListType::class,
                'key_value_pairs'  => true,
                'add_value_button' => 'mautic.lead.list.form.publicname.add',
                'add_value_button_class' => 'btn-xs mb-8',
                'constraints'      => [new Assert\All([new Assert\Length(max: 191)])],
                'getter'           => static function (LeadList $segment) use ($systemLocale): array {
                    $translations = $segment->getPublicNameTranslations();
                    $publicName   = $segment->getPublicName();

                    return $translations ?? (null !== $publicName && '' !== $publicName ? [$systemLocale => $publicName] : []);
                },
                'setter' => static function (LeadList &$segment, array $translations) use ($systemLocale): void {
                    $translations = array_filter($translations, static fn (?string $value): bool => null !== $value && '' !== trim($value));
                    $segment->setPublicNameTranslations($translations);
                    $segment->setPublicName($translations[$systemLocale] ?? null);
                },
            ]);
        } else {
            $builder->add('publicName', TextType::class, [
                'required' => false,
                'setter'   => static function (LeadList &$segment, ?string $name) use ($systemLocale): void {
                    $segment->setPublicName($name);
                    $translations = $segment->getPublicNameTranslations();
                    if (null === $translations) {
                        return;
                    }

                    if (null === $name || '' === $name) {
                        unset($translations[$systemLocale]);
                    } else {
                        $translations[$systemLocale] = $name;
                    }
                    $segment->setPublicNameTranslations($translations);
                },
            ]);
        }

        $builder->add(
            'alias',
            TextType::class,
            [
                'label'      => 'mautic.core.alias',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'       => 'form-control',
                    'length'      => 25,
                    'tooltip'     => 'mautic.lead.list.help.alias',
                    'placeholder' => 'mautic.core.autogenerated',
                ],
                'required' => false,
            ]
        );

        $builder->add(
            'description',
            TextareaType::class,
            [
                'label'      => 'mautic.core.description',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => ['class' => 'form-control editor'],
                'required'   => false,
            ]
        );

        $builder->add(
            'category',
            CategoryListType::class,
            [
                'bundle' => 'segment',
            ]
        );

        $builder->add(
            'isGlobal',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.lead.list.form.isglobal',
                'attr'       => [
                    'tooltip' => 'mautic.lead.list.form.isglobal.tooltip',
                ],
                'no_label'   => 'mautic.lead.list.form.isglobal.no',
            ]
        );

        $builder->add(
            'isPreferenceCenter',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.lead.list.form.isPreferenceCenter',
                'attr'       => [
                    'tooltip' => 'mautic.lead.list.form.isPreferenceCenter.tooltip',
                ],
            ]
        );

        $builder->add('projects', ProjectType::class);
        $builder->add('isPublished', YesNoButtonGroupType::class);

        $filterModalTransformer = new FieldFilterTransformer($this->translator, $this->relativeDate, ['object' => 'lead']);
        $builder->add(
            $builder->create(
                'filters',
                CollectionType::class,
                [
                    'entry_type'     => FilterType::class,
                    'error_bubbling' => false,
                    'mapped'         => true,
                    'allow_add'      => true,
                    'allow_delete'   => true,
                    'label'          => false,
                    'constraints'    => [
                        new CircularDependency(message: 'mautic.core.segment.circular_dependency_exists'),
                        new SegmentDate(message: 'mautic.lead.segment.date_invalid'),
                    ],
                ]
            )->addModelTransformer($filterModalTransformer)
        );

        $builder->add('buttons', FormButtonsType::class);

        if (!empty($options['action'])) {
            $builder->setAction($options['action']);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(
            [
                'data_class'           => LeadList::class,
                'localize_public_name' => true,
            ]
        );
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['fields'] = $this->listModel->getChoiceFields();
    }

    public function getBlockPrefix(): string
    {
        return 'leadlist';
    }
}
