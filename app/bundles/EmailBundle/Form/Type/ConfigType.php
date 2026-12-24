<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Form\Type;

use Mautic\ConfigBundle\Form\Type\DsnType;
use Mautic\ConfigBundle\Mapper\Helper\RestrictionHelper;
use Mautic\CoreBundle\Form\EventListener\CleanFormSubscriber;
use Mautic\CoreBundle\Form\Type\SegmentedControlType;
use Mautic\CoreBundle\Form\Type\SortableListType;
use Mautic\CoreBundle\Form\Type\SortableLocaleValueListType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Helper\LocalizedConfigTextHelper;
use Mautic\EmailBundle\Validator\Dsn;
use Mautic\EmailBundle\Validator\EmailOrEmailTokenList;
use Mautic\PageBundle\Form\Type\PreferenceCenterListType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractType<mixed>
 */
final class ConfigType extends AbstractType
{
    public const string MINIFY_EMAIL_HTML = 'minify_email_html';

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventSubscriber(
            new CleanFormSubscriber(
                [
                    'mailer_from_email'      => 'email',
                    'mailer_return_path'     => 'email',
                    'unsubscribe_text_translations'       => 'html',
                    'webview_text_translations'           => 'html',
                    'unsubscribe_message_translations'    => 'html',
                    'resubscribe_message_translations'    => 'html',
                    'default_signature_text_translations' => 'html',
                    // Encode special chars to keep congruent with Email entity custom headers
                    'mailer_custom_headers'  => 'clean',
                ]
            )
        );

        $builder->add(
            'email_default_preference_center_id',
            PreferenceCenterListType::class,
            [
                'label'      => 'mautic.email.config.default_preference_center_id',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'            => 'form-control',
                    'tooltip'          => 'mautic.email.config.default_preference_center_id.tooltip',
                    'data-placeholder' => $this->translator->trans('mautic.core.form.chooseone'),
                ],
                'required'    => false,
                'multiple'    => false,
                'placeholder' => '',
            ]
        );

        $builder->add(
            'email_default_utm_source',
            TextType::class,
            [
                'label'      => 'mautic.email.config.default_utm_source',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.default_utm_source.tooltip',
                ],
                'required'   => false,
            ]
        );

        $builder->add(
            'email_default_utm_medium',
            TextType::class,
            [
                'label'      => 'mautic.email.config.default_utm_medium',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.default_utm_medium.tooltip',
                ],
                'required'   => false,
            ]
        );

        $builder->add(
            'email_default_utm_campaign',
            TextType::class,
            [
                'label'      => 'mautic.email.config.default_utm_campaign',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.default_utm_campaign.tooltip',
                ],
                'required'   => false,
            ]
        );

        $builder->add(
            'email_default_utm_content',
            TextType::class,
            [
                'label'      => 'mautic.email.config.default_utm_content',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.default_utm_content.tooltip',
                ],
                'required'   => false,
            ]
        );

        $systemLocale = (string) $this->coreParametersHelper->get('locale');
        $defaults     = [
            'unsubscribe_text'       => ['mautic.email.unsubscribe.text', ['%link%' => '|URL|']],
            'webview_text'           => ['mautic.email.webview.text', ['%link%' => '|URL|']],
            'unsubscribe_message'    => ['mautic.email.unsubscribed.success', ['%resubscribeUrl%' => '|URL|', '%email%' => '|EMAIL|']],
            'resubscribe_message'    => ['mautic.email.resubscribed.success', ['%unsubscribeUrl%' => '|URL|', '%email%' => '|EMAIL|']],
            'default_signature_text' => ['mautic.email.default.signature', ['%from_name%' => '|FROM_NAME|']],
        ];

        $restricted = RestrictionHelper::prepareRestrictions((array) $this->coreParametersHelper->get('mautic.security.restrictedConfigFields'));
        foreach ($defaults as $key => [$defaultMessage, $defaultParameters]) {
            if (isset($restricted[$key])) {
                continue;
            }

            $translations = $options['data'][$key.LocalizedConfigTextHelper::SUFFIX] ?? [];
            if (!is_array($translations) || [] === $translations) {
                $legacyText    = $options['data'][$key] ?? null;
                $hasLegacyText = null !== $legacyText && '' !== $legacyText;
                $translations  = [$systemLocale => $hasLegacyText ? $legacyText : $this->translator->trans($defaultMessage, $defaultParameters, null, $systemLocale)];
            }

            $builder->add(
                $key.LocalizedConfigTextHelper::SUFFIX,
                SortableListType::class,
                [
                    'label'            => 'mautic.email.config.'.$key,
                    'label_attr'       => ['class' => 'form-label'],
                    'attr'             => [
                        'tooltip' => 'mautic.email.config.'.$key.'.tooltip',
                    ],
                    'required'         => false,
                    'option_required'  => false,
                    'option_notblank'  => false,
                    'entry_type'       => SortableLocaleValueListType::class,
                    'key_value_pairs'  => true,
                    'add_value_button'       => 'mautic.email.config.translations.add',
                    'add_value_button_class' => 'btn-xs mb-8',
                    'data'             => $translations,
                    'constraint_callback' => new Callback(
                        static function (mixed $rows, ExecutionContextInterface $context): void {
                            $seen = [];
                            foreach (is_array($rows) ? $rows : [] as $row) {
                                $locale = is_array($row) && is_string($row['label'] ?? null) ? $row['label'] : '';
                                if ('' === $locale) {
                                    continue;
                                }

                                if (isset($seen[$locale])) {
                                    $context->buildViolation('mautic.form.lists.duplicate_locale')->addViolation();

                                    return;
                                }

                                $seen[$locale] = true;
                            }
                        }
                    ),
                ]
            );
        }

        $builder->add(
            'mailer_from_name',
            TextType::class,
            [
                'label'       => 'mautic.email.config.mailer.from.name',
                'label_attr'  => ['class' => 'form-label'],
                'attr'        => [
                    'class'    => 'form-control',
                    'tooltip'  => 'mautic.email.config.mailer.from.name.tooltip',
                    'onchange' => 'Mautic.disableSendTestEmailButton(this)',
                ],
                'constraints' => [
                    new NotBlank(
                        message: 'mautic.core.value.required'
                    ),
                ],
            ]
        );

        $builder->add(
            'mailer_from_email',
            TextType::class,
            [
                'label'       => 'mautic.email.config.mailer.from.email',
                'label_attr'  => ['class' => 'form-label'],
                'attr'        => [
                    'class'    => 'form-control',
                    'tooltip'  => 'mautic.email.config.mailer.from.email.tooltip',
                    'onchange' => 'Mautic.disableSendTestEmailButton(this)',
                ],
                'constraints' => [
                    new NotBlank(
                        message: 'mautic.core.email.required'
                    ),
                    new EmailOrEmailTokenList(allowMultiple: false),
                ],
            ]
        );

        $builder->add(
            'mailer_reply_to_email',
            TextType::class,
            [
                'label'       => 'mautic.email.reply_to_email',
                'label_attr'  => ['class' => 'form-label'],
                'attr'        => [
                    'class'    => 'form-control',
                    'tooltip'  => 'mautic.email.reply_to_email.tooltip',
                    'onchange' => 'Mautic.disableSendTestEmailButton(this)',
                ],
                'required'    => false,
                'constraints' => [
                    new Email(message: 'mautic.core.email.required', mode: Email::VALIDATION_MODE_HTML5),
                ],
            ]
        );

        $builder->add(
            'mailer_reply_to_email',
            TextType::class,
            [
                'label'       => 'mautic.email.reply_to_email',
                'label_attr'  => ['class' => 'form-label'],
                'attr'        => [
                    'class'    => 'form-control',
                    'tooltip'  => 'mautic.email.reply_to_email.tooltip',
                    'onchange' => 'Mautic.disableSendTestEmailButton(this)',
                ],
                'required'    => false,
                'constraints' => [
                    new Email(
                        message: 'mautic.core.email.required'
                    ),
                ],
            ]
        );

        $builder->add(
            'mailer_return_path',
            TextType::class,
            [
                'label'      => 'mautic.email.config.mailer.return.path',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'    => 'form-control',
                    'tooltip'  => 'mautic.email.config.mailer.return.path.tooltip',
                    'onchange' => 'Mautic.disableSendTestEmailButton(this)',
                ],
                'required'   => false,
            ]
        );

        $builder->add(
            'mailer_address_length_limit',
            NumberType::class,
            [
                'scale'      => 0,
                'label'      => 'mautic.email.config.mailer.address.length.limit',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'    => 'form-control',
                    'tooltip'  => 'mautic.email.config.mailer.address.length.limit.tooltip',
                ],
                'required'   => true,
            ]
        );

        $builder->add(
            'mailer_dsn',
            DsnType::class,
            [
                'constraints' => [new Dsn()],
                'test_button' => [
                    'action' => 'email:sendTestEmail',
                    'label'  => $this->translator->trans('mautic.email.config.mailer.transport.test_send'),
                ],
            ]
        );

        $builder->add(
            'mailer_convert_embed_images',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.mailer.convert.embed.images',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.mailer.convert.embed.images.tooltip',
                ],
                'data'       => !empty($options['data']['mailer_convert_embed_images']),
                'required'   => false,
            ]
        );

        $builder->add(
            'mailer_append_tracking_pixel',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.mailer.append.tracking.pixel',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.mailer.append.tracking.pixel.tooltip',
                ],
                'data'       => !empty($options['data']['mailer_append_tracking_pixel']),
                'required'   => false,
            ]
        );

        $builder->add(
            'disable_trackable_urls',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.mailer.disable.trackable.urls',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.mailer.disable.trackable.urls.tooltip',
                ],
                'data'       => !empty($options['data']['disable_trackable_urls']),
                'required'   => false,
            ]
        );

        $builder->add(
            self::MINIFY_EMAIL_HTML,
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.mailer.minify.html',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.mailer.minify.html.tooltip',
                ],
                'data'       => $options['data'][self::MINIFY_EMAIL_HTML] ?? false,
                'required'   => false,
            ]
        );

        $builder->add(
            'mailer_custom_headers',
            SortableListType::class,
            [
                'required'        => false,
                'label'           => 'mautic.email.custom_headers',
                'attr'            => [
                    'tooltip'  => 'mautic.email.custom_headers.config.tooltip',
                    'onchange' => 'Mautic.disableSendTestEmailButton(this)',
                ],
                'option_required' => false,
                'with_labels'     => true,
                'key_value_pairs' => true, // do not store under a `list` key and use label as the key
            ]
        );

        $builder->add(
            'monitored_email',
            ConfigMonitoredEmailType::class,
            [
                'label'    => false,
                'data'     => (array_key_exists('monitored_email', $options['data'])) ? $options['data']['monitored_email'] : [],
                'required' => false,
            ]
        );

        $builder->add(
            'disable_unsubscribe_link_header',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.mailer.disable.unsubscribe.link',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.mailer.disable.unsubscribe.link.tooltip',
                ],
                'data'       => !empty($options['data']['disable_unsubscribe_link_header']),
                'required'   => false,
            ]
        );

        $builder->add(
            'mailer_is_owner',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.mailer.is.owner',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.mailer.is.owner.tooltip',
                ],
                'data'       => !empty($options['data']['mailer_is_owner']),
                'required'   => false,
            ]
        );

        $builder->add(
            'email_frequency_number',
            NumberType::class,
            [
                'scale'      => 0,
                'label'      => 'mautic.lead.list.frequency.number',
                'label_attr' => ['class' => 'form-label'],
                'required'   => false,
                'attr'       => [
                    'class' => 'form-control frequency',
                ],
            ]
        );
        $builder->add(
            'email_frequency_time',
            SegmentedControlType::class,
            [
                'choices'           => [
                    'day'   => 'DAY',
                    'week'  => 'WEEK',
                    'month' => 'MONTH',
                ],
                'label'      => 'mautic.lead.list.frequency.times',
                'label_attr' => ['class' => 'form-label'],
                'required'   => false,
                'multiple'   => false,
            ]
        );
        $builder->add(
            'show_contact_segments',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.show.contact.segments',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.show.contact.segments.tooltip',
                ],
                'data'       => !empty($options['data']['show_contact_segments']),
                'required'   => false,
            ]
        );
        $builder->add(
            'show_contact_preferences',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.show.preference.options',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.show.preference.options.tooltip',
                ],
                'data'       => !empty($options['data']['show_contact_preferences']),
                'required'   => false,
            ]
        );
        $builder->add(
            'show_contact_frequency',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.show.contact.frequency',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.show.contact.frequency.tooltip',
                ],
                'data'       => !empty($options['data']['show_contact_frequency']),
                'required'   => false,
            ]
        );
        $builder->add(
            'show_contact_pause_dates',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.show.contact.pause.dates',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.show.contact.pause.dates.tooltip',
                ],
                'data'       => !empty($options['data']['show_contact_pause_dates']),
                'required'   => false,
            ]
        );
        $builder->add(
            'show_contact_categories',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.show.contact.categories',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.show.contact.categories.tooltip',
                ],
                'data'       => !empty($options['data']['show_contact_categories']),
                'required'   => false,
            ]
        );
        $builder->add(
            'show_contact_preferred_channels',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.show.contact.preferred.channels',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.show.contact.preferred.channels',
                ],
                'data'       => !empty($options['data']['show_contact_preferred_channels']),
                'required'   => false,
            ]
        );

        $builder->add(
            'email_draft_enabled',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.enable.draft',
                'label_attr' => ['class' => 'form-label'],
                'data'       => $options['data']['email_draft_enabled'] ?? false,
                'required'   => false,
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.enable.draft.tooltip',
                ],
            ]
        );

        $builder->add(
            'validate_unsubscribe_emails',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.config.validate_unsubscribe_emails',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.validate_unsubscribe_emails.tooltip',
                ],
                'data'       => $options['data']['validate_unsubscribe_emails'] ?? true,
                'required'   => false,
            ]
        );
    }

    public function getBlockPrefix(): string
    {
        return 'emailconfig';
    }
}
