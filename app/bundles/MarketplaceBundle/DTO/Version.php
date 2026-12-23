<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\DTO;

use Composer\Semver\VersionParser;

final class Version
{
    public function __construct(
        public string $version,
        public array $license,
        public \DateTimeInterface $time,
        public string $homepage,
        public string $issues,
        public string $wiki,
        public array $require,
        public array $keywords,
        public ?string $type,
        public ?string $directoryName,
        public ?string $displayName,
        public array $extra = [],
        public array $authors = [],
        public array $support = [],
        public array $funding = [],
        public ?string $supportedMauticVersions = null,
    ) {
    }

    /**
     * @param array<string, mixed> $array
     */
    public static function fromArray(array $array): self
    {
        return new self(
            $array['version'],
            $array['license'] ?? [],
            new \DateTimeImmutable($array['time'] ?? 'now'),
            $array['homepage'] ?? '',
            $array['support']['issues'] ?? '',
            $array['support']['wiki'] ?? '',
            $array['require'] ?? [],
            $array['keywords'] ?? [],
            $array['type'] ?? null,
            $array['extra']['install-directory-name'] ?? null,
            $array['extra']['display-name'] ?? $array['extra']['display_name'] ?? null,
            $array['extra'] ?? [],
            $array['authors'] ?? [],
            $array['support'] ?? [],
            $array['funding'] ?? [],
            is_string($array['smv'] ?? null) ? $array['smv'] : null,
        );
    }

    /**
     * @return list<string>
     */
    public function getMauticVersionConstraints(): array
    {
        $constraints = preg_split('/\s*\|\|?\s*/', trim($this->supportedMauticVersions ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $parser      = new VersionParser();

        return array_values(array_filter(array_unique($constraints), static function (string $constraint) use ($parser): bool {
            try {
                $parser->parseConstraints($constraint);

                return true;
            } catch (\UnexpectedValueException) {
                return false;
            }
        }));
    }

    /**
     * Consider a version stable if it is in SemVer fomrat "d.d.d".
     */
    public function isStable(): bool
    {
        return 1 === preg_match('/^(\d+\.)?(\d+\.)?(\*|\d+)$/', $this->version);
    }

    /**
     * Consider a version pre-release if it is in fomrat "d.d.d-s".
     */
    public function isPreRelease(): bool
    {
        return 1 === preg_match('#^(\d+\.)?(\d+\.)?(\d+)(-[a-z0-9]+)?$#i', $this->version);
    }
}
