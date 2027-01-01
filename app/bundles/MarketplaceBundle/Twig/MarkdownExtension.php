<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\Twig;

use League\CommonMark\GithubFlavoredMarkdownConverter;
use Twig\Attribute\AsTwigFilter;

final class MarkdownExtension
{
    private ?GithubFlavoredMarkdownConverter $converter = null;

    #[AsTwigFilter(name: 'marketplace_markdown')]
    public function render(mixed $markdown): string
    {
        if (!is_string($markdown) || '' === trim($markdown)) {
            return '';
        }

        $this->converter ??= new GithubFlavoredMarkdownConverter([
            'html_input'         => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level'  => 20,
        ]);

        return (string) $this->converter->convert($markdown);
    }

    /**
     * The result can contain markup decoded from entities, so it must only be printed auto-escaped, never with |raw.
     */
    #[AsTwigFilter(name: 'marketplace_plain_text')]
    public function plainText(mixed $markdown): string
    {
        if (is_string($markdown)) {
            $markdown = mb_scrub($markdown, 'UTF-8');
        }

        $text = strip_tags($this->render($markdown));

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
