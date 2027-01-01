<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;

/**
 * @extends AbstractType<array<mixed>>
 */
final class ConfigPrivacyType extends AbstractType
{
    /**
     * The settings that decide whether a browser's privacy signal stops tracking.
     */
    public const array PRIVACY_SIGNAL_SETTINGS = ['respect_global_privacy_control', 'respect_do_not_track'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add(
            'gravatar_enabled',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.core.config.form.gravatar_enabled',
                'label_attr' => ['class' => 'control-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.core.config.form.gravatar_enabled.tooltip',
                ],
                'data'       => (bool) ($options['data']['gravatar_enabled'] ?? false),
            ]
        );

        foreach (self::PRIVACY_SIGNAL_SETTINGS as $setting) {
            $builder->add(
                $setting,
                YesNoButtonGroupType::class,
                [
                    'label'      => 'mautic.core.config.form.'.$setting,
                    'label_attr' => ['class' => 'control-label'],
                    'attr'       => [
                        'class'   => 'form-control',
                        'tooltip' => 'mautic.core.config.form.'.$setting.'.tooltip',
                    ],
                    // Respected unless an administrator turned it off, so a value that was never saved stays on Yes
                    'data'       => (bool) ($options['data'][$setting] ?? true),
                ]
            );
        }

        // The page always sends both settings. A post without one, or with an empty one, keeps what was stored,
        // so an empty value is never saved: tracking would read it as No while this form shows Yes
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($options): void {
            // Null when the post carries none of the settings of this page
            $submitted = $event->getData() ?? [];
            if (!is_array($submitted)) {
                return;
            }

            foreach (self::PRIVACY_SIGNAL_SETTINGS as $setting) {
                // A restricted setting has no field, and a value for it would be refused as an extra one
                if (!$event->getForm()->has($setting)) {
                    continue;
                }

                if (!isset($submitted[$setting]) || '' === $submitted[$setting]) {
                    $submitted[$setting] = ($options['data'][$setting] ?? true) ? '1' : '0';
                }
            }

            $event->setData($submitted);
        });
    }

    public function getBlockPrefix(): string
    {
        return 'privacyconfig';
    }
}
