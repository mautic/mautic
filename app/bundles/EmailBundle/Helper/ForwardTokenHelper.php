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
     * Space between the links of a footer. Possessive, like the rest of the search, so content that only looks like
     * a link or a separator is read once instead of again from every position.
     */
    private const string SPACE = '(?:\s|&nbsp;)*+';

    private const string RECIPIENT_TOKEN = '\{(?:unsubscribe_url|dnc_url|resubscribe_url)\}';

    /**
     * Links that only make sense for the person the email was sent to. The text of a link stops at the next link.
     * The address may be written without quotes, which HTML allows for a value without spaces.
     */
    private const string RECIPIENT_LINK = '<a\b(?>[^<>]*?(?<![\w-])href\s*+=\s*+)(?:["\']\s*+'.self::RECIPIENT_TOKEN.'\s*+["\']|'.self::RECIPIENT_TOKEN.'(?=[\s>]))[^<>]*+>(?>[^<]+|<(?!\/?a\b))*+<\/a>';

    /**
     * The bar that footers put between their links, on its own or wrapped in a span.
     */
    private const string BAR = '(?:<span\b[^<>]*+>'.self::SPACE.'\|'.self::SPACE.'<\/span>|\|)';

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
     * A slot offers the copy only while the email shows it. A token left behind in a slot that the email no longer
     * uses was sent to nobody. Every variant of a used slot counts, because the recipients it matched got the link.
     * The slot is looked for the way sending finds it: in any case, and with its braces or quotes encoded.
     * The slots are stored as they were sent to the API, so one that isn't what a slot looks like offers nothing.
     *
     * @param array<mixed> $slots
     */
    public static function isOfferedInSlots(array $slots, ?string ...$contents): bool
    {
        $used = implode('', array_filter($contents, is_string(...)));
        $used .= html_entity_decode((string) preg_replace('/%7B(.*?)(?:%3D|=)(.*?)%7D/i', '{$1=$2}', $used));

        return array_any($slots, static function (mixed $slot) use ($used): bool {
            if (!is_array($slot) || !is_string($slot['tokenName'] ?? null)) {
                return false;
            }

            $variants = is_array($slot['filters'] ?? null) ? array_filter($slot['filters'], is_array(...)) : [];
            $contents = array_filter([$slot['content'] ?? null, ...array_column($variants, 'content')], is_string(...));

            return false !== stripos($used, '{dynamiccontent="'.$slot['tokenName'].'"}') && self::isOfferedIn(...array_values($contents));
        });
    }

    /**
     * The form a language code is compared in, where `pt-BR`, `pt_BR` and `pt_br` are one language.
     */
    public static function normalizeLanguage(string $language): string
    {
        return str_replace('-', '_', strtolower(trim($language)));
    }

    /**
     * Whoever gets the copy has nothing to unsubscribe from, so a link built around one of the recipient's own URLs
     * is left out with its text, instead of staying as a link that leads nowhere. One separator next to the link
     * goes with it, so the links that stay don't end up with two bars between them.
     */
    public static function removeRecipientLinks(string $content): string
    {
        $separator = self::SPACE.self::BAR.self::SPACE;
        // A separator before the link is only looked for where its space starts
        $pattern   = '/(?<!\s)(?<!&nbsp;)'.$separator.self::RECIPIENT_LINK.'|'.self::RECIPIENT_LINK.'(?:'.$separator.')?/is';

        // The tokens of these links are emptied for the copy as well, so the content is safe to show as it is
        return preg_replace($pattern, '', $content) ?? $content;
    }
}
