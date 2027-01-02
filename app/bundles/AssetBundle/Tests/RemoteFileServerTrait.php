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
                PHP_BINARY, '-S', $host.':'.$port, '-t', __DIR__.'/Fixtures/remote', __DIR__.'/Fixtures/record-remote-request.php',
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
     * Returns the requests that arrived at the local server, answered or not, for example "HEAD /image.jpg".
     *
     * The server runs record-remote-request.php for each request before it answers it.
     * It handles one request at a time, so all earlier ones are recorded once it answers a last one from here.
     *
     * @return string[]
     */
    protected function getRemoteFileRequests(): array
    {
        $lastPath = '/page.html?isLastRequest=1';
        $this->assertNotFalse(file_get_contents('http://'.$this->remoteFileServerHost.$lastPath));
        preg_match_all('/^Request: (\S+ \S+)$/m', (string) $this->remoteFileServer?->getErrorOutput(), $matches);

        return array_values(array_diff($matches[1], ['GET '.$lastPath]));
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
