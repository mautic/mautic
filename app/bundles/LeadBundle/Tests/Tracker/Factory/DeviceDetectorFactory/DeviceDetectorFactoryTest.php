<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Tracker\Factory\DeviceDetectorFactory;

use DeviceDetector\DeviceDetector;
use Mautic\CacheBundle\Cache\CacheProvider;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\LeadBundle\Tracker\Factory\DeviceDetectorFactory\DeviceDetectorFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TraceableTagAwareAdapter;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class DeviceDetectorFactoryTest extends TestCase
{
    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1';

    private const GOOGLEBOT = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';

    private TraceableTagAwareAdapter $cacheAdapter;

    private DeviceDetectorFactory $factory;

    protected function setUp(): void
    {
        $this->cacheAdapter = new TraceableTagAwareAdapter(new TagAwareAdapter(new ArrayAdapter()));

        $coreParametersHelper = $this->createStub(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->willReturn('mautic.cache.adapter.filesystem');

        $container = $this->createStub(ContainerInterface::class);
        $container->method('get')->willReturn($this->cacheAdapter);

        $this->factory = new DeviceDetectorFactory(new CacheProvider($coreParametersHelper, $container));
    }

    public function testTheSameUserAgentReadsNoRuleListAgain(): void
    {
        $first = $this->parse(self::IPHONE);
        $this->assertNotEmpty($this->cacheAdapter->getCalls());
        $this->cacheAdapter->clearCalls();

        $second = $this->parse(self::IPHONE);

        $this->assertSame([], $this->cacheAdapter->getCalls());
        $this->assertSame('smartphone', $second->getDeviceName());
        $this->assertSame('Apple', $second->getBrandName());
        $this->assertSame($first->getClient(), $second->getClient());
        $this->assertSame($first->getOs(), $second->getOs());
    }

    public function testAnotherUserAgentReadsNoRuleListAgain(): void
    {
        $this->parse(self::CHROME);
        $firstKeys = $this->getReadCacheKeys();
        $this->assertNotEmpty($firstKeys);
        $this->cacheAdapter->clearCalls();

        $detector = $this->parse(self::IPHONE);

        $this->assertSame([], array_values(array_intersect($this->getReadCacheKeys(), $firstKeys)));
        $this->assertSame('smartphone', $detector->getDeviceName());
    }

    public function testTheOptionsOfOneDetectorDoNotReachTheNext(): void
    {
        $withoutBotDetection = $this->factory->create(self::GOOGLEBOT);
        $withoutBotDetection->skipBotDetection();
        $withoutBotDetection->parse();
        $this->assertFalse($withoutBotDetection->isBot());

        $withoutBotDetails = $this->factory->create(self::GOOGLEBOT);
        $withoutBotDetails->discardBotInformation();
        $withoutBotDetails->parse();
        $this->assertSame([true], $withoutBotDetails->getBot());

        $next = $this->parse(self::GOOGLEBOT);

        $this->assertTrue($next->isBot());
        $this->assertSame('Googlebot', $next->getBot()['name']);
    }

    private function parse(string $userAgent): DeviceDetector
    {
        $detector = $this->factory->create($userAgent);
        $detector->parse();

        return $detector;
    }

    /**
     * @return string[]
     */
    private function getReadCacheKeys(): array
    {
        $keys = [];
        foreach ($this->cacheAdapter->getCalls() as $call) {
            if ('getItem' === $call->name) {
                $keys = [...$keys, ...array_keys($call->result)];
            }
        }

        return array_values(array_unique($keys));
    }
}
