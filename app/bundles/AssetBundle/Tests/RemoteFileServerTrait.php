<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests;

use PHPUnit\Framework\Attributes\After;
use Symfony\Component\Process\Process;

/**
 * Serves a local fixture over HTTP so remote-asset tests stay offline and deterministic.
 */
trait RemoteFileServerTrait
{
    private ?Process $remoteFileServer = null;

    private ?string $remoteFileServerHost = null;

    protected function serveRemoteFile(string $fixture): string
    {
        if (null === $this->remoteFileServer) {
            $host = '127.0.0.1';
            $port = $this->findFreePort($host);

            $this->remoteFileServer = new Process([
                PHP_BINARY, '-S', $host.':'.$port, '-t', __DIR__.'/Fixtures/remote',
            ]);
            $this->remoteFileServer->start();
            $this->remoteFileServerHost = $host.':'.$port;

            $this->waitUntilServerReady($host, $port);
        }

        return 'http://'.$this->remoteFileServerHost.'/'.$fixture;
    }

    /**
     * Returns the URL of a file on the same local server under the host name "localhost", another domain than 127.0.0.1.
     *
     * @param string $fixture the path of the file on the server
     */
    protected function serveRemoteFileFromLocalhost(string $fixture): string
    {
        return str_replace('127.0.0.1', 'localhost', $this->serveRemoteFile($fixture));
    }

    /**
     * Returns the requests the local server has answered, for example "HEAD /image.jpg".
     *
     * @return string[]
     */
    protected function getRemoteFileRequests(): array
    {
        preg_match_all('/\[\d{3}\]: (\S+ \S+)/', (string) $this->remoteFileServer?->getErrorOutput(), $matches);

        return $matches[1];
    }

    #[After]
    protected function stopRemoteFileServer(): void
    {
        $this->remoteFileServer?->stop(0);
        $this->remoteFileServer     = null;
        $this->remoteFileServerHost = null;
    }

    private function findFreePort(string $host): int
    {
        $socket = stream_socket_server('tcp://'.$host.':0', $errno, $errstr);
        if (false === $socket) {
            throw new \RuntimeException(sprintf('Cannot reserve a free port: %s (%d)', $errstr, $errno));
        }

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function waitUntilServerReady(string $host, int $port): void
    {
        for ($i = 0; $i < 50; ++$i) {
            $connection = @fsockopen($host, $port, $errno, $errstr, 0.1);
            if (false !== $connection) {
                fclose($connection);

                return;
            }

            usleep(100_000);
        }

        throw new \RuntimeException('Local remote-file server did not start in time.');
    }
}
