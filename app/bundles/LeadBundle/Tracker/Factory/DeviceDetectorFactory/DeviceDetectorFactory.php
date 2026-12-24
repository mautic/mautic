<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tracker\Factory\DeviceDetectorFactory;

use DeviceDetector\Cache\PSR6Bridge;
use DeviceDetector\DeviceDetector;
use Mautic\CacheBundle\Cache\CacheProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter;

final readonly class DeviceDetectorFactory implements DeviceDetectorFactoryInterface
{
    private ArrayAdapter $ruleLists;

    public function __construct(
        private CacheProvider $cacheProvider,
    ) {
        $this->ruleLists = new ArrayAdapter(storeSerialized: false);
    }

    /**
     * Creates a detector that shares its rule lists in memory with the other detectors of the process.
     *
     * @param string $userAgent
     *
     * @throws \Exception
     */
    public function create($userAgent): DeviceDetector
    {
        $detector = new DeviceDetector((string) $userAgent);
        $detector->setCache(new PSR6Bridge(new ChainAdapter([$this->ruleLists, $this->cacheProvider->getCacheAdapter()])));

        return $detector;
    }
}
