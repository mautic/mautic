<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Helper;

/**
 * The copy of an email that recipients pass on only exists for an email that offers it with one of these tokens.
 */
final class ForwardTokenHelper
{
    public const TOKENS = ['{forward_text}', '{forward_url}'];

    /**
     * Links that only make sense for the person the email was sent to.
     */
    private const RECIPIENT_LINK_REGEX = '/<a\b[^>]*\bhref\s*=\s*(["\'])\s*\{(?:unsubscribe_url|dnc_url|resubscribe_url)\}\s*\1[^>]*>.*?<\/a>/is';

    public static function isOfferedIn(?string ...$contents): bool
    {
        foreach ($contents as $content) {
            foreach (self::TOKENS as $token) {
                if (null !== $content && str_contains($content, $token)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whoever gets the copy has nothing to unsubscribe from, so a link built around one of the recipient's own URLs
     * is left out with its text, instead of staying as a link that leads nowhere.
     */
    public static function removeRecipientLinks(string $content): string
    {
        return (string) preg_replace(self::RECIPIENT_LINK_REGEX, '', $content);
    }
}
