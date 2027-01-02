<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Helper;

use Mautic\CacheBundle\Cache\CacheProviderInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Psr\Cache\InvalidArgumentException;

class SegmentCountCacheHelper
{
    public function __construct(
        private readonly CacheProviderInterface $cacheProvider,
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
    }

    /**
     * @throws InvalidArgumentException
     */
    public function getSegmentContactCount(int $segmentId): int
    {
        return (int) $this->cacheProvider->getItem($this->generateCacheKey($segmentId))->get();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function setSegmentContactCount(int $segmentId, int $count): void
    {
        $item = $this->cacheProvider->getItem($this->generateCacheKey($segmentId));
        $item->set($count);

        $ttl = $this->coreParametersHelper->get('segment_api_count_cache_ttl', 43200);
        if ($ttl) {
            $item->expiresAfter($ttl);
        }

        $this->cacheProvider->save($item);

        if ($this->hasSegmentIdForReCount($segmentId)) {
            $this->cacheProvider->deleteItem($this->generateCacheKeyForRecount($segmentId));
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public function hasSegmentContactCount(int $segmentId): bool
    {
        return $this->cacheProvider->hasItem($this->generateCacheKey($segmentId));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function hasSegmentIdForReCount(int $segmentId): bool
    {
        return $this->cacheProvider->hasItem($this->generateCacheKeyForRecount($segmentId));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function invalidateSegmentContactCount(int $segmentId): void
    {
        $item = $this->cacheProvider->getItem($this->generateCacheKeyForRecount($segmentId));
        $item->set(true);
        $this->cacheProvider->save($item);
    }

    /**
     * Adds one to the stored contact count of a segment. A segment with no stored count keeps none, so the next read
     * counts its contacts.
     *
     * @param int $segmentId the segment whose count grows
     *
     * @throws InvalidArgumentException
     */
    public function incrementSegmentContactCount(int $segmentId): void
    {
        $this->changeSegmentContactCount($segmentId, 1);
    }

    /**
     * Adds the difference to the stored contact count of a segment, down to zero at the least.
     *
     * @return bool false when the segment has no stored count, so there was nothing to change
     *
     * @throws InvalidArgumentException
     */
    public function changeSegmentContactCount(int $segmentId, int $difference): bool
    {
        $item = $this->cacheProvider->getItem($this->generateCacheKey($segmentId));

        if (!$item->isHit()) {
            return false;
        }

        $this->setSegmentContactCount($segmentId, max(0, (int) $item->get() + $difference));

        return true;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function deleteSegmentContactCount(int $segmentId): void
    {
        if ($this->hasSegmentContactCount($segmentId)) {
            $this->cacheProvider->deleteItem($this->generateCacheKey($segmentId));
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public function decrementSegmentContactCount(int $segmentId): void
    {
        if ($this->hasSegmentContactCount($segmentId)) {
            $this->changeSegmentContactCount($segmentId, -1);
        }
    }

    private function generateCacheKey(int $segmentId): string
    {
        return sprintf('%s.%s.%s', 'segment', $segmentId, 'lead');
    }

    private function generateCacheKeyForRecount(int $segmentId): string
    {
        return sprintf('%s.%s', $this->generateCacheKey($segmentId), 'recount');
    }
}
