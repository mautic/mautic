<?php

declare(strict_types=1);

namespace Mautic\ConfigBundle\Form\Type;

use Mautic\ConfigBundle\Form\DataTransformer\DsnTransformerFactory;
use Mautic\CoreBundle\Form\Type\SortableListType;
use Mautic\CoreBundle\Form\Type\StandAloneButtonType;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\Dsn\Dsn;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<array>
 */
final class DsnType extends AbstractType
{
    public function __construct(
        private readonly DsnTransformerFactory $dsnTransformerFactory,
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
    }

    /**
     * @param FormBuilderInterface<array<mixed>|null> $builder
     * @param array<string, mixed>                    $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $name     = $builder->getName();
        $onChange = 'Mautic.configDsnTestDisable(this)';
        $attr     = [
            'class'    => 'form-control',
            'onchange' => $onChange,
        ];

        $builder->add(
            'scheme',
            TextType::class,
            [
                'label'    => 'mautic.config.dsn.scheme',
                'required' => $options['required'],
                'attr'     => $attr,
            ]
        );

        $builder->add(
            'host',
            TextType::class,
            [
                'label'    => 'mautic.config.dsn.host',
                'required' => false,
                'attr'     => $attr,
            ]
        );

        $builder->add(
            'port',
            NumberType::class,
            [
                'label'    => 'mautic.config.dsn.port',
                'required' => false,
                'html5'    => true,
                'attr'     => $attr,
            ]
        );

        $builder->add(
            'user',
            TextType::class,
            [
                'label'    => 'mautic.config.dsn.user',
                'required' => false,
                'attr'     => $attr,
            ]
        );

        $builder->add(
            'password',
            TextType::class,
            [
                'label'    => 'mautic.config.dsn.password',
                'required' => false,
                'attr'     => $attr,
            ]
        );

        $builder->add(
            'path',
            TextType::class,
            [
                'label'    => 'mautic.config.dsn.path',
                'required' => false,
                'attr'     => $attr,
            ]
        );

        $builder->add(
            'options',
            SortableListType::class,
            [
                'required'        => false,
                'label'           => 'mautic.config.dsn.options',
                'attr'            => [
                    'onchange' => $onChange,
                ],
                'option_required' => false,
                'with_labels'     => true,
                'key_value_pairs' => true,
            ]
        );

        if ($options['test_button']['action'] && $this->getCurrentDsn($name, $options['credential_transformer'])) {
            $builder->add(
                'test_button',
                StandAloneButtonType::class,
                [
                    'label'    => $options['test_button']['label'],
                    'required' => false,
                    'attr'     => [
                        'class'   => 'btn btn-tertiary btn-sm config-dsn-test-button',
                        'onclick' => sprintf('Mautic.configDsnTestExecute(this, "%s", "%s")', $options['test_button']['action'], $name),
                    ],
                ]
            );
        }

        $builder->addModelTransformer($this->dsnTransformerFactory->create($name, !$options['required'])->withCredentialTransformer($options['credential_transformer']));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'label'                  => false,
            'credential_transformer' => null,
            'error_mapping' => [
                '.' => 'scheme',
            ],
            'test_button'  => [
                'action'   => null,
                'label'    => null,
            ],
        ]);
        $resolver->setAllowedTypes('credential_transformer', ['null', DataTransformerInterface::class]);
    }

    /**
     * @phpstan-ignore-next-line
     */
    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        $view->vars['currentDsn'] = $this->getCurrentDsn($form->getName(), $options['credential_transformer']);
    }

    /**
     * @param DataTransformerInterface<Dsn, Dsn>|null $credentialTransformer
     */
    private function getCurrentDsn(string $name, ?DataTransformerInterface $credentialTransformer = null): ?Dsn
    {
        $dsn = (string) $this->coreParametersHelper->get($name);

        try {
            $dsn = Dsn::fromString($dsn);
        } catch (\InvalidArgumentException) {
            return null;
        }

        $displayDsn = $credentialTransformer?->transform($dsn) ?? $dsn;
        // Establish native credential positions using the actual saved key. A
        // placeholder may deliberately fail a provider's key-format validation.
        // With one saved credential, retain its explicit native position when
        // the factory accepts either slot. For two-field input, keep the display
        // policy's established effective key rather than preferring a stale value.
        $nativeInput = (null === $dsn->getUser()) !== (null === $dsn->getPassword()) ? $dsn : $displayDsn;
        $dsn = $credentialTransformer?->reverseTransform($nativeInput) ?? $nativeInput;
        if (null !== $displayDsn->getPassword() && $displayDsn->getPassword() === $dsn->getUser()
            && $displayDsn->getUser() !== $dsn->getUser()) {
            // A canonical User derived from the displayed password is secret,
            // even if the original display still contained an inherited User.
            $dsn = $dsn->setUser('SECRET');
        }

        return null !== $dsn->getPassword() ? $dsn->setPassword('SECRET') : $dsn;
    }
}
