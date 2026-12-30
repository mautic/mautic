<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests\Functional;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Tests\RemoteFileServerTrait;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * With "validate_remote_domains" on, Mautic sends no request to a domain that is not allowed.
 */
final class RemoteAssetDomainFunctionalTest extends MauticMysqlTestCase
{
    use RemoteFileServerTrait;

    private const NOT_ALLOWED_MESSAGE = 'The remote domain in the URL is not allowed due to security reasons.';

    private const REDIRECT_MESSAGE = 'The remote URL redirects to localhost, a domain that is not allowed due to security reasons.';

    /**
     * Allows 127.0.0.1, and "localhost" only for the tests that say so.
     */
    protected function setUp(): void
    {
        $this->configParams['allowed_extensions']      = ['jpg'];
        $this->configParams['site_url']                = 'https://site.tld';
        $this->configParams['validate_remote_domains'] = 'validation off' !== $this->dataName();
        $this->configParams['allowed_remote_domains']  = ['127.0.0.1'];

        if ('both domains allowed' === $this->dataName()) {
            $this->configParams['allowed_remote_domains'][] = 'localhost';
        }

        parent::setUp();
    }

    /**
     * Checks that a new asset sent to the API with a URL on another domain is rejected without a request.
     */
    public function testApiSendsNoRequestToADomainThatIsNotAllowed(): void
    {
        $this->createAssetThroughTheApi($this->serveRemoteFileFromLocalhost('image.jpg'));

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertStringContainsString(self::NOT_ALLOWED_MESSAGE, $this->getResponseContent());
        $this->assertSame([], $this->getRemoteFileRequests());
        $this->assertSame(0, $this->em->getRepository(Asset::class)->count([]));
    }

    /**
     * Checks that a saved asset changed through the API to a URL on another domain is left as it was, without a request.
     */
    public function testApiSendsNoRequestWhenAnAssetIsChangedToADomainThatIsNotAllowed(): void
    {
        $allowedUrl = $this->serveRemoteFile('image.jpg');
        $asset      = $this->createRemoteAsset($allowedUrl, 1000);

        $this->client->request(Request::METHOD_PATCH, sprintf('/api/assets/%d/edit', $asset->getId()), [
            'title'           => 'Remote image',
            'storageLocation' => 'remote',
            'file'            => $this->serveRemoteFileFromLocalhost('image.jpg'),
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertStringContainsString(self::NOT_ALLOWED_MESSAGE, $this->getResponseContent());
        $this->assertSame([], $this->getRemoteFileRequests());

        $this->em->clear();
        $this->assertSame($allowedUrl, $this->em->find(Asset::class, $asset->getId())?->getRemotePath());
    }

    /**
     * Checks that a new asset sent to API v2 with a URL on another domain is rejected without a request.
     */
    public function testApiV2SendsNoRequestToADomainThatIsNotAllowed(): void
    {
        $this->client->request(
            Request::METHOD_POST,
            '/api/v2/assets',
            [],
            [],
            ['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'application/ld+json'],
            json_encode([
                'title'           => 'Remote image',
                'alias'           => 'remote-image',
                'storageLocation' => 'remote',
                'remotePath'      => $this->serveRemoteFileFromLocalhost('image.jpg'),
            ], JSON_THROW_ON_ERROR)
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame([], $this->getRemoteFileRequests());
        $this->assertSame(0, $this->em->getRepository(Asset::class)->count([]));
    }

    /**
     * Checks that the asset form rejects a URL on another domain without a request.
     */
    public function testFormSendsNoRequestToADomainThatIsNotAllowed(): void
    {
        $this->createAssetThroughTheForm($this->serveRemoteFileFromLocalhost('image.jpg'));

        $this->assertStringContainsString(self::NOT_ALLOWED_MESSAGE, $this->getResponseContent());
        $this->assertSame([], $this->getRemoteFileRequests());
        $this->assertSame(0, $this->em->getRepository(Asset::class)->count([]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAssetPaths(): iterable
    {
        yield 'asset page' => ['/s/assets/view/%d'];
        yield 'asset in API v2' => ['/api/v2/assets/%d'];
        yield 'list in API v2' => ['/api/v2/assets'];
    }

    /**
     * Checks that reading an asset saved earlier with a URL on another domain does not ask that domain for the size.
     *
     * @param string $path the path to open, with a placeholder for the ID of the asset
     */
    #[DataProvider('provideAssetPaths')]
    public function testReadingAnAssetSendsNoRequestToADomainThatIsNotAllowed(string $path): void
    {
        $asset = $this->createRemoteAsset($this->serveRemoteFileFromLocalhost('image.jpg'), null);
        $this->em->clear();

        $this->client->request(Request::METHOD_GET, sprintf($path, $asset->getId()));

        $this->assertResponseIsSuccessful();
        $this->assertSame([], $this->getRemoteFileRequests());
    }

    /**
     * Checks that the page of a remote asset that has no URL opens.
     */
    public function testAssetPageOpensWithoutAUrl(): void
    {
        $asset = $this->createRemoteAsset(null, null);
        $this->em->clear();

        $this->client->request(Request::METHOD_GET, '/s/assets/view/'.$asset->getId());

        $this->assertResponseIsSuccessful();
    }

    /**
     * Checks that a redirect from an allowed domain to another one is not followed, and that the API names the other domain.
     */
    public function testApiDoesNotFollowARedirectToADomainThatIsNotAllowed(): void
    {
        $this->createAssetThroughTheApi($this->serveRemoteFile('redirect.php/image.jpg'));

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertStringContainsString(self::REDIRECT_MESSAGE, $this->getResponseContent());
        $this->assertSame(['HEAD /redirect.php/image.jpg'], $this->getRemoteFileRequests());
        $this->assertSame(0, $this->em->getRepository(Asset::class)->count([]));
    }

    /**
     * Checks that a redirect from an allowed domain to another one is not followed, and that the form names the other domain.
     */
    public function testFormDoesNotFollowARedirectToADomainThatIsNotAllowed(): void
    {
        $this->createAssetThroughTheForm($this->serveRemoteFile('redirect.php/image.jpg'));

        $this->assertStringContainsString(self::REDIRECT_MESSAGE, $this->getResponseContent());
        $this->assertSame(['HEAD /redirect.php/image.jpg'], $this->getRemoteFileRequests());
        $this->assertSame(0, $this->em->getRepository(Asset::class)->count([]));
    }

    /**
     * Checks that the MIME type and the size of a redirect that was not followed are not taken as those of the file.
     */
    public function testFileInfoIsUnknownAfterARedirectToADomainThatIsNotAllowed(): void
    {
        $this->assertSame(['mime' => false, 'extension' => 'jpg', 'size' => -1.0], $this->readRedirectedAsset()->getFileInfo());
    }

    /**
     * Checks that an asset does not keep the size of a redirect that was not followed, and asks for it only once.
     */
    public function testSizeIsUnknownAfterARedirectToADomainThatIsNotAllowed(): void
    {
        $asset = $this->readRedirectedAsset();

        $this->assertSame(-1.0, $asset->getSize(false));
        $this->assertSame(-1.0, $asset->getSize(false));
        $this->assertSame(['HEAD /redirect.php/image.jpg'], $this->getRemoteFileRequests());
    }

    /**
     * Checks that the first read of an unknown size already returns the size of the remote file.
     */
    public function testSizeOfAnAllowedFileIsTheSameOnBothReads(): void
    {
        $asset = $this->readRemoteAsset('image.jpg');
        $size  = (float) filesize(__DIR__.'/../Fixtures/remote/image.jpg');

        $this->assertSame($size, $asset->getSize(false));
        $this->assertSame($size, $asset->getSize(false));
        $this->assertSame(['HEAD /image.jpg'], $this->getRemoteFileRequests());
    }

    /**
     * @return iterable<string, array{}>
     */
    public static function provideSettingsThatAllowTheRedirect(): iterable
    {
        yield 'both domains allowed' => [];
        yield 'validation off' => [];
    }

    /**
     * Checks that a redirect to an allowed domain still works, and that the asset gets the data of the file at its end.
     */
    #[DataProvider('provideSettingsThatAllowTheRedirect')]
    public function testRedirectToAnAllowedDomainIsFollowed(): void
    {
        $this->createAssetThroughTheApi($this->serveRemoteFile('redirect.php/image.jpg'));

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED, $this->getResponseContent());

        $asset = json_decode($this->getResponseContent(), true, 512, JSON_THROW_ON_ERROR)['asset'];
        $this->assertSame('image/jpeg', $asset['mime']);
        $this->assertSame('jpg', $asset['extension']);
        $this->assertSame(filesize(__DIR__.'/../Fixtures/remote/image.jpg'), (int) $asset['size']);
        $this->assertContains('HEAD /image.jpg', $this->getRemoteFileRequests());
        $this->assertContains('GET /image.jpg', $this->getRemoteFileRequests());
    }

    /**
     * Sends a new remote asset to the API.
     *
     * @param string $url the URL of the remote file
     */
    private function createAssetThroughTheApi(string $url): void
    {
        $this->client->request(Request::METHOD_POST, '/api/assets/new', [
            'title'           => 'Remote image',
            'storageLocation' => 'remote',
            'file'            => $url,
        ]);
    }

    /**
     * Fills in and submits the form of a new remote asset.
     *
     * @param string $url the URL of the remote file
     */
    private function createAssetThroughTheForm(string $url): void
    {
        $form = $this->client->request(Request::METHOD_GET, '/s/assets/new')->selectButton('Save')->form();
        $form->setValues([
            'asset[title]'           => 'Remote image',
            'asset[storageLocation]' => 'remote',
            'asset[remotePath]'      => $url,
        ]);

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
    }

    /**
     * Saves a remote asset without validation, as one saved before the domains were limited.
     *
     * @param string|null $url  the URL of the remote file, null when the asset has none
     * @param int|null    $size the size of the file in bytes, null when it is not known yet
     */
    private function createRemoteAsset(?string $url, ?int $size): Asset
    {
        $asset = new Asset();
        $asset->setTitle('Remote image');
        $asset->setAlias('remote-image');
        $asset->setStorageLocation('remote');
        $asset->setRemotePath($url);
        $asset->setExtension('jpg');
        $asset->setSize($size);

        $this->em->persist($asset);
        $this->em->flush();

        return $asset;
    }

    /**
     * Saves an asset whose URL redirects to a domain that is not allowed, and reads it from the database.
     */
    private function readRedirectedAsset(): Asset
    {
        return $this->readRemoteAsset('redirect.php/image.jpg');
    }

    /**
     * Saves an asset with a file of the local server and an unknown size, and reads it from the database.
     *
     * @param string $fixture the path of the file on the local server
     */
    private function readRemoteAsset(string $fixture): Asset
    {
        $assetId = $this->createRemoteAsset($this->serveRemoteFile($fixture), null)->getId();
        $this->em->clear();

        $asset = $this->em->find(Asset::class, $assetId);
        $this->assertInstanceOf(Asset::class, $asset);

        return $asset;
    }

    /**
     * Returns the text of the last answer, with its HTML entities decoded.
     */
    private function getResponseContent(): string
    {
        return html_entity_decode((string) $this->client->getResponse()->getContent());
    }
}
