<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\LocalizedTextHelper;

final class LocalizedConfigTextHelper
{
    public const string SUFFIX = '_translations';

    public const array KEYS = [
        'unsubscribe_text',
        'webview_text',
        'unsubscribe_message',
        'resubscribe_message',
        'default_signature_text',
    ];

    public static function get(CoreParametersHelper $coreParametersHelper, string $key, ?string $locale): string
    {
        $translations = $coreParametersHelper->get($key.self::SUFFIX);

        if (is_array($translations) && [] !== $translations) {
            $text = LocalizedTextHelper::resolve($translations, $locale, (string) $coreParametersHelper->get('locale'));
            if (null !== $text) {
                return $text;
            }
        }

        return (string) $coreParametersHelper->get($key);
    }

    public static function baseText(mixed $translations, string $systemLocale): string
    {
        if (!is_array($translations)) {
            return '';
        }

        $text = LocalizedTextHelper::resolve($translations, $systemLocale);
        if (null !== $text) {
            return $text;
        }

        foreach ($translations as $value) {
            if (is_string($value) && '' !== trim($value)) {
                return $value;
            }
        }

        return '';
    }
}
