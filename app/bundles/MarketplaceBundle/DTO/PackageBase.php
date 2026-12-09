<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\DTO;

final class PackageBase
{
    public function __construct(
        /**
         * Original name in format "vendor/name".
         */
        public string $name,
        public ?string $url,
        public ?string $repository,
        public ?string $description,
        public int $downloads,
        public int $favers,
        public float $averageRating,
        public int $reviewCount,
        /**
         * E.g. mautic-plugin.
         */
        public ?string $type,
        public ?string $displayName = null,
        public ?string $headline = null,
        public ?string $bannerUrl = null,
    ) {
    }

    /**
     * @param array<string, mixed> $array
     */
    public static function fromArray(array $array): self
    {
        $bannerUrl = $array['banner_url'] ?? null;
        $bannerUrl = is_string($bannerUrl)
            && str_starts_with($bannerUrl, 'https://')
            && false !== filter_var($bannerUrl, FILTER_VALIDATE_URL) ? $bannerUrl : null;

        return new self(
            $array['name'],
            $array['url'] ?? '',
            $array['repository'] ?? null,
            $array['description'] ?? null,
            (int) ($array['downloads'] ?? 0),
            (int) ($array['favers'] ?? 0),
            (float) ($array['average_rating'] ?? 0),
            (int) ($array['total_review'] ?? $array['total_reviews'] ?? $array['reviewCount'] ?? 0),
            $array['type'] ?? null,
            $array['display_name'] ?? $array['displayname'] ?? null,
            $array['headline'] ?? null,
            $bannerUrl,
        );
    }

    /**
     * Just an alias to getName(). Used in Mautic helpers.
     */
    public function getId(): string
    {
        return $this->name;
    }

    /**
     * Used in Mautic helpers.
     */
    public function getName(): string
    {
        return $this->name;
    }

    public function getPackageName(): string
    {
        [, $packageName] = explode('/', $this->name);

        return $packageName;
    }

    public function getHumanPackageName(): string
    {
        if ($this->displayName) {
            return $this->displayName;
        }

        return utf8_ucwords(str_replace('-', ' ', $this->getPackageName()));
    }

    public function getVendorName(): string
    {
        [$vendor] = explode('/', $this->name);

        return $vendor;
    }
}
