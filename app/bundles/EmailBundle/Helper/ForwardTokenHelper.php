<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Helper;

/**
 * The copy of an email that recipients pass on only exists for an email that offers it with one of these tokens.
 */
final class ForwardTokenHelper
{
    public const array TOKENS = ['{forward_text}', '{forward_url}'];

    /**
     * Links that only make sense for the person the email was sent to.
     */
    private const string RECIPIENT_LINK = '<a\b[^>]*\bhref\s*=\s*["\']\s*\{(?:unsubscribe_url|dnc_url|resubscribe_url)\}\s*["\'][^>]*>.*?<\/a>';

    /**
     * The bar that footers put between their links, on its own or wrapped in a span, with the space around it.
     */
    private const string SEPARATOR = '(?:\s|&nbsp;)*(?:<span\b[^>]*>(?:\s|&nbsp;)*\|(?:\s|&nbsp;)*<\/span>|\|)(?:\s|&nbsp;)*';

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
     * is left out with its text, instead of staying as a link that leads nowhere. One separator next to the link
     * goes with it, so the links that stay don't end up with two bars between them.
     */
    public static function removeRecipientLinks(string $content): string
    {
        $pattern = '/'.self::SEPARATOR.self::RECIPIENT_LINK.'|'.self::RECIPIENT_LINK.'(?:'.self::SEPARATOR.')?/is';

        // The tokens of these links are emptied for the copy as well, so the content is safe to show as it is
        return preg_replace($pattern, '', $content) ?? $content;
    }
}
