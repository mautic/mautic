<?php

namespace Mautic\FormBundle\Form\Type;

use Mautic\CoreBundle\Form\DataTransformer\ArrayLinebreakTransformer;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;

/**
 * @extends AbstractType<mixed>
 */
final class ConfigFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $arrayLinebreakTransformer = new ArrayLinebreakTransformer();

        $builder->add(
            'form_field_autofill',
            YesNoButtonGroupType::class,
            [
                'label' => 'mautic.form.config.form.form_field_autofill',
                'attr'  => [
                    'tooltip' => 'mautic.form.config.form.form_field_autofill.tooltip',
                ],
            ]
        );

        $builder->add(
            $builder->create(
                'do_not_submit_emails',
                TextareaType::class,
                [
                    'label'      => 'mautic.form.config.form.do_not_submit_email',
                    'label_attr' => ['class' => 'form-label'],
                    'attr'       => [
                        'class'   => 'form-control',
                        'tooltip' => 'mautic.form.config.form.do_not_submit_email.tooltip',
                        'rows'    => 8,
                    ],
                    'required' => false,
                ]
            )->addViewTransformer($arrayLinebreakTransformer)
        );

        $builder->add(
            $builder->create(
                'blocked_free_email_providers',
                TextareaType::class,
                [
                    'label'      => 'mautic.form.config.form.blocked_free_email_providers',
                    'label_attr' => ['class' => 'form-label'],
                    'attr'       => [
                        'class'   => 'form-control',
                        'tooltip' => 'mautic.form.config.form.blocked_free_email_providers.tooltip',
                        'rows'    => 8,
                    ],
                    'required' => false,
                ]
            )->addViewTransformer($arrayLinebreakTransformer)
        );

        $builder->add(
            'form_results_data_sources',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.form.config.form_results_data_sources',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.form.config.form_results_data_sources.tooltip',
                ],
                'data'       => isset($options['data']['form_results_data_sources']) && (bool) $options['data']['form_results_data_sources'],
            ]
        );

        $builder->add('form_export_limit', NumberType::class, [
            'label'      => 'mautic.form.config.form_export_limit',
            'label_attr' => ['class' => 'control-label'],
            'attr'       => [
                'class'   => 'form-control',
                'tooltip' => 'mautic.form.config.form_export_limit.tooltip',
            ],
            'required'    => false,
            'data'        => $options['data']['form_export_limit'] ?? 0,
            'constraints' => [
                new GreaterThanOrEqual(value: 0),
            ],
        ]);

        $builder->add(
            'form_export_in_background',
            YesNoButtonGroupType::class,
            [
                'label' => 'mautic.form.config.form_export_in_background',
                'data'  => $options['data']['form_export_in_background'] ?? false,
                'attr'  => [
                    'tooltip' => 'mautic.form.config.form_export_in_background.tooltip',
                ],
            ]
        );

        $builder->add(
            'form_export_notify_admins',
            YesNoButtonGroupType::class,
            [
                'label' => 'mautic.form.config.form_export_notify_admins',
                'data'  => $options['data']['form_export_notify_admins'] ?? true,
                'attr'  => [
                    'tooltip' => 'mautic.form.config.form_export_notify_admins.tooltip',
                ],
            ]
        );

        $builder->add(
            'successful_submit_action',
            ChoiceType::class,
            [
                'choices'           => [
                    'mautic.form.config.form.successful_submit_action_at_the_top'    => 'top',
                    'mautic.form.config.form.successful_submit_action_at_the_bottom' => 'bottom',
                ],
                'label'             => 'mautic.form.config.form.successful_submit_action',
                'required'          => true,
                'attr'              => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.form.config.form.successful_submit_action.tooltip',
                ],
            ]
        );
    }

    public function getBlockPrefix(): string
    {
        return 'formconfig';
    }
}
