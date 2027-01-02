<?php

declare(strict_types=1);

namespace Mautic\CacheBundle\Tests\Functional\Cache\Adapter;

use Mautic\CacheBundle\Cache\Adapter\RedisAdapter;
use Mautic\CacheBundle\Cache\Adapter\RedisTagAwareAdapter;
use Mautic\CoreBundle\Test\AbstractMauticTestCase;
use PHPUnit\Framework\Attributes\TestWith;
use Predis\Client;
use Predis\Connection\NodeConnectionInterface;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter as SymfonyRedisAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;

final class RedisAdapterSettingsTest extends AbstractMauticTestCase
{
    protected function setUp(): void
    {
        if (str_contains($this->name(), 'Prefix')) {
            $this->configParams['cache_prefix'] = 'mautic_%kernel.environment%';
        } else {
            $this->configParams['cache_adapter_redis'] = ['dsn' => $this->dataName(), 'options' => []];
        }

        parent::setUp();
    }

    #[TestWith([], 'redis://:a%%2Fb%%2Fc@localhost')]
    #[TestWith([], 'redis://:a%2Fb%2Fc@localhost')]
    public function testPasswordWithTwoEncodedCharacters(): void
    {
        $this->assertSame('a/b/c', $this->getPassword(self::getContainer()->get(RedisAdapter::class)));

        $tagAwareAdapter = self::getContainer()->get(RedisTagAwareAdapter::class);
        $this->assertSame('a/b/c', $this->getPassword($this->readProperty(TagAwareAdapter::class, 'pool', $tagAwareAdapter)));
        $this->assertSame('a/b/c', $this->getPassword($this->readProperty(TagAwareAdapter::class, 'tags', $tagAwareAdapter)));
    }

    public function testPrefixWithAParameter(): void
    {
        $this->assertSame('mautic_test:', $this->getNamespace(self::getContainer()->get(RedisAdapter::class)));

        $tagAwareAdapter = self::getContainer()->get(RedisTagAwareAdapter::class);
        $this->assertSame('mautic_test:', $this->getNamespace($this->readProperty(TagAwareAdapter::class, 'pool', $tagAwareAdapter)));
        $this->assertSame('mautic_test.tags.:', $this->getNamespace($this->readProperty(TagAwareAdapter::class, 'tags', $tagAwareAdapter)));
    }

    /**
     * Returns the password that the client of the adapter sends to Redis.
     */
    private function getPassword(object $adapter): string
    {
        $client = $this->readProperty(SymfonyRedisAdapter::class, 'redis', $adapter);
        $this->assertInstanceOf(Client::class, $client);
        $connection = $client->getConnection();
        $this->assertInstanceOf(NodeConnectionInterface::class, $connection);

        return $connection->getParameters()->password;
    }

    /**
     * Returns the text that the adapter puts before every key.
     */
    private function getNamespace(object $adapter): string
    {
        return $this->readProperty(AbstractAdapter::class, 'namespace', $adapter);
    }

    /**
     * Returns a value that the adapters of Symfony keep private.
     *
     * @param class-string $class
     */
    private function readProperty(string $class, string $property, object $adapter): mixed
    {
        return (new \ReflectionProperty($class, $property))->getValue($adapter);
    }
}
