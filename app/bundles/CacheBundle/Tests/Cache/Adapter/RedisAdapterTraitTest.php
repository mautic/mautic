<?php

declare(strict_types=1);

namespace Mautic\CacheBundle\Tests\Cache\Adapter;

use Mautic\CacheBundle\Cache\Adapter\RedisAdapterTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Predis\Connection\Cluster\RedisCluster;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\Replication\SentinelReplication;

final class RedisAdapterTraitTest extends TestCase
{
    use RedisAdapterTrait;

    private const ADDRESS = 'redis://:secret@localhost:6380/2';

    /**
     * @return iterable<string, array{string|string[]}>
     */
    public static function provideDsn(): iterable
    {
        yield 'text' => [self::ADDRESS];
        yield 'list with one address' => [[self::ADDRESS]];
    }

    /**
     * @param string|string[] $dsn
     */
    #[DataProvider('provideDsn')]
    public function testClientOfOneServerGetsTheWholeAddress(string|array $dsn): void
    {
        $connection = $this->createClient(['dsn' => $dsn], false)->getConnection();

        $this->assertInstanceOf(NodeConnectionInterface::class, $connection);
        $this->assertEquals(
            ['scheme' => 'redis', 'host' => 'localhost', 'port' => 6380, 'password' => 'secret', 'database' => 2],
            array_intersect_key($connection->getParameters()->toArray(), array_flip(['scheme', 'host', 'port', 'user', 'pass', 'path', 'password', 'database']))
        );
    }

    /**
     * Predis ignores both options when it gets one address, and values are lost without an error.
     *
     * @param string|string[] $dsn
     */
    #[DataProvider('provideDsn')]
    public function testClientOfAClusterOrOfSentinelsIsNotOneServer(string|array $dsn): void
    {
        $clusterClient = $this->createClient(['dsn' => $dsn, 'options' => ['cluster' => 'redis']], false);
        $this->assertInstanceOf(RedisCluster::class, $clusterClient->getConnection());

        $sentinelClient = $this->createClient(['dsn' => $dsn, 'options' => ['replication' => 'sentinel', 'service' => 'mymaster']], false);
        $this->assertInstanceOf(SentinelReplication::class, $sentinelClient->getConnection());
    }
}
