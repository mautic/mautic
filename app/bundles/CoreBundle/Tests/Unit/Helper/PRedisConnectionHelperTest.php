<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use Mautic\CoreBundle\Helper\PRedisConnectionHelper;
use Mautic\CoreBundle\Predis\Command\Unlink;
use Mautic\CoreBundle\Predis\Replication\MasterOnlyStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Predis\Cluster\ClusterStrategy;
use Predis\Command\Processor\KeyPrefixProcessor;
use Predis\Connection\Cluster\PredisCluster;
use Predis\Connection\Cluster\RedisCluster;
use Predis\Connection\NodeConnectionInterface;
use Predis\Connection\Replication\SentinelReplication;

final class PRedisConnectionHelperTest extends TestCase
{
    public function testEndpointsArrayInput(): void
    {
        $a = ['tcp://1.1.1.1', 'unix://var/socket'];
        // assume arrays are already in correct format
        $this->assertSame($a, PRedisConnectionHelper::getRedisEndpoints($a));
    }

    public function testEndpointsStringInput(): void
    {
        // non domain string should be encapsulated into an array
        $this->assertSame([['scheme'=>'tcp', 'host'=>'1.1.1.1']], PRedisConnectionHelper::getRedisEndpoints('tcp://1.1.1.1'));

        // domain should be resolved and an array of ip addresses returned
        $connInfo = PRedisConnectionHelper::getRedisEndpoints('tcp://bing.com:8888?test=car');
        $this->assertIsArray($connInfo);
        $this->assertGreaterThan(1, count($connInfo));
        foreach ($connInfo as $c) {
            $this->assertMatchesRegularExpression('/^(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]\d|\d)(?:[.](?:25[0-5]|2[0-4]\d|1\d\d|[1-9]\d|\d)){3}$/', $c['host']);
            $this->assertSame('tcp', $c['scheme']);
            $this->assertSame(8888, $c['port']);
            $this->assertSame('car', $c['test']);
        }
    }

    public function testSocketAddressStaysAsItIs(): void
    {
        $this->assertSame(['unix:/run/redis.sock'], PRedisConnectionHelper::getRedisEndpoints('unix:/run/redis.sock'));
    }

    /**
     * @param array<string, string> $expectedSettings
     */
    #[DataProvider('provideAddressesWithSettings')]
    public function testClusterNodeKeepsTheSettingsOfATextAddress(string $address, array $expectedSettings): void
    {
        $connection = PRedisConnectionHelper::createClient($address, ['cluster' => 'predis'])->getConnection();

        $this->assertInstanceOf(PredisCluster::class, $connection);
        $node = $connection->getConnectionById('127.0.0.1:6380');
        $this->assertInstanceOf(NodeConnectionInterface::class, $node);
        $this->assertSame($expectedSettings, array_intersect_key($node->getParameters()->toArray(), $expectedSettings));
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function provideAddressesWithSettings(): iterable
    {
        yield 'password and database' => ['redis://:secret@127.0.0.1:6380/2', ['password' => 'secret', 'database' => '2']];
        yield 'user name' => ['redis://mautic:secret@127.0.0.1:6380', ['username' => 'mautic', 'password' => 'secret']];
        yield 'timeout' => ['redis://127.0.0.1:6380?timeout=7', ['timeout' => '7']];
    }

    /**
     * A Redis cluster names its other nodes by host and port only. Here all keys belong to the node 127.0.0.2:6381.
     *
     * @param string|string[]      $endpoints
     * @param array<string, mixed> $expectedSettings
     */
    #[DataProvider('provideClusterAddresses')]
    public function testNodeNamedByTheClusterGetsTheSettingsOfTheAddress(array|string $endpoints, array $expectedSettings): void
    {
        $connection = PRedisConnectionHelper::createClient($endpoints, ['cluster' => 'redis'])->getConnection();

        $this->assertInstanceOf(RedisCluster::class, $connection);
        $connection->getSlotMap()->setSlots(0, 16383, '127.0.0.2:6381');
        $node = $connection->getConnectionBySlot(0);
        $this->assertSame('127.0.0.2:6381', (string) $node);
        $this->assertEquals($expectedSettings, array_intersect_key($node->getParameters()->toArray(), $expectedSettings));
    }

    /**
     * @return iterable<string, array{string|string[], array<string, mixed>}>
     */
    public static function provideClusterAddresses(): iterable
    {
        yield 'text address' => ['redis://mautic:secret@127.0.0.1:6380', ['username' => 'mautic', 'password' => 'secret']];
        yield 'list with one address' => [['redis://mautic:secret@127.0.0.1:6380'], ['username' => 'mautic', 'password' => 'secret']];
        yield 'TLS' => [
            'rediss://127.0.0.1:6380?timeout=7&ssl[verify_peer_name]=0',
            ['scheme' => 'rediss', 'timeout' => '7', 'ssl' => ['verify_peer_name' => '0']],
        ];
    }

    public function testSentinelKeepsThePasswordOfATextAddress(): void
    {
        $connection = PRedisConnectionHelper::createClient('redis://:secret@127.0.0.1:26379', ['replication' => 'sentinel'])->getConnection();

        $this->assertInstanceOf(SentinelReplication::class, $connection);
        $this->assertSame('secret', $connection->getSentinelConnection()->getParameters()->password);
    }

    public function testRedisOptions(): void
    {
        $redisConfiguration = [
            'replication' => 'sentinel',
            'service'     => 'secondmaster',
            'password'    => 'secretpass',
        ];
        $result = [
            'replication' => 'sentinel',
            'service'     => 'secondmaster',
            'parameters'  => ['password' => 'secretpass'],
        ];
        $this->assertSame($result, PRedisConnectionHelper::makeRedisOptions($redisConfiguration));

        // use as first item in array
        $result = ['prefix' => 'prf:'] + $result;
        $this->assertSame($result, PRedisConnectionHelper::makeRedisOptions($redisConfiguration, 'prf:'));

        $redisConfiguration = [
            'password' => 'secretpass',
        ];
        $result = [
            'parameters' => ['password' => 'secretpass'],
        ];
        $this->assertSame($result, PRedisConnectionHelper::makeRedisOptions($redisConfiguration));
    }

    public function testCreateClientWithoutSentinel(): void
    {
        $prefix  = 'somePrefix';
        $client  = PRedisConnectionHelper::createClient(['tcp://1.1.1.1'], ['prefix' => $prefix]);
        $options = $client->getOptions();

        $this->assertInstanceOf(KeyPrefixProcessor::class, $options->prefix);
        $this->assertSame($prefix, $options->prefix->getPrefix());
        $this->assertNull($options->aggregate);

        $commandFactory = $client->getCommandFactory();
        $this->assertTrue($commandFactory->supports(Unlink::ID));

        $connection = $client->getConnection();

        if ($connection instanceof RedisCluster || $connection instanceof PredisCluster) {
            $clusterStrategy = $connection->getClusterStrategy();
            $this->assertInstanceOf(ClusterStrategy::class, $clusterStrategy);

            $this->assertContains(Unlink::ID, $clusterStrategy->getSupportedCommands());
        }
    }

    public function testCreateClientWithSentinel(): void
    {
        $prefix  = 'somePrefix';
        $client  = PRedisConnectionHelper::createClient(['tcp://1.1.1.1'], ['prefix' => $prefix, 'replication' => 'sentinel']);
        $options = $client->getOptions();

        $this->assertInstanceOf(KeyPrefixProcessor::class, $options->prefix);
        $this->assertSame($prefix, $options->prefix->getPrefix());
        $this->assertIsCallable($options->aggregate);

        $sentinelReplication = ($options->aggregate)(['tcp://1.1.1.1'], $options);
        $this->assertInstanceOf(SentinelReplication::class, $sentinelReplication);
        $this->assertInstanceOf(MasterOnlyStrategy::class, $sentinelReplication->getReplicationStrategy());
    }

    #[DataProvider('providePrimaryOnly')]
    public function testSentinelClientReadsFromReplicasOnlyWhenAllowed(bool $isPrimaryOnly): void
    {
        $client = PRedisConnectionHelper::createClient(['tcp://1.1.1.1'], ['replication' => 'sentinel', 'primaryOnly' => $isPrimaryOnly]);

        $connection = $client->getConnection();
        $this->assertInstanceOf(SentinelReplication::class, $connection);
        $this->assertSame(!$isPrimaryOnly, $connection->getReplicationStrategy()->isReadOperation($client->createCommand('GET', ['key'])));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function providePrimaryOnly(): iterable
    {
        yield 'primary only' => [true];
        yield 'primary and replicas' => [false];
    }

    public function testClientTakesAResolvedAddress(): void
    {
        $client = PRedisConnectionHelper::createClient(PRedisConnectionHelper::getRedisEndpoints('redis://127.0.0.1:6380'), []);

        $connection = $client->getConnection();
        $this->assertInstanceOf(NodeConnectionInterface::class, $connection);
        $this->assertSame('127.0.0.1:6380', (string) $connection);
    }

    /**
     * @param array<string, int|string> $parameters
     */
    #[DataProvider('provideSingleParameter')]
    public function testClientTakesASingleParameter(array $parameters, string $expectedAddress): void
    {
        $connection = PRedisConnectionHelper::createClient($parameters, [])->getConnection();

        $this->assertInstanceOf(NodeConnectionInterface::class, $connection);
        $this->assertSame($expectedAddress, (string) $connection);
    }

    /**
     * @return iterable<string, array{array<string, int|string>, string}>
     */
    public static function provideSingleParameter(): iterable
    {
        yield 'only a port' => [['port' => 6380], '127.0.0.1:6380'];
        yield 'only a host' => [['host' => 'my-redis'], 'my-redis:6379'];
    }
}
