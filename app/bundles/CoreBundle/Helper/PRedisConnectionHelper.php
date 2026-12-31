<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Helper;

use Mautic\CoreBundle\Predis\Command\Unlink;
use Mautic\CoreBundle\Predis\Replication\MasterOnlyStrategy;
use Mautic\CoreBundle\Predis\Replication\StrategyConfig;
use Predis\Client;
use Predis\Cluster\ClusterStrategy;
use Predis\Connection\Cluster\PredisCluster;
use Predis\Connection\Cluster\RedisCluster;
use Predis\Connection\Parameters;
use Predis\Connection\Replication\SentinelReplication;

/**
 * Helper functions for simpler operations with arrays.
 */
final class PRedisConnectionHelper
{
    /**
     * Transform the redis url config key into an array if needed
     * If possible also resolve the configured redis hostname to multiple IP addresses.
     *
     * Predis reads the address itself, so each IP address keeps the password, the database and the other settings in it.
     * An address without a hostname, for example of a socket, stays as it is.
     *
     * @param mixed $configuredUrls a string or an array of redis endpoints to connect to
     */
    public static function getRedisEndpoints($configuredUrls): iterable
    {
        if (is_iterable($configuredUrls)) {
            // assume arrays are already in the correct format
            return $configuredUrls;
        }

        // resolve hostnames ahead of time to support dns records with multiple ip addresses
        // we need to provide each one to predis separately or it will just use a single one
        $hostname    = parse_url($configuredUrls, PHP_URL_HOST);
        $ipAddresses = $hostname ? gethostbynamel($hostname) : false;
        if (!$ipAddresses) {
            return [$configuredUrls];
        }

        $parameters = Parameters::parse($configuredUrls);

        // this will return an array of associative arrays which is supported by Predis
        return array_map(static fn (string $ipAddress): array => array_merge($parameters, ['host' => $ipAddress]), $ipAddresses);
    }

    /**
     * Transform the redis mautic config to an options array consumable by PRedis.
     *
     * @param array $redisConfiguration mautic's redis configuration
     */
    public static function makeRedisOptions(array $redisConfiguration, string $prefix = ''): array
    {
        $redisOptions = [];

        if ($prefix) {
            $redisOptions['prefix'] = $prefix;
        }

        if (!empty($redisConfiguration['replication'])) {
            $redisOptions['replication'] = $redisConfiguration['replication'];
            $redisOptions['service']     = $redisConfiguration['service'] ?? 'mymaster';
        }

        if (!empty($redisConfiguration['password'])) {
            $redisOptions['parameters'] = ['password' => $redisConfiguration['password']];
        }

        foreach (['cluster', 'scheme', 'ssl'] as $key) {
            if (isset($redisConfiguration[$key])) {
                $redisOptions[$key] = $redisConfiguration[$key];
            }
        }

        return $redisOptions;
    }

    /**
     * Create a client for one server, or for several nodes when the options hold a cluster, a replication or another aggregate.
     *
     * Predis ignores these options when it gets one address, and rejects a list of addresses without them.
     * The address of one server goes to Predis as it is, so its password, its database and the host name that TLS checks are kept.
     *
     * The replication option of sentinels does not go to Predis. It would use it in place of the aggregate, and "primaryOnly" would have no effect.
     *
     * @param mixed[]|string $endpoints    one address as text, the connection parameters of one server, or a list of addresses
     * @param mixed[]        $inputOptions
     */
    public static function createClient(array|string $endpoints, array $inputOptions): Client
    {
        $replication = $inputOptions['replication'] ?? null;

        if ('sentinel' === $replication) {
            $inputOptions['aggregate'] = fn ($sentinels, $options): SentinelReplication => new SentinelReplication(
                $options->service,
                $sentinels,
                $options->connections,
                new MasterOnlyStrategy(StrategyConfig::fromArray($inputOptions))
            );
            unset($inputOptions['replication']);
        }

        $inputOptions['commands'] = array_merge(
            $inputOptions['commands'] ?? [],
            [Unlink::ID => Unlink::class]
        );

        $hasSeveralNodes = !empty($inputOptions['cluster']) || !empty($inputOptions['replication']) || !empty($inputOptions['aggregate']);

        if (is_string($endpoints) && $hasSeveralNodes) {
            $endpoints = self::getRedisEndpoints($endpoints);
        } elseif (is_array($endpoints) && array_is_list($endpoints) && 1 === count($endpoints) && !$hasSeveralNodes) {
            $endpoints = reset($endpoints);
        }

        $client  = new Client($endpoints, $inputOptions);

        $connection = $client->getConnection();

        if ($connection instanceof RedisCluster || $connection instanceof PredisCluster) {
            $clusterStrategy = $connection->getClusterStrategy();

            if ($clusterStrategy instanceof ClusterStrategy && !in_array(Unlink::ID, $clusterStrategy->getSupportedCommands())) {
                $clusterStrategy->setCommandHandler(Unlink::ID, [$clusterStrategy, 'getKeyFromAllArguments']);
            }
        }

        return $client;
    }
}
