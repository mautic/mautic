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
    private const MAX_PARSED_DETECTORS = 200;

    private ArrayAdapter $parsedDetectors;

    private ArrayAdapter $ruleLists;

    public function __construct(
        private CacheProvider $cacheProvider,
    ) {
        $this->parsedDetectors = new ArrayAdapter(storeSerialized: false, maxItems: self::MAX_PARSED_DETECTORS);
        $this->ruleLists       = new ArrayAdapter(storeSerialized: false);
    }

    /**
     * Parses each user agent once per process and returns a copy of the parsed detector.
     *
     * @param string $userAgent
     *
     * @throws \Exception
     */
    public function create($userAgent): DeviceDetector
    {
        $userAgent = (string) $userAgent;

        return clone $this->parsedDetectors->get(
            hash('xxh128', $userAgent),
            fn (): DeviceDetector => $this->createParsedDetector($userAgent)
        );
    }

    /**
     * Creates a detector that shares its rule lists in memory with the other detectors, and parses the user agent.
     */
    private function createParsedDetector(string $userAgent): DeviceDetector
    {
        $detector = new DeviceDetector($userAgent);
        $detector->setCache(new PSR6Bridge(new ChainAdapter([$this->ruleLists, $this->cacheProvider->getCacheAdapter()])));
        $detector->parse();

        return $detector;
    }
}
