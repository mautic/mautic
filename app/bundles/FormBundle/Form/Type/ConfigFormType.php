<?php

namespace Mautic\FormBundle\Form\Type;

use Mautic\CoreBundle\Form\DataTransformer\ArrayLinebreakTransformer;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use Mautic\FormBundle\EventListener\MaintenanceSubscriber;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Positive;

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
            'form_track_submitters',
            YesNoButtonGroupType::class,
            [
                'label' => 'mautic.form.config.form.form_track_submitters',
                'attr'  => [
                    'tooltip' => 'mautic.form.config.form.form_track_submitters.tooltip',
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

        $builder->add(
            MaintenanceSubscriber::RETENTION_DAYS_PARAMETER,
            IntegerType::class,
            [
                'label'       => 'mautic.form.config.form_submission_retention_days',
                'label_attr'  => ['class' => 'form-label'],
                'attr'        => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.form.config.form_submission_retention_days.tooltip',
                    'min'     => 1,
                ],
                'required'    => false,
                'constraints' => [
                    new Positive(message: 'mautic.form.config.form_submission_retention_days.invalid'),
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
