<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotEqualTo;

/**
 * @extends AbstractType<mixed>
 */
final class CompanyChangeScoreActionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add(
            'score',
            NumberType::class,
            [
                'label'        => 'mautic.lead.lead.events.changecompanyscore',
                'block_prefix' => 'quantity_stepper',
                'html5'        => true,
                'attr'         => [
                    'digits' => 5,
                    'size'   => 'sm',
                    'step'   => 1,
                ],
                'label_attr'  => ['class' => 'form-label'],
                'scale'       => 0,
                'data'        => $options['data']['score'] ?? 0,
                'constraints' => [
                    new NotBlank(message: 'mautic.core.value.required'),
                    new NotEqualTo(value: 0, message: 'mautic.core.value.required'),
                ],
            ]
        );
    }

    public function getBlockPrefix(): string
    {
        return 'scorecontactscompanies_action';
    }
}
