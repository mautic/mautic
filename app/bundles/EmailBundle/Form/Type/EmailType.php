<?php

namespace Mautic\EmailBundle\Form\Type;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Form\Type\AssetListType;
use Mautic\CategoryBundle\Form\Type\CategoryListType;
use Mautic\CoreBundle\Form\DataTransformer\IdToEntityModelTransformer;
use Mautic\CoreBundle\Form\EventListener\CleanFormSubscriber;
use Mautic\CoreBundle\Form\EventListener\FormExitSubscriber;
use Mautic\CoreBundle\Form\Type\DynamicContentFilterType;
use Mautic\CoreBundle\Form\Type\FormButtonsType;
use Mautic\CoreBundle\Form\Type\PublishDownDateType;
use Mautic\CoreBundle\Form\Type\PublishUpDateType;
use Mautic\CoreBundle\Form\Type\SortableListType;
use Mautic\CoreBundle\Form\Type\ThemeListType;
use Mautic\CoreBundle\Form\Type\YesNoButtonGroupType;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\ThemeHelperInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Helper\EmailConfigInterface;
use Mautic\EmailBundle\Helper\EmailDefaultsHelper;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Form\Type\FormListType;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Form\Type\LeadListType;
use Mautic\LeadBundle\Helper\FormFieldHelper;
use Mautic\PageBundle\Entity\Page;
use Mautic\PageBundle\Form\Type\PreferenceCenterListType;
use Mautic\ProjectBundle\Form\Type\ProjectType;
use Mautic\StageBundle\Entity\StageRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\LocaleType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractType<Email>
 */
final class EmailType extends AbstractType
{
    private readonly bool $isDraftEnabled;

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly EntityManagerInterface $em,
        private readonly CoreParametersHelper $coreParametersHelper,
        private readonly ThemeHelperInterface $themeHelper,
        private readonly CorePermissions $corePermissions,
        EmailConfigInterface $emailConfig,
        private readonly EmailDefaultsHelper $defaultsHelper,
        private readonly StageRepository $stageRepository,
    ) {
        $this->isDraftEnabled = $emailConfig->isDraftEnabled();
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventSubscriber(new CleanFormSubscriber(['content' => 'html', 'customHtml' => 'html', 'headers' => 'clean']));
        $builder->addEventSubscriber(new FormExitSubscriber('email.email', $options));

        $emailEntity =  $options['data'];
        \assert($emailEntity instanceof Email);

        // Apply only defaults that should be persisted on new emails, such as UTM tags.
        // Preference center fallback is resolved dynamically at unsubscribe time.
        $this->applyDefaultsForNewEmail($emailEntity);

        $builder->add(
            'name',
            TextType::class,
            [
                'label'      => 'mautic.email.form.internal.name',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => ['class' => 'form-control'],
            ]
        );

        $builder->add(
            'subject',
            TextType::class,
            [
                'label'      => 'mautic.email.subject',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'onBlur'  => 'Mautic.copySubjectToName(mQuery(this))',
                ],
            ]
        );

        $builder->add(
            'fromName',
            TextType::class,
            [
                'label'      => 'mautic.email.from_name',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'    => 'form-control',
                    'preaddon' => 'ri-user-6-fill',
                    'tooltip'  => 'mautic.email.from_name.tooltip',
                ],
                'required' => false,
            ]
        );

        $builder->add(
            'fromAddress',
            TextType::class,
            [
                'label'      => 'mautic.email.from_email',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'    => 'form-control',
                    'preaddon' => 'ri-mail-line',
                    'tooltip'  => 'mautic.email.from_email.tooltip',
                ],
                'required' => false,
            ]
        );

        $builder->add(
            'replyToAddress',
            TextType::class,
            [
                'label'      => 'mautic.email.reply_to_email',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'    => 'form-control',
                    'preaddon' => 'ri-mail-line',
                    'tooltip'  => 'mautic.email.reply_to_email.tooltip',
                ],
                'required' => false,
            ]
        );

        $builder->add(
            'bccAddress',
            TextType::class,
            [
                'label'      => 'mautic.email.bcc',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'    => 'form-control',
                    'preaddon' => 'ri-mail-line',
                    'tooltip'  => 'mautic.email.bcc.tooltip',
                ],
                'required' => false,
            ]
        );

        $builder->add(
            'useOwnerAsMailer',
            YesNoButtonGroupType::class,
            [
                'label'      => 'mautic.email.use.owner.as.mailer',
                'label_attr' => ['class' => 'form-label'],
                'data'       => $this->getUseOwnerAsMailerOrDefaultValue($emailEntity),
                'required'   => false,
                'attr'       => [
                    'data-global-mailer-is-onwer' => (string) $this->getGlobalMailerIsOwner(),
                    'class'                       => 'form-control mailer-is-owner-local',
                    'tooltip'                     => 'mautic.email.use.owner.as.mailer.tooltip',
                    'data-warning'                => $this->translator->trans(
                        'mautic.email.config.mailer.is.owner.local.warning',
                        ['%value%' => $this->translator->trans($this->getGlobalMailerIsOwner() ? 'mautic.core.yes' : 'mautic.core.no')]
                    ),
                ],
            ]
        );

        $builder->add(
            'sendToDnc',
            YesNoButtonGroupType::class,
            [
                'label'    => 'mautic.email.send.dnc.label',
                'attr'     => [
                    'onchange'               => 'Mautic.showSendToDncConfirmation(mQuery(this))',
                    'data-toggle'            => 'confirmation',
                    'data-message'           => $this->translator->trans('mautic.email.send.dnc.confirmation'),
                    'data-confirm-text'      => $this->translator->trans('mautic.email.send.dnc.confirmation.confirm.text'),
                    'data-confirm-callback'  => 'dismissConfirmation',
                    'data-cancel-text'       => $this->translator->trans('mautic.email.send.dnc.confirmation.cancel.text'),
                    'data-cancel-callback'   => 'setSendToDncToNo',
                    'data-confirm-btn-class' => 'btn btn-danger',
                    'tooltip'                => 'mautic.email.send.dnc.tooltip',
                    'readonly'               => !$this->corePermissions->isGranted('email:emails:sendtodnc'),
                ],
                'required' => false,
            ]
        );

        $builder->add(
            'trackingEnabled',
            YesNoButtonGroupType::class,
            [
                'label'    => 'mautic.email.tracking_enabled',
                'attr'     => [
                    'tooltip' => 'mautic.email.tracking_enabled.tooltip',
                ],
                'required' => false,
            ]
        );

        $builder->add(
            'utmTags',
            EmailUtmTagsType::class,
            [
                'label'      => 'mautic.email.utm_tags',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.email.utm_tags.tooltip',
                ],
                'required' => false,
            ]
        );

        $builder->add(
            'headers',
            SortableListType::class,
            [
                'required'        => false,
                'label'           => 'mautic.email.custom_headers',
                'attr'            => [
                    'tooltip' => 'mautic.email.custom_headers.tooltip',
                ],
                'option_required' => false,
                'with_labels'     => true,
                'key_value_pairs' => true, // do not store under a `list` key and use label as the key
            ]
        );

        $template = $emailEntity->getTemplate() ?? 'blank';
        if ($this->isDraftEnabled && $emailEntity->hasDraft() && !empty($emailEntity->getDraft()->getTemplate())) {
            $template = $emailEntity->getDraft()->getTemplate();
        }
        // If theme does not exist, set empty
        $template = $this->themeHelper->getCurrentTheme($template, 'email');

        $builder->add(
            'template',
            ThemeListType::class,
            [
                'feature' => 'email',
                'attr'    => [
                    'class'   => 'form-control not-chosen hidden',
                    'tooltip' => 'mautic.email.form.template.help',
                ],
                'data' => $template,
            ]
        );

        $canPublish = $this->corePermissions->hasPublishAccessForEntity($emailEntity, 'email:emails:publishown', 'email:emails:publishother');

        $isPublishOptions = [
            'data' => $emailEntity->isNew() ? $canPublish : $emailEntity->getIsPublished(),
        ];

        if (!$canPublish) {
            $isPublishOptions['disabled'] = true; // Duplicated here for Symfony validations
            $isPublishOptions['attr']     = ['disabled' => true]; // Duplicated here for the JS switch library
        }

        $builder->add('isPublished', YesNoButtonGroupType::class, $isPublishOptions);
        $builder->add('publishUp', PublishUpDateType::class, ['disabled' => !$canPublish]);
        $builder->add('publishDown', PublishDownDateType::class, ['disabled' => !$canPublish]);

        $builder->add(
            'plainText',
            TextareaType::class,
            [
                'label'      => 'mautic.email.form.plaintext',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'tooltip'              => 'mautic.email.form.plaintext.help',
                    'class'                => 'form-control',
                    'rows'                 => '15',
                    'data-token-callback'  => 'email:getBuilderTokens',
                    'data-token-activator' => '{',
                    'data-token-visual'    => 'false',
                ],
                'required' => false,
            ]
        );

        $html = $emailEntity->getCustomHtml();
        if ($this->isDraftEnabled && $emailEntity->hasDraft() && !empty($emailEntity->getDraft()->getHtml())) {
            $html = $emailEntity->getDraft()->getHtml();
        }
        $builder->add(
            'customHtml',
            TextareaType::class,
            [
                'label'      => 'mautic.email.form.body',
                'label_attr' => ['class' => 'form-label'],
                'required'   => false,
                'attr'       => [
                    'tooltip'              => 'mautic.email.form.body.help',
                    'class'                => 'form-control editor-builder-tokens builder-html editor-email',
                    'data-token-callback'  => 'email:getBuilderTokens',
                    'data-token-activator' => '{',
                    'rows'                 => '15',
                ],
                'data' => $html,
            ]
        );

        $transformer = new IdToEntityModelTransformer($this->em, Form::class, 'id');
        $builder->add(
            $builder->create(
                'unsubscribeForm',
                FormListType::class,
                [
                    'label'      => 'mautic.email.form.unsubscribeform',
                    'label_attr' => ['class' => 'form-label'],
                    'attr'       => [
                        'class'            => 'form-control',
                        'tooltip'          => 'mautic.email.form.unsubscribeform.tooltip',
                        'data-placeholder' => $this->translator->trans('mautic.core.form.chooseone'),
                    ],
                    'required'    => false,
                    'multiple'    => false,
                    'placeholder' => '',
                ]
            )
                ->addModelTransformer($transformer)
        );

        $transformer = new IdToEntityModelTransformer($this->em, Page::class, 'id');
        $builder->add(
            $builder->create(
                'preferenceCenter',
                PreferenceCenterListType::class,
                [
                    'label'      => 'mautic.email.form.preference_center',
                    'label_attr' => ['class' => 'form-label'],
                    'attr'       => [
                        'class'            => 'form-control',
                        'tooltip'          => 'mautic.email.form.preference_center.tooltip',
                        'data-placeholder' => $this->translator->trans('mautic.core.form.chooseone'),
                    ],
                    'required'    => false,
                    'multiple'    => false,
                    'placeholder' => '',
                ]
            )
                ->addModelTransformer($transformer)
        );

        $transformer = new IdToEntityModelTransformer($this->em, Email::class);
        $builder->add(
            $builder->create(
                'variantParent',
                HiddenType::class
            )->addModelTransformer($transformer)
        );

        $builder->add(
            $builder->create(
                'translationParent',
                HiddenType::class
            )->addModelTransformer($transformer)
        );

        $variantParent     = $emailEntity->getVariantParent();
        $translationParent = $emailEntity->getTranslationParent();
        $builder->add(
            'segmentTranslationParent',
            EmailListType::class,
            [
                'label'      => 'mautic.core.form.translation_parent',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.core.form.translation_parent.help',
                ],
                'required'       => false,
                'multiple'       => false,
                'email_type'     => 'list',
                'placeholder'    => 'mautic.core.form.translation_parent.empty',
                'top_level'      => 'translation',
                'variant_parent' => $variantParent ? $variantParent->getId() : null,
                'ignore_ids'     => [(int) $emailEntity->getId()],
                'mapped'         => false,
                'data'           => $translationParent ? $translationParent->getId() : null,
            ]
        );

        $builder->add(
            'templateTranslationParent',
            EmailListType::class,
            [
                'label'      => 'mautic.core.form.translation_parent',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class'   => 'form-control',
                    'tooltip' => 'mautic.core.form.translation_parent.help',
                ],
                'required'       => false,
                'multiple'       => false,
                'placeholder'    => 'mautic.core.form.translation_parent.empty',
                'top_level'      => 'translation',
                'variant_parent' => $variantParent ? $variantParent->getId() : null,
                'email_type'     => 'template',
                'ignore_ids'     => [(int) $emailEntity->getId()],
                'mapped'         => false,
                'data'           => $translationParent ? $translationParent->getId() : null,
            ]
        );

        $getDefaultWeight = static function (?Email $email): int {
            $parent = $email?->getVariantParent();

            if (!$email instanceof Email || !$parent instanceof Email) {
                return VariantType::DEFAULT_WEIGHT;
            }

            // An unsaved variant is not among the parent's children yet, so it is counted separately.
            return (int) floor(100 / (count($parent->getVariantChildren()) + ($email->isNew() ? 2 : 1)));
        };

        $variantSettingsModifier = function (FormEvent $event, bool $isParent, bool $isExisting = false, int $defaultWeight = VariantType::DEFAULT_WEIGHT, array $settings = []): void {
            $event->getForm()->add(
                'variantSettings',
                VariantType::class,
                [
                    'label'          => 'mautic.core.ab_test.form.abtest_settings',
                    'required'       => false,
                    'is_parent'      => $isParent,
                    'is_existing'    => $isExisting,
                    'data'           => $settings,
                    'default_weight' => $defaultWeight,
                ]
            );
        };

        // A new variant is cloned from its parent, so the parent's own weight must not become the variant's weight.
        $getVariantSettings = static function (Email $email): array {
            $settings = $email->getVariantSettings();

            if ($email->isNew()) {
                unset($settings['weight']);
            }

            return $settings;
        };

        // Building the form
        $builder->addEventListener(
            FormEvents::PRE_SET_DATA,
            function (FormEvent $event) use ($variantSettingsModifier, $getDefaultWeight, $getVariantSettings): void {
                /** @var Email $emailEntity */
                $emailEntity     = $event->getData();
                $variantChildren = $emailEntity->getVariantChildren();
                $isParent        = $variantChildren && count($variantChildren) > 0 || $emailEntity->isNew();
                $isExisting      = $emailEntity->getId() > 0;
                $variantSettingsModifier($event, $isParent, $isExisting, $getDefaultWeight($emailEntity), $getVariantSettings($emailEntity));
            }
        );

        // After submit
        $builder->addEventListener(
            FormEvents::PRE_SUBMIT,
            function (FormEvent $event) use ($variantSettingsModifier, $getDefaultWeight, $getVariantSettings): void {
                $data = $event->getData();

                /** @var Email $emailEntity */
                $emailEntity     = $event->getForm()->getData();
                $variantChildren = $emailEntity->getVariantChildren();
                $isParent        = $variantChildren && count($variantChildren) > 0;

                $variantSettingsModifier($event, $isParent, false, $getDefaultWeight($emailEntity), $getVariantSettings($emailEntity));

                $emailType = $data['emailType'] ?? null;

                if ('list' === $emailType && isset($data['segmentTranslationParent'])) {
                    $data['translationParent'] = $data['segmentTranslationParent'];
                } elseif (isset($data['templateTranslationParent'])) {
                    $data['translationParent'] = $data['templateTranslationParent'];
                }

                $event->setData($data);
            }
        );

        $builder->add(
            'category',
            CategoryListType::class,
            [
                'bundle' => 'email',
            ]
        );

        $transformer = new IdToEntityModelTransformer($this->em, LeadList::class, 'id', true);
        $builder->add(
            $builder->create(
                'lists',
                LeadListType::class,
                [
                    'label'      => 'mautic.email.form.list',
                    'label_attr' => ['class' => 'form-label'],
                    'attr'       => [
                        'class'        => 'form-control',
                        'data-show-on' => '{"emailform_segmentTranslationParent":[""]}',
                    ],
                    'multiple' => true,
                    'expanded' => false,
                    'required' => true,
                ]
            )
                ->addModelTransformer($transformer)
        );

        $builder->add(
            $builder->create(
                'excludedLists',
                LeadListType::class,
                [
                    'label'      => 'mautic.email.form.excluded_list',
                    'label_attr' => ['class' => 'form-label'],
                    'attr'       => [
                        'class' => 'form-control',
                    ],
                    'multiple'   => true,
                    'expanded'   => false,
                ]
            )
                ->addModelTransformer($transformer)
        );

        $builder->add(
            'language',
            LocaleType::class,
            [
                'label'      => 'mautic.core.language',
                'label_attr' => ['class' => 'form-label'],
                'attr'       => [
                    'class' => 'form-control',
                ],
                'required' => true,
            ]
        );

        $builder->add('projects', ProjectType::class);

        $transformer = new IdToEntityModelTransformer(
            $this->em,
            Asset::class,
            'id',
            true
        );
        $builder->add(
            $builder->create(
                'assetAttachments',
                AssetListType::class,
                [
                    'label'      => 'mautic.email.attachments',
                    'label_attr' => ['class' => 'form-label'],
                    'attr'       => [
                        'class'    => 'form-control',
                        'onchange' => 'Mautic.getTotalAttachmentSize();',
                        'tooltip'  => 'mautic.email.attachments.help',
                    ],
                    'multiple' => true,
                    'expanded' => false,
                ]
            )
                ->addModelTransformer($transformer)
        );

        $builder->add('sessionId', HiddenType::class);
        $builder->add('emailType', HiddenType::class);

        $extraButtons                      = [];
        $extraButtons['pre_extra_buttons'] = [
            [
                'name'  => 'builder',
                'label' => 'mautic.core.builder',
                'attr'  => [
                    'class'   => 'btn btn-tertiary btn-dnd btn-nospin text-interactive btn-builder',
                    'icon'    => 'ri-layout-line',
                    'onclick' => "Mautic.launchBuilder('{$this->getBlockPrefix()}', 'email');",
                ],
            ],
        ];

        $draftActionButtons = $this->getDraftActionButtons($emailEntity);
        if ([] !== $draftActionButtons) {
            $extraButtons['post_extra_buttons'] = $draftActionButtons;
        }
        $builder->add(
            'buttons',
            FormButtonsType::class,
            $extraButtons
        );

        $builder->add(
            $builder->create(
                'preheaderText',
                TextType::class,
                [
                    'label'      => 'mautic.email.preheader_text',
                    'label_attr' => ['class' => 'form-label'],
                    'attr'       => [
                        'class'    => 'form-control',
                        'tooltip'  => 'mautic.email.preheader_text.tooltip',
                    ],
                    'required'    => false,
                ]
            )
        );

        $builder->add(
            $builder->create(
                'preheaderText',
                TextType::class,
                [
                    'label'      => 'mautic.email.preheader_text',
                    'label_attr' => ['class' => 'form-label'],
                    'attr'       => [
                        'class'    => 'form-control',
                        'tooltip'  => 'mautic.email.preheader_text.tooltip',
                    ],
                    'required'    => false,
                ]
            )
        );

        if (!empty($options['update_select'])) {
            $builder->add(
                'updateSelect',
                HiddenType::class,
                [
                    'data'   => $options['update_select'],
                    'mapped' => false,
                ]
            );
        }

        $this->addDynamicContentField($builder);

        $builder->add('version', HiddenType::class, [
            'mapped' => false,
        ]);

        if (!empty($options['action'])) {
            $builder->setAction($options['action']);
        }
    }

    /**
     * @return mixed[]
     */
    private function getDraftActionButtons(Email $email): array
    {
        $draftActionButtons = [];
        if (false === $this->isDraftEnabled || empty($email->getId())) {
            return $draftActionButtons;
        }

        if ($email->hasDraft()) {
            $draftActionButtons[] = [
                'name'  => 'apply_draft',
                'label' => 'mautic.core.applydraft',
                'type'  => SubmitType::class,
                'attr'  => [
                    'class'   => 'btn btn-primary btn-apply-draft',
                    'icon'    => 'fa fa-files-o text-success',
                ],
            ];
            $draftActionButtons[] = [
                'name'  => 'discard_draft',
                'label' => 'mautic.core.discarddraft',
                'type'  => SubmitType::class,
                'attr'  => [
                    'class'   => 'btn btn-primary btn-discard-draft',
                    'icon'    => 'fa fa-trash text-danger',
                ],
            ];
        } else {
            $draftActionButtons[] = [
                'name'  => 'save_draft',
                'label' => 'mautic.core.saveasdraft',
                'type'  => SubmitType::class,
                'attr'  => [
                    'class'   => 'btn btn-primary btn-save-draft',
                    'icon'    => 'fa fa-file text-success',
                ],
            ];
        }

        return $draftActionButtons;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(
            [
                'data_class' => Email::class,
            ]
        );

        $resolver->setDefined(['update_select']);
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $stages       = $this->stageRepository->getSimpleList();
        $stageChoices = [];

        foreach ($stages as $stage) {
            $stageChoices[$stage['value']] = $stage['label'];
        }

        $view->vars['countries'] = FormFieldHelper::getCountryChoices();
        $view->vars['regions']   = FormFieldHelper::getRegionChoices();
        $view->vars['timezones'] = FormFieldHelper::getTimezonesChoices();
        $view->vars['locales']   = FormFieldHelper::getLocaleChoices();
        $view->vars['stages']    = $stageChoices;
    }

    public function getBlockPrefix(): string
    {
        return 'emailform';
    }

    /**
     * The owner as mailer value will be taken from the email entity unless the email is new.
     * If so, it will choose the value from the global configuration as default.
     */
    private function getUseOwnerAsMailerOrDefaultValue(Email $email): bool
    {
        return $email->getId() ? ((bool) $email->getUseOwnerAsMailer()) : $this->getGlobalMailerIsOwner();
    }

    private function getGlobalMailerIsOwner(): bool
    {
        return (bool) $this->coreParametersHelper->get('mailer_is_owner');
    }

    private function applyDefaultsForNewEmail(Email $emailEntity): void
    {
        if (!$emailEntity->isNew() || $emailEntity->getIsClone()) {
            return;
        }

        $this->defaultsHelper->applyDefaults($emailEntity);
    }

    private function addDynamicContentField(FormBuilderInterface $builder): void
    {
        $builder->add(
            'dynamicContent',
            CollectionType::class,
            [
                'entry_type'         => DynamicContentFilterType::class,
                'allow_add'          => true,
                'allow_delete'       => true,
                'label'              => false,
                'entry_options'      => [
                    'label' => false,
                ],
            ]
        );

        $builder->addEventListener(
            FormEvents::PRE_SUBMIT,
            function (FormEvent $event): void {
                $data = $event->getData();
                /** @var Email $entity */
                $entity = $event->getForm()->getData();

                if (empty($data['dynamicContent'])) {
                    $data['dynamicContent'] = $entity->getDefaultDynamicContent();
                    unset($data['dynamicContent'][0]['filters']['filter']);
                }

                foreach ($data['dynamicContent'] as $key => $dc) {
                    if (empty($dc['filters'])) {
                        $data['dynamicContent'][$key]['filters'] = $entity->getDefaultDynamicContent()[0]['filters'];
                    }
                }

                $event->setData($data);
            }
        );
    }
}
