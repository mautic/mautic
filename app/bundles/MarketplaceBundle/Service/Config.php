<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\Service;

use Mautic\CoreBundle\Helper\CoreParametersHelper;

class Config
{
    public const MARKETPLACE_ENABLED           = 'marketplace_enabled';

    public const MARKETPLACE_WEBSITE_URL       = 'marketplace_website_url';

    public const MARKETPLACE_REGISTRY_URL      = 'marketplace_registry_url';

    public const MARKETPLACE_MEDIA_URL         = 'marketplace_media_url';

    public function __construct(
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
    }

    public function marketplaceIsEnabled(): bool
    {
        return (bool) $this->coreParametersHelper->get(self::MARKETPLACE_ENABLED);
    }

    public function getMarketplaceWebsiteUrl(): string
    {
        return $this->coreParametersHelper->get(self::MARKETPLACE_WEBSITE_URL);
    }

    /**
     * Base URL of the marketplace application, which fronts the package registry.
     *
     * Deliberately a different parameter from the old marketplace_api_base: that one pointed
     * straight at the storage backend, so a stale value carried over from an older install
     * would silently 404 against these routes.
     */
    public function getRegistryUrl(): string
    {
        return rtrim((string) $this->coreParametersHelper->get(self::MARKETPLACE_REGISTRY_URL), '/');
    }

    public function getBannerUrl(?string $banner): ?string
    {
        if (null === $banner || '' === $banner) {
            return null;
        }

        if (filter_var($banner, FILTER_VALIDATE_URL) && 'https' === strtolower((string) parse_url($banner, PHP_URL_SCHEME))) {
            return $banner;
        }

        if (!str_starts_with($banner, 'package-media/')) {
            return null;
        }

        return rtrim((string) $this->coreParametersHelper->get(self::MARKETPLACE_MEDIA_URL), '/').'/'.$banner;
    }

    /**
     * @param list<mixed> $gallery
     *
     * @return list<array{src: string, alt: string}>
     */
    public function getGalleryImages(array $gallery): array
    {
        $images = [];
        foreach ($gallery as $item) {
            if (!is_array($item)) {
                continue;
            }

            $url = $item['url'] ?? $item['src'] ?? null;
            $src = is_string($url) ? $this->getBannerUrl($url) : null;
            if (null !== $src) {
                $images[] = ['src' => $src, 'alt' => is_string($item['alt'] ?? null) ? $item['alt'] : ''];
            }
        }

        return $images;
    }

    public function isComposerEnabled(): bool
    {
        return $this->coreParametersHelper->get('composer_updates', false);
    }
}
