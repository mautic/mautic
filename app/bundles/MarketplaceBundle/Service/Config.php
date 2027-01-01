<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\Service;

use Mautic\CoreBundle\Helper\CoreParametersHelper;

final readonly class Config
{
    public const string MARKETPLACE_ENABLED           = 'marketplace_enabled';

    public const string MARKETPLACE_WEBSITE_URL       = 'marketplace_website_url';

    public const string MARKETPLACE_REGISTRY_URL      = 'marketplace_registry_url';

    public const string MARKETPLACE_MEDIA_URL         = 'marketplace_media_url';

    public function __construct(
        private CoreParametersHelper $coreParametersHelper,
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

    public function isComposerEnabled(): bool
    {
        return $this->coreParametersHelper->get('composer_updates', false);
    }

    public function getCatalogBannerUrl(?string $banner): ?string
    {
        $base = rtrim((string) $this->coreParametersHelper->get(self::MARKETPLACE_MEDIA_URL), '/');
        $url  = $this->getBannerUrl($banner);

        if (!str_starts_with($base, 'https://') || null === $url || !str_starts_with($url, $base.'/package-media/')) {
            return null;
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match('#(^|/)(\.|%2e){1,2}(/|$)|\\\\|%2f|%5c#i', $path)) {
            return null;
        }

        return false !== filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }
}
