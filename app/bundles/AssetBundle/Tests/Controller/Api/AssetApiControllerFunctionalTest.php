<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests\Controller\Api;

use Mautic\AssetBundle\Tests\RemoteFileServerTrait;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class AssetApiControllerFunctionalTest extends MauticMysqlTestCase
{
    use RemoteFileServerTrait;

    /**
     * Replaced with the URL of the local file server, whose port is only known when the test runs.
     */
    private const string LOCAL_SERVER = '@local-server@';

    /**
     * The same server through the host name of the site URL, which is not in the allowed remote domains.
     */
    private const string LOCAL_SERVER_ON_SITE_URL = '@local-server-on-site-url@';

    protected function setUp(): void
    {
        $this->configParams['allowed_extensions']      = ['txt', 'csv', 'jpg', 'jpeg', 'png', 'pdf'];
        $this->configParams['validate_remote_domains'] = false;
        $this->configParams['site_url']                = 'https://localhost';

        if ('testNewAssetLeftWithoutTrackDownloadsFollowsAGlobalNo' === $this->name()) {
            $this->configParams['track_asset_downloads'] = false;
        }

        if ('testCreateNewRemoteAssetWithValidateRemoteDomainsEnabled' === $this->name()) {
            $this->configParams['validate_remote_domains'] = true;
            $this->configParams['allowed_remote_domains']  = [
                'first-allowed.tld',
                'second-allowed.tld',
                '127.0.0.1',
            ];
        }

        parent::setUp();
    }

    public function testCreateNewRemoteAsset(): void
    {
        $payload = [
            'file'            => $this->serveRemoteFile('document.pdf'),
            'storageLocation' => 'remote',
            'title'           => 'title',
        ];
        $this->client->request(Request::METHOD_POST, 'api/assets/new', $payload);
        $clientResponse = $this->client->getResponse();
        $this->assertResponseStatusCodeSame(201, $clientResponse->getContent());
        $response = json_decode($clientResponse->getContent(), true);
        $this->assertEquals($payload['title'], $response['asset']['title']);
        $this->assertEquals($payload['storageLocation'], $response['asset']['storageLocation']);
        $this->assertStringContainsString('application/pdf', (string) $response['asset']['mime']);
        $this->assertStringContainsString('pdf', (string) $response['asset']['extension']);
        $this->assertNotNull($response['asset']['size']);
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function dataCreateNewRemoteAssetWithInvalidFile(): iterable
    {
        yield 'Malformed URL' => ['file:///etc/passwd', 'remotePath: The remote should be a valid URL.'];
        yield 'URL returning 404' => [self::LOCAL_SERVER.'/non-existent-file.jpg', 'asset: The mimetype of the remote file could not be resolved. Make sure you entered a valid remote URL.'];
        yield 'Not allowed html MIME type' => [self::LOCAL_SERVER.'/page.html', 'asset: Upload failed as the file mimetype text\/html'];
        yield 'Not allowed php MIME type' => [self::LOCAL_SERVER.'/php-code.txt', 'asset: Upload failed as the file mimetype text\/x-php'];
    }

    #[DataProvider('dataCreateNewRemoteAssetWithInvalidFile')]
    public function testCreateNewRemoteAssetWithInvalidFile(string $file, string $expectedError): void
    {
        $payload = [
            'file'            => $this->resolveLocalServer($file),
            'storageLocation' => 'remote',
            'title'           => 'title',
        ];
        $this->client->request(Request::METHOD_POST, 'api/assets/new', $payload);
        $response = $this->client->getResponse();
        $content  = $response->getContent();
        $this->assertResponseStatusCodeSame(400, $response->getContent());
        $this->assertStringContainsString($expectedError, (string) $content);
    }

    /**
     * @return iterable<array{string, bool}>
     */
    public static function dataCreateNewRemoteAssetWithValidateRemoteDomainsEnabled(): iterable
    {
        yield 'Not in allowed domains' => ['https://some-domain.com/foo.jpg', false];
        yield 'Is in allowed domains' => [self::LOCAL_SERVER.'/image.jpg?hmac=SoX9UoHhN8HyklRA4A3vcCWJMVtiBXUg0W4ljWTor7s', true];
        yield 'Using site URL' => [self::LOCAL_SERVER_ON_SITE_URL.'/image.jpg', true];
    }

    #[DataProvider('dataCreateNewRemoteAssetWithValidateRemoteDomainsEnabled')]
    public function testCreateNewRemoteAssetWithValidateRemoteDomainsEnabled(string $file, bool $isAllowed): void
    {
        $message = 'remotePath: The remote domain in the URL is not allowed due to security reasons.';

        $payload = [
            'file'            => $this->resolveLocalServer($file),
            'storageLocation' => 'remote',
            'title'           => 'title',
        ];
        $this->client->request(Request::METHOD_POST, 'api/assets/new', $payload);
        $clientResponse = $this->client->getResponse();
        $content        = $clientResponse->getContent();

        if ($isAllowed) {
            $this->assertResponseStatusCodeSame(201, $content);
            $this->assertStringNotContainsString($message, (string) $content);
        } else {
            $this->assertResponseStatusCodeSame(400, $content);
            $this->assertStringContainsString($message, (string) $content);
        }
    }

    public function testCreateNewLocalAsset(): void
    {
        $assetsPath = $this->client->getKernel()->getContainer()->getParameter('mautic.upload_dir');
        file_put_contents($assetsPath.'/file.txt', 'test');

        $payload = [
            'file'            => 'file.txt',
            'storageLocation' => 'local',
            'title'           => 'title',
        ];
        $this->client->request(Request::METHOD_POST, 'api/assets/new', $payload);
        $clientResponse = $this->client->getResponse();
        $this->assertResponseStatusCodeSame(201, $clientResponse->getContent());
        $response = json_decode($clientResponse->getContent(), true);
        $this->assertEquals($payload['title'], $response['asset']['title']);
        $this->assertEquals($payload['storageLocation'], $response['asset']['storageLocation']);
        $this->assertStringContainsString('text/plain', (string) $response['asset']['mime']);
        $this->assertNotNull($response['asset']['size']);
        $this->assertStringContainsString('txt', (string) $response['asset']['extension']);
        unlink($assetsPath.'/file.txt');
    }

    public function testDownloadTrackingCanBeSetThroughTheApi(): void
    {
        $assetsPath = $this->client->getKernel()->getContainer()->getParameter('mautic.upload_dir');
        file_put_contents($assetsPath.'/tracking.txt', 'test');

        $this->client->request('POST', 'api/assets/new', [
            'file'            => 'tracking.txt',
            'storageLocation' => 'local',
            'title'           => 'tracking',
            'trackDownloads'  => 0,
        ]);
        $this->assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $asset = json_decode((string) $this->client->getResponse()->getContent(), true)['asset'];
        $this->assertFalse($asset['trackDownloads']);

        $this->client->request('PATCH', sprintf('/api/assets/%d/edit', $asset['id']), ['trackDownloads' => 1]);
        $this->assertResponseIsSuccessful();
        $this->assertTrue(json_decode((string) $this->client->getResponse()->getContent(), true)['asset']['trackDownloads']);

        unlink($assetsPath.'/tracking.txt');
    }

    public function testPutWithoutTrackDownloadsKeepsTheAssetsOption(): void
    {
        $assetsPath = $this->client->getKernel()->getContainer()->getParameter('mautic.upload_dir');
        file_put_contents($assetsPath.'/put.txt', 'test');

        $this->client->request('POST', 'api/assets/new', [
            'file'            => 'put.txt',
            'storageLocation' => 'local',
            'title'           => 'put',
            'trackDownloads'  => 0,
        ]);
        $this->assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $asset = json_decode((string) $this->client->getResponse()->getContent(), true)['asset'];

        $this->client->request('PUT', sprintf('/api/assets/%d/edit', $asset['id']), [
            'file'            => 'put.txt',
            'storageLocation' => 'local',
            'title'           => 'put again',
            'language'        => 'en',
            // Sent because a full update without it returns a 500 on 8.x, see https://github.com/mautic/mautic/issues/18582
            'disallow'        => 1,
        ]);
        $this->assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->assertFalse(json_decode((string) $this->client->getResponse()->getContent(), true)['asset']['trackDownloads']);

        unlink($assetsPath.'/put.txt');
    }

    public function testNewAssetFollowsTheGlobalDownloadTrackingSetting(): void
    {
        $assetsPath = $this->client->getKernel()->getContainer()->getParameter('mautic.upload_dir');
        file_put_contents($assetsPath.'/default.txt', 'test');

        $this->client->request('POST', 'api/assets/new', [
            'file'            => 'default.txt',
            'storageLocation' => 'local',
            'title'           => 'default',
        ]);
        $this->assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $this->assertTrue(json_decode((string) $this->client->getResponse()->getContent(), true)['asset']['trackDownloads']);

        unlink($assetsPath.'/default.txt');
    }

    public function testNewAssetLeftWithoutTrackDownloadsFollowsAGlobalNo(): void
    {
        $assetsPath = $this->client->getKernel()->getContainer()->getParameter('mautic.upload_dir');
        file_put_contents($assetsPath.'/global-no.txt', 'test');

        $this->client->request('POST', 'api/assets/new', [
            'file'            => 'global-no.txt',
            'storageLocation' => 'local',
            'title'           => 'global no',
        ]);
        $this->assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());
        $this->assertFalse(json_decode((string) $this->client->getResponse()->getContent(), true)['asset']['trackDownloads']);

        unlink($assetsPath.'/global-no.txt');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dataCreateNewLocalAssetWithTraversalPath(): iterable
    {
        yield 'system file' => ['../../../../../../../../etc/passwd'];
        yield 'app config' => ['../../config/local.php'];
        yield 'hidden behind a subdir' => ['subdir/../../../../etc/passwd'];
    }

    #[DataProvider('dataCreateNewLocalAssetWithTraversalPath')]
    public function testCreateNewLocalAssetWithTraversalPathIsRejected(string $file): void
    {
        $payload = [
            'file'            => $file,
            'storageLocation' => 'local',
            'title'           => 'traversal',
        ];
        $this->client->request('POST', 'api/assets/new', $payload);
        $clientResponse = $this->client->getResponse();

        $this->assertSame(Response::HTTP_BAD_REQUEST, $clientResponse->getStatusCode(), (string) $clientResponse->getContent());
        $this->assertSame(
            0,
            (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'assets'),
            'No asset should have been persisted for a traversal path.'
        );
    }

    public function testDeleteAssetReturnsSuccessAndEntityIsRemoved(): void
    {
        $payload = [
            'file'            => $this->serveRemoteFile('document.pdf'),
            'storageLocation' => 'remote',
            'title'           => 'asset for delete regression test',
        ];

        // Create asset first
        $this->client->request(Request::METHOD_POST, 'api/assets/new', $payload);
        $createResponse = $this->client->getResponse();
        $this->assertResponseStatusCodeSame(201, $createResponse->getContent());

        $createdAsset = json_decode($createResponse->getContent(), true);
        $assetId      = $createdAsset['asset']['id'];
        $this->assertNotEmpty($assetId);

        // Delete must not fail with 500 due to post-delete serialization
        $this->client->request(Request::METHOD_DELETE, sprintf('/api/assets/%d/delete', $assetId));
        $deleteResponse = $this->client->getResponse();
        $this->assertResponseStatusCodeSame(200, $deleteResponse->getContent());

        // Verify the asset is actually removed
        $this->client->request(Request::METHOD_GET, sprintf('/api/assets/%d', $assetId));
        $getDeletedResponse = $this->client->getResponse();
        $this->assertResponseStatusCodeSame(404, $getDeletedResponse->getContent());
    }

    private function resolveLocalServer(string $url): string
    {
        if (!str_starts_with($url, '@')) {
            return $url;
        }

        $localServer = rtrim($this->serveRemoteFile(''), '/');

        return strtr($url, [
            self::LOCAL_SERVER             => $localServer,
            self::LOCAL_SERVER_ON_SITE_URL => str_replace('127.0.0.1', 'localhost', $localServer),
        ]);
    }
}
