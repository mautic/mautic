<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\Twig;

use League\CommonMark\GithubFlavoredMarkdownConverter;
use Twig\Attribute\AsTwigFilter;

final class MarkdownExtension
{
    #[AsTwigFilter(name: 'marketplace_markdown')]
    public function render(mixed $markdown): string
    {
        if (!is_string($markdown) || '' === trim($markdown)) {
            return '';
        }

        $converter = new GithubFlavoredMarkdownConverter([
            'html_input'         => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level'  => 20,
        ]);

        return (string) $converter->convert($markdown);
    }

    #[AsTwigFilter(name: 'marketplace_plain_text')]
    public function plainText(mixed $markdown): string
    {
        $text = strip_tags($this->render($markdown));

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
