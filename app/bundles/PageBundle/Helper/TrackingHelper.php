<?php

namespace Mautic\PageBundle\Helper;

use Mautic\CacheBundle\Cache\CacheProvider;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\Serializer;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Psr\Cache\InvalidArgumentException;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class TrackingHelper
{
    public function __construct(
        private ContactTracker $contactTracker,
        private CacheProvider $cache,
        private CoreParametersHelper $coreParametersHelper,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * @return array<string, 'facebook_pixel'|'google_analytics'>
     */
    public function getEnabledServices(): array
    {
        $keys = [
            'google_analytics' => 'Google Analytics',
            'facebook_pixel'   => 'Facebook Pixel',
        ];
        $result = [];
        foreach ($keys as $key => $service) {
            if ($id = $this->coreParametersHelper->get($key.'_id')) {
                $result[$service] = $key;
            }
        }

        return $result;
    }

    private function getCacheKey(): ?string
    {
        $lead = $this->contactTracker->getContact();

        return $lead instanceof Lead ? 'mtc-tracking-pixel-events-'.$lead->getId() : null;
    }

    /**
     * @param mixed[] $values
     *
     * @throws InvalidArgumentException
     */
    public function updateCacheItem(array $values): void
    {
        $cacheKey = $this->getCacheKey();
        if (null !== $cacheKey) {
            $item = $this->cache->getItem($cacheKey);
            $item->set(serialize(array_merge($values, $this->getCacheItem())));
            $item->expiresAfter(86400); // one day in seconds

            $this->cache->save($item);
        }
    }

    /**
     * @return mixed[]
     *
     * @throws InvalidArgumentException
     */
    public function getCacheItem(bool $remove = false): array
    {
        $cacheKey   = $this->getCacheKey();
        $cacheValue = [];

        if (null !== $cacheKey) {
            $item = $this->cache->getItem($cacheKey);
            if ($item->isHit()) {
                $cacheValue = Serializer::decode($item->get(), ['allowed_classes' => false]);
                if ($remove) {
                    $this->cache->deleteItem($cacheKey);
                }
            }
        }

        return (array) $cacheValue;
    }

    /**
     * @param 'facebook_pixel'|'google_analytics' $service
     */
    public function displayInitCode(string $service): mixed
    {
        $pixelId = $this->coreParametersHelper->get($service.'_id');

        if ($pixelId && $this->coreParametersHelper->get($service.'_landingpage_enabled') && $this->isLandingPage()) {
            return $pixelId;
        }
        if ($pixelId && $this->coreParametersHelper->get($service.'_trackingpage_enabled') && !$this->isLandingPage()) {
            return $pixelId;
        }

        return false;
    }

    public function getLead(): ?Lead
    {
        return $this->contactTracker->getContact();
    }

    public function getAnonymizeIp(): bool
    {
        return (bool) $this->coreParametersHelper->get('google_analytics_anonymize_ip');
    }

    private function isLandingPage(): bool
    {
        $server = $this->requestStack->getCurrentRequest()->server;

        return str_contains((string) $server->get('HTTP_REFERER'), $this->coreParametersHelper->get('site_url'));
    }
}
