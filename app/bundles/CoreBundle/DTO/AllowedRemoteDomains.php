<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\DTO;

use Mautic\CoreBundle\Helper\CoreParametersHelper;

/**
 * The domains that remote URLs may use when "validate_remote_domains" is on.
 */
final readonly class AllowedRemoteDomains
{
    /**
     * @param string[] $domains the allowed domains in lower case
     */
    private function __construct(
        private array $domains,
    ) {
    }

    /**
     * Returns the allowed domains of the configuration with the site's own domain, or null when every domain is allowed.
     *
     * @param CoreParametersHelper $coreParametersHelper the configuration
     */
    public static function fromConfiguration(CoreParametersHelper $coreParametersHelper): ?self
    {
        if (!$coreParametersHelper->get('validate_remote_domains')) {
            return null;
        }

        $domains = array_map(strtolower(...), $coreParametersHelper->get('allowed_remote_domains'));

        if ($siteDomain = self::getDomain((string) $coreParametersHelper->get('site_url'))) {
            $domains[] = $siteDomain;
        }

        return new self($domains);
    }

    /**
     * Checks whether the domain of a URL is one of the allowed domains.
     *
     * @param string $url the remote URL
     */
    public function isAllowed(string $url): bool
    {
        $domain = self::getDomain($url);

        return '' !== $domain && in_array($domain, $this->domains, true);
    }

    /**
     * Returns the domain of a URL in lower case, or an empty string when it has none.
     *
     * @param string $url the remote URL
     */
    public static function getDomain(string $url): string
    {
        return strtolower(parse_url($url, PHP_URL_HOST) ?: '');
    }
}
