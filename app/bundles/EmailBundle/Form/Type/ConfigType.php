<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Form\Type;

use Mautic\ConfigBundle\Form\Type\DsnType;
use Mautic\CoreBundle\Form\EventListener\CleanFormSubscriber;
use Mautic\CoreBundle\Form\Type\SegmentedControlType;
use Mautic\CoreBundle\Form\Type\SortableListType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use Mautic\EmailBundle\Helper\ForwardTokenHelper;
use Mautic\EmailBundle\Validator\Dsn;
use Mautic\EmailBundle\Validator\EmailOrEmailTokenList;
use Mautic\PageBundle\Form\Type\PreferenceCenterListType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Locale;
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
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventSubscriber(
            new CleanFormSubscriber(
                [
                    'mailer_from_email'      => 'email',
                    'mailer_return_path'     => 'email',
                    'default_signature_text' => 'html',
                    'unsubscribe_text'       => 'html',
                    'unsubscribe_message'    => 'html',
                    'resubscribe_message'    => 'html',
                    'webview_text'           => 'html',
                    'forward_text'           => 'html',
                    'forward_mail_subject'   => 'html',
                    'forward_mail_body'      => 'html',
                    // Encode special chars to keep congruent with Email entity custom headers
                    'mailer_custom_headers'  => 'clean',
                ]
            )
        );

        $builder->add(
            'unsubscribe_text',
            TextareaType::class,
            [
                'label'      => 'mautic.email.config.unsubscribe_text',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.unsubscribe_text.tooltip',
                ],
                'required'   => false,
                'data'       => (array_key_exists('unsubscribe_text', $options['data']) && !empty($options['data']['unsubscribe_text']))
                    ? $options['data']['unsubscribe_text']
                    : $this->translator->trans(
                        'mautic.email.unsubscribe.text',
                        ['%link%' => '|URL|']
                    ),
            ]
        );

        $builder->add(
            'webview_text',
            TextareaType::class,
            [
                'label'      => 'mautic.email.config.webview_text',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.webview_text.tooltip',
                ],
                'required'   => false,
                'data'       => (array_key_exists('webview_text', $options['data']) && !empty($options['data']['webview_text']))
                    ? $options['data']['webview_text']
                    : $this->translator->trans(
                        'mautic.email.webview.text',
                        ['%link%' => '|URL|']
                    ),
            ]
        );

        $builder->add(
            'forward_text',
            TextareaType::class,
            [
                'label'      => 'mautic.email.config.forward_text',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.forward_text.tooltip',
                ],
                'required'   => false,
                'data'       => (isset($options['data']['forward_text']) && '' !== $options['data']['forward_text'])
                    ? $options['data']['forward_text']
                    : $this->translator->trans(
                        'mautic.email.forward.text',
                        ['%link%' => '|URL|']
                    ),
            ]
        );

        foreach (['forward_mail_subject', 'forward_mail_body'] as $field) {
            $builder->add(
                $field,
                SortableListType::class,
                [
                    'required'            => false,
                    'label'               => 'mautic.email.config.'.$field,
                    'attr'                => [
                        'tooltip' => 'mautic.email.config.'.$field.'.tooltip',
                    ],
                    'option_required'     => false,
                    'with_labels'         => true,
                    'key_value_pairs'     => true, // the language is the key
                    'constraint_callback' => new Callback($this->validateLanguagesAreUnique(...)),
                    'entry_extra_options' => [
                        'label_placeholder' => 'mautic.email.config.forward_mail.language',
                        'value_placeholder' => 'mautic.email.config.'.$field.'.value',
                        // A text made up from the language code would end up in the message
                        'generate_value'    => false,
                        // Locale lets an empty language through, and a row without one would be dropped without a word
                        'label_constraints' => [
                            new NotBlank(message: 'mautic.email.config.forward_mail.language.invalid'),
                            new Locale(message: 'mautic.email.config.forward_mail.language.invalid', canonicalize: true),
                        ],
                        'value_constraints' => [new NotBlank(message: 'mautic.email.config.forward_mail.text.required')],
                        // Shown under the row they belong to, so the row doesn't only turn red
                        'error_bubbling'    => false,
                    ],
                ]
            );
        }

        $builder->add(
            'unsubscribe_message',
            TextareaType::class,
            [
                'label'      => 'mautic.email.config.unsubscribe_message',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.unsubscribe_message.tooltip',
                ],
                'required'   => false,
                'data'       => (array_key_exists('unsubscribe_message', $options['data']) && !empty($options['data']['unsubscribe_message']))
                    ? $options['data']['unsubscribe_message']
                    : $this->translator->trans(
                        'mautic.email.unsubscribed.success',
                        [
                            '%resubscribeUrl%' => '|URL|',
                            '%email%'          => '|EMAIL|',
                        ]
                    ),
            ]
        );

        $builder->add(
            'resubscribe_message',
            TextareaType::class,
            [
                'label'      => 'mautic.email.config.resubscribe_message',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.resubscribe_message.tooltip',
                ],
                'required'   => false,
                'data'       => (array_key_exists('resubscribe_message', $options['data']) && !empty($options['data']['resubscribe_message']))
                    ? $options['data']['resubscribe_message']
                    : $this->translator->trans(
                        'mautic.email.resubscribed.success',
                        [
                            '%unsubscribeUrl%' => '|URL|',
                            '%email%'          => '|EMAIL|',
                        ]
                    ),
            ]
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

        $builder->add(
            'default_signature_text',
            TextareaType::class,
            [
                'label'      => 'mautic.email.config.default_signature_text',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.config.default_signature_text.tooltip',
                ],
                'required'   => false,
                'data'       => (!empty($options['data']['default_signature_text']))
                    ? $options['data']['default_signature_text']
                    : $this->translator->trans(
                        'mautic.email.default.signature',
                        [
                            '%from_name%' => '|FROM_NAME|',
                        ]
                    ),
            ]
        );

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

    /**
     * The languages are compared the way they are read when the message is built, where `pt-BR` and `pt_BR` are one
     * language. Two rows for one language would leave only the last text, so the later row is the one to change.
     */
    private function validateLanguagesAreUnique(mixed $rows, ExecutionContextInterface $context): void
    {
        $languages = [];
        foreach (is_array($rows) ? $rows : [] as $index => $row) {
            $language = is_array($row) && is_string($row['label'] ?? null) ? ForwardTokenHelper::normalizeLanguage($row['label']) : '';
            if ('' === $language) {
                continue;
            }

            if (isset($languages[$language])) {
                $context->buildViolation('mautic.email.config.forward_mail.language.duplicate')
                    ->atPath('['.$index.'][label]')
                    ->addViolation();
            }

            $languages[$language] = true;
        }
    }

    public function getBlockPrefix(): string
    {
        return 'emailconfig';
    }
}
