<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests\Controller\Api;

use Mautic\AssetBundle\Tests\RemoteFileServerTrait;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class AssetApiControllerFunctionalTest extends MauticMysqlTestCase
{
    use RemoteFileServerTrait;

    private const LOCAL_IMAGE_PLACEHOLDER = '@local-image@';

    private const LOCAL_SITE_IMAGE_PLACEHOLDER = '@local-site-image@';

    private const LOCAL_HTML_PLACEHOLDER = '@local-html@';

    /**
     * Stands for a .txt file with PHP code, because the local web server would run a .php file.
     */
    private const LOCAL_PHP_PLACEHOLDER = '@local-php@';

    private const LOCAL_MISSING_FILE_PLACEHOLDER = '@local-missing-file@';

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
            ];

            if ('Is in allowed domains' === $this->dataName()) {
                $this->configParams['allowed_remote_domains'][] = '127.0.0.1';
            }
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
        $this->client->request('POST', 'api/assets/new', $payload);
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
        yield 'URL returning 404' => [self::LOCAL_MISSING_FILE_PLACEHOLDER, 'asset: The mimetype of the remote file could not be resolved. Make sure you entered a valid remote URL.'];
        yield 'Not allowed html MIME type' => [self::LOCAL_HTML_PLACEHOLDER, 'asset: Upload failed as the file mimetype text\/html'];
        yield 'Not allowed php MIME type' => [self::LOCAL_PHP_PLACEHOLDER, 'asset: Upload failed as the file mimetype text\/x-php'];
    }

    #[DataProvider('dataCreateNewRemoteAssetWithInvalidFile')]
    public function testCreateNewRemoteAssetWithInvalidFile(string $file, string $expectedError): void
    {
        $file = match ($file) {
            self::LOCAL_HTML_PLACEHOLDER         => $this->serveRemoteFile('page.html'),
            self::LOCAL_PHP_PLACEHOLDER          => $this->serveRemoteFile('script.txt'),
            self::LOCAL_MISSING_FILE_PLACEHOLDER => $this->serveRemoteFile('missing.txt'),
            default                              => $file,
        };

        $payload = [
            'file'            => $file,
            'storageLocation' => 'remote',
            'title'           => 'title',
        ];
        $this->client->request('POST', 'api/assets/new', $payload);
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
        yield 'Not in allowed domains' => [self::LOCAL_IMAGE_PLACEHOLDER, false];
        yield 'Is in allowed domains' => [self::LOCAL_IMAGE_PLACEHOLDER, true];
        yield 'Using site URL' => [self::LOCAL_SITE_IMAGE_PLACEHOLDER, true];
    }

    #[DataProvider('dataCreateNewRemoteAssetWithValidateRemoteDomainsEnabled')]
    public function testCreateNewRemoteAssetWithValidateRemoteDomainsEnabled(string $file, bool $isAllowed): void
    {
        $message = 'remotePath: The remote domain in the URL is not allowed due to security reasons.';

        if (self::LOCAL_IMAGE_PLACEHOLDER === $file) {
            $file = $this->serveRemoteFile('image.jpg').'?hmac=SoX9UoHhN8HyklRA4A3vcCWJMVtiBXUg0W4ljWTor7s';
        } elseif (self::LOCAL_SITE_IMAGE_PLACEHOLDER === $file) {
            $file = str_replace('127.0.0.1', 'localhost', $this->serveRemoteFile('image.jpg'));
        }

        $payload = [
            'file'            => $file,
            'storageLocation' => 'remote',
            'title'           => 'title',
        ];
        $this->client->request('POST', 'api/assets/new', $payload);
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
        $this->client->request('POST', 'api/assets/new', $payload);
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

        $this->assertSame(400, $clientResponse->getStatusCode(), $clientResponse->getContent());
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
        $this->client->request('POST', 'api/assets/new', $payload);
        $createResponse = $this->client->getResponse();
        $this->assertResponseStatusCodeSame(201, $createResponse->getContent());

        $createdAsset = json_decode($createResponse->getContent(), true);
        $assetId      = $createdAsset['asset']['id'];
        $this->assertNotEmpty($assetId);

        // Delete must not fail with 500 due to post-delete serialization
        $this->client->request('DELETE', sprintf('/api/assets/%d/delete', $assetId));
        $deleteResponse = $this->client->getResponse();
        $this->assertResponseStatusCodeSame(200, $deleteResponse->getContent());

        // Verify the asset is actually removed
        $this->client->request('GET', sprintf('/api/assets/%d', $assetId));
        $getDeletedResponse = $this->client->getResponse();
        $this->assertResponseStatusCodeSame(404, $getDeletedResponse->getContent());
    }
}
