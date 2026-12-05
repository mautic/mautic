<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Helper;

final class LocalizedTextHelper
{
    /** @param array<mixed> $translations */
    public static function resolve(array $translations, ?string ...$locales): ?string
    {
        foreach ($locales as $locale) {
            if (null === $locale || '' === $locale) {
                continue;
            }

            $locale = str_replace('-', '_', $locale);
            foreach (array_unique([$locale, explode('_', $locale)[0]]) as $candidate) {
                $value = $translations[$candidate] ?? null;
                if (is_string($value) && '' !== trim($value)) {
                    return $value;
                }
            }
        }

        return null;
    }
}
