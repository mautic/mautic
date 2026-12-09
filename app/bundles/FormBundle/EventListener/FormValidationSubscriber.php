<?php

namespace Mautic\FormBundle\EventListener;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\FormBundle\Event as Events;
use Mautic\FormBundle\Form\Type\FormFieldCheckboxGroupType;
use Mautic\FormBundle\Form\Type\FormFieldEmailType;
use Mautic\FormBundle\Form\Type\FormFieldTelType;
use Mautic\FormBundle\FormEvents;
use Mautic\FormBundle\Helper\PhoneCountryValidationHelper;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Intl\Countries;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class FormValidationSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private TranslatorInterface $translator,
        private CoreParametersHelper $coreParametersHelper,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            FormEvents::FORM_ON_BUILD    => ['onFormBuilder', 0],
            FormEvents::ON_FORM_VALIDATE => ['onFormValidate', 0],
        ];
    }

    /**
     * Add a simple email form.
     */
    public function onFormBuilder(Events\FormBuilderEvent $event): void
    {
        $event->addValidator(
            'phone.validation',
            [
                'eventName' => FormEvents::ON_FORM_VALIDATE,
                'fieldType' => 'tel',
                'formType'  => FormFieldTelType::class,
            ]
        );

        if (!empty($this->coreParametersHelper->get('do_not_submit_emails'))
            || !empty($this->coreParametersHelper->get('blocked_free_email_providers'))
        ) {
            $event->addValidator(
                'email.validation',
                [
                    'eventName' => FormEvents::ON_FORM_VALIDATE,
                    'fieldType' => 'email',
                    'formType'  => FormFieldEmailType::class,
                ]
            );
        }

        $event->addValidator(
            'checkboxgrp.validation',
            [
                'eventName' => FormEvents::ON_FORM_VALIDATE,
                'fieldType' => 'checkboxgrp',
                'formType'  => FormFieldCheckboxGroupType::class,
            ]
        );
    }

    /**
     * Custom validation.
     */
    public function onFormValidate(Events\ValidationEvent $event): void
    {
        $value = $event->getValue();

        if (!empty($value)) {
            $this->fieldEmailValidation($event);
        }

        $this->fieldTelValidation($event);
        $this->fieldCheckboxGroupValidation($event);
    }

    private function fieldEmailValidation(Events\ValidationEvent $event): void
    {
        $field = $event->getField();
        $value = $event->getValue();

        if ('email' !== $field->getType()) {
            return;
        }

        if (!empty($field->getValidation()['donotsubmit']) && $this->isDoNotSubmitEmail((string) $value, (array) $this->coreParametersHelper->get('do_not_submit_emails'))) {
            $validationMsg = $field->getValidation()['donotsubmit_validationmsg'] ?? $this->translator->trans('mautic.form.submission.email.donotsubmit.invalid', [], 'validators');
            $event->failedValidation($validationMsg);
        }

        if (!empty($field->getValidation()['blockfreeemail'])) {
            $blockedProviders = $this->coreParametersHelper->get('blocked_free_email_providers') ?? [];
            $domain           = strtolower(substr(strrchr($value, '@'), 1));
            if ($domain && in_array($domain, $blockedProviders, true)) {
                $validationMsg = $field->getValidation()['blockfreeemail_validationmsg'] ?? $this->translator->trans('mautic.form.submission.email.freeproviders.invalid', [], 'validators');
                $event->failedValidation($validationMsg);
            }
        }
    }

    /**
     * @param array<int, mixed> $filters
     */
    private function isDoNotSubmitEmail(string $email, array $filters): bool
    {
        $email  = strtolower(trim($email));
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));

        foreach ($filters as $filter) {
            $filter = strtolower(trim((string) $filter));

            if ('' === $filter) {
                continue;
            }

            if (fnmatch($filter, $email, FNM_CASEFOLD)) {
                return true;
            }

            if ('' !== $domain && !str_contains($filter, '@') && fnmatch($filter, $domain, FNM_CASEFOLD)) {
                return true;
            }
        }

        return false;
    }

    private function fieldTelValidation(Events\ValidationEvent $event): void
    {
        $field = $event->getField();

        if ('tel' !== $field->getType() || '' === trim((string) $event->getValue())) {
            return;
        }

        $validation = $field->getValidation() ?? [];

        if (!$this->rejectInvalidCountryPhone($event, $validation)) {
            $this->validateInternationalPhone($event, $validation);
        }
    }

    /**
     * @param array<string, mixed> $validation
     */
    private function rejectInvalidCountryPhone(Events\ValidationEvent $event, array $validation): bool
    {
        $countryCode = (string) ($validation['country'] ?? '');

        if (!PhoneCountryValidationHelper::isSupportedCountry($countryCode)
            || PhoneCountryValidationHelper::isValidForCountry((string) $event->getValue(), $countryCode)
        ) {
            return false;
        }

        if (isset($validation['country_validationmsg']) && '' !== $validation['country_validationmsg']) {
            $event->failedValidation($validation['country_validationmsg']);

            return true;
        }

        $event->failedValidation(
            $this->translator->trans(
                'mautic.form.submission.phone.invalid_country',
                ['%country%' => Countries::getName($countryCode, $this->translator->getLocale())],
                'validators'
            )
        );

        return true;
    }

    /**
     * @param array<string, mixed> $validation
     */
    private function validateInternationalPhone(Events\ValidationEvent $event, array $validation): void
    {
        if (empty($validation['international'])) {
            return;
        }

        try {
            PhoneNumberUtil::getInstance()->parse((string) $event->getValue(), PhoneNumberUtil::UNKNOWN_REGION);
        } catch (NumberParseException) {
            if (isset($validation['international_validationmsg']) && '' !== $validation['international_validationmsg']) {
                $event->failedValidation($validation['international_validationmsg']);

                return;
            }

            $event->failedValidation($this->translator->trans('mautic.form.submission.phone.invalid', [], 'validators'));
        }
    }

    private function fieldCheckboxGroupValidation(Events\ValidationEvent $event): void
    {
        $field = $event->getField();
        if ('checkboxgrp' !== $field->getType()) {
            return;
        }

        $value       = $event->getValue();
        $selectedCnt = 0;

        if (!is_array($value)) {
            $value = [$value];
        }

        foreach ($value as $v) {
            if ('' !== $v && null !== $v) {
                ++$selectedCnt;
            }
        }

        $validation = $field->getValidation();

        if (!empty($validation['minimum']) && $selectedCnt < (int) $validation['minimum']) {
            $message = !empty($validation['min_message'])
                ? $validation['min_message']
                : $this->translator->trans(
                    'mautic.form.submission.checkboxgrp.minimum',
                    ['%min%' => (int) $validation['minimum']],
                    'validators'
                );

            $event->failedValidation($message);

            return;
        }

        if (!empty($validation['maximum']) && $selectedCnt > (int) $validation['maximum']) {
            $message = !empty($validation['max_message'])
                ? $validation['max_message']
                : $this->translator->trans(
                    'mautic.form.submission.checkboxgrp.maximum',
                    ['%max%' => (int) $validation['maximum']],
                    'validators'
                );

            $event->failedValidation($message);
        }
    }
}
