<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests\Controller;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Entity\AssetRepository;
use Mautic\AssetBundle\Service\ArchiveBuilder;
use Mautic\AssetBundle\Service\BatchDownloadRequestValidator;
use Mautic\AssetBundle\Tests\Asset\AbstractAssetTestCase;
use Mautic\AssetBundle\Tests\RemoteFileServerTrait;
use Mautic\CoreBundle\Tests\Traits\ControllerTrait;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\PageBundle\Tests\Controller\PageControllerTest;
use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Entity\Plugin;
use Mautic\ProjectBundle\Entity\Project;
use Mautic\UserBundle\Entity\Permission;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use Mautic\UserBundle\Model\RoleModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class AssetControllerFunctionalTest extends AbstractAssetTestCase
{
    use ControllerTrait;
    use RemoteFileServerTrait;

    private const string SALES_USER = 'sales';

    private const string ADMIN_USER = 'admin';

    private const string BATCH_DOWNLOAD_PATH = '/s/assets/batchDownload';

    protected function setUp(): void
    {
        $this->configParams['validate_remote_domains'] = false;
        $this->configParams['site_url']                = 'https://site.tld';
        $this->configParams['allowed_extensions']      = ['jpg', 'zip', 'txt'];

        if (in_array($this->name(), ['testCreateNewRemoteAssetWithValidateRemoteDomainsEnabled', 'testCreateAndEditRemoteImageAssetWithQueryString'], true)) {
            $this->configParams['validate_remote_domains'] = true;
            $this->configParams['allowed_remote_domains']  = [
                'first-allowed.tld',
                'second-allowed.tld',
                '127.0.0.1',
            ];
        }

        parent::setUp();
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function requestBatchDownload(array $parameters = []): void
    {
        $parameters['_token'] = $this->getCsrfToken(BatchDownloadRequestValidator::CSRF_TOKEN_ID);
        $this->client->request(Request::METHOD_POST, self::BATCH_DOWNLOAD_PATH, $parameters);
    }

    public static function cloudProviderPublishedStateProvider(): iterable
    {
        yield 'unpublished cloud provider hides remote browse' => [false, 0];
        yield 'published cloud provider shows remote browse'   => [true, 1];
    }

    #[DataProvider('cloudProviderPublishedStateProvider')]
    public function testNewAssetRemoteBrowseFollowsCloudProviderPublishedState(bool $isPublished, int $expectedCount): void
    {
        $this->createCloudStorageIntegration($isPublished);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/assets/new');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('#asset_storageLocation_1'));
        $this->assertCount($expectedCount, $crawler->filter('#remote-button a'));
    }

    #[DataProvider('cloudProviderPublishedStateProvider')]
    public function testEditAssetRemoteBrowseFollowsCloudProviderPublishedState(bool $isPublished, int $expectedCount): void
    {
        $asset = $this->createAsset(['title' => 'Local asset for remote browse']);
        $this->createCloudStorageIntegration($isPublished);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/assets/edit/'.$asset->getId());
        $this->assertResponseIsSuccessful();
        $this->assertCount($expectedCount, $crawler->filter('#remote-button a'));
    }

    #[DataProvider('cloudProviderPublishedStateProvider')]
    public function testRemoteBrowseModalListsCloudProviderFollowingPublishedState(bool $isPublished, int $expectedCount): void
    {
        $this->createCloudStorageIntegration($isPublished);

        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/assets/remote?tmpl=modal');
        $this->assertResponseIsSuccessful();
        $responseData = json_decode((string) $this->client->getResponse()->getContent(), true);
        $crawler      = new Crawler($responseData['newContent']);
        $this->assertCount($expectedCount, $crawler->filter('#tabAmazonS3'));
    }

    public function testFetchRemoteFilesRejectsUnpublishedCloudProvider(): void
    {
        $this->createCloudStorageIntegration(false);

        $this->client->xmlHttpRequest(
            Request::METHOD_POST,
            '/s/ajax',
            ['action' => 'asset:fetchRemoteFiles', 'provider' => 'AmazonS3', 'path' => ''],
            [],
            $this->createAjaxHeaders()
        );
        $this->assertResponseIsSuccessful();
        $responseData = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame(0, $responseData['success']);
        $this->assertArrayNotHasKey('message', $responseData);
    }

    private function createCloudStorageIntegration(bool $isPublished): void
    {
        $plugin = new Plugin();
        $plugin->setName('Cloud Storage');
        $plugin->setBundle('MauticCloudStorageBundle');
        $this->em->persist($plugin);

        $integration = new Integration();
        $integration->setName('AmazonS3');
        $integration->setIsPublished($isPublished);
        $integration->setPlugin($plugin);
        $integration->setSupportedFeatures(['cloud_storage']);
        $this->em->persist($integration);

        $this->em->flush();
    }

    public function testCreateAndEditRemoteImageAssetWithQueryString(): void
    {
        $title   = 'Remote image asset with query string';
        $fileUrl = $this->serveRemoteFile('image.jpg').'?hmac=SoX9UoHhN8HyklRA4A3vcCWJMVtiBXUg0W4ljWTor7s';

        $crawlerCreate = $this->client->request(Request::METHOD_GET, '/s/assets/new');
        $createForm    = $crawlerCreate->selectButton('Save')->form();
        $createForm->setValues([
            'asset[title]'           => $title,
            'asset[storageLocation]' => 'remote',
            'asset[remotePath]'      => $fileUrl,
        ]);

        $crawlerAfterSubmit = $this->client->submit($createForm);
        $this->assertResponseIsSuccessful();
        $createErrors = $crawlerAfterSubmit->filter('div.has-error')->each(static fn ($node): string => trim($node->text()));
        $this->assertCount(0, $createErrors, 'Expected no validation errors for valid remote image URL with query string, got: '.implode(' | ', $createErrors));

        $asset = $this->getService(AssetRepository::class)->findOneBy(['title' => $title]);
        $this->assertInstanceOf(Asset::class, $asset, 'Asset should be created successfully');

        $crawlerEdit = $this->client->request(Request::METHOD_GET, '/s/assets/edit/'.$asset->getId());
        $editForm    = $crawlerEdit->selectButton('Save')->form();

        $crawlerAfterEdit = $this->client->submit($editForm);
        $this->assertResponseIsSuccessful();
        $editErrors = $crawlerAfterEdit->filter('div.has-error')->each(static fn ($node): string => trim($node->text()));
        $this->assertCount(0, $editErrors, 'Expected no validation errors when re-saving edited remote asset URL with query string, got: '.implode(' | ', $editErrors));

        $this->em->clear();
        $editedAsset = $this->em->find(Asset::class, $asset->getId());
        $this->assertInstanceOf(Asset::class, $editedAsset);
        $this->assertSame('remote', $editedAsset->getStorageLocation());
        $this->assertSame($fileUrl, $editedAsset->getRemotePath());
        $this->assertSame('jpg', strtolower((string) $editedAsset->getExtension()));
    }

    public function testCreateNewLocalZipAssetCanBeSaved(): void
    {
        $tmpId         = uniqid('tmp_', true);
        $zipName       = 'ticket-15111.zip';
        $assetTitle    = 'Local ZIP asset '.uniqid();
        $tmpUploadFile = tempnam(sys_get_temp_dir(), 'asset_zip_');

        if (false === $tmpUploadFile) {
            self::fail('Unable to create temporary file for ZIP upload test.');
        }

        $zipArchive = new \ZipArchive();
        $zipArchive->open($tmpUploadFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zipArchive->addFromString('readme.txt', 'ZIP upload test content');
        $zipArchive->close();

        $uploadedFile = new UploadedFile($tmpUploadFile, $zipName, 'application/zip', null, true);

        $this->client->request(
            Request::METHOD_POST,
            '/s/_uploader/asset/upload',
            ['tempId' => $tmpId],
            ['file'   => $uploadedFile]
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $uploadResponse = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($uploadResponse);
        $this->assertArrayNotHasKey('error', $uploadResponse, (string) $this->client->getResponse()->getContent());
        $this->assertArrayHasKey('tmpFileName', $uploadResponse, (string) $this->client->getResponse()->getContent());

        $response = $this->client->request(Request::METHOD_GET, '/s/assets/new');
        $this->assertResponseIsSuccessful();

        $form                               = $response->filter('form[name="asset"]')->form();
        $data                               = $form->getPhpValues();
        $data['asset']['tempId']            = $tmpId;
        $data['asset']['tempName']          = $uploadResponse['tmpFileName'];
        $data['asset']['originalFileName']  = $zipName;
        $data['asset']['storageLocation']   = 'local';
        $data['asset']['title']             = $assetTitle;
        $data['asset']['description']       = 'Regression test for ZIP upload save flow';

        $this->client->submit($form, $data);

        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString(
            'Upload failed as the file extension, zip',
            (string) $this->client->getResponse()->getContent()
        );

        $asset = $this->getService(AssetRepository::class)->findOneBy(['title' => $assetTitle]);
        $this->assertInstanceOf(Asset::class, $asset);
        $this->assertSame('zip', strtolower((string) $asset->getExtension()));

        if (file_exists($tmpUploadFile)) {
            unlink($tmpUploadFile);
        }
    }

    /**
     * Index action should return status code 200.
     */
    public function testIndexAction(): void
    {
        $asset = new Asset();
        $asset->setTitle('test');
        $asset->setAlias('test');
        $asset->setDateAdded(new \DateTime('2020-02-07 20:29:02'));
        $asset->setDateModified(new \DateTime('2020-03-21 20:29:02'));
        $asset->setCreatedByUser('Test User');

        $this->em->persist($asset);
        $this->em->flush();
        $this->em->detach($asset);

        $urlAlias   = 'assets';
        $routeAlias = 'asset';
        $column     = 'dateModified';
        $column2    = 'title';
        $tableAlias = 'a.';

        $this->getControllerColumnTests($urlAlias, $routeAlias, $column, $tableAlias, $column2);
    }

    public function testAssetIndexRendersCsrfTokenForBatchDownloadAction(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/assets');

        $this->assertResponseIsSuccessful();

        $downloadButton = $this->client->getCrawler()->filter('[data-mautic-batch-download]');
        $this->assertCount(1, $downloadButton);
        $this->assertNotEmpty($downloadButton->attr('data-csrf-token'));
    }

    public function testAssetIndexRendersTypeQuickFilterGroup(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/assets');

        $this->assertResponseIsSuccessful();
        $translator   = self::getContainer()->get(Translator::class);
        $quickFilters = $this->getQuickFiltersCrawler();
        $this->assertCount(4, $quickFilters->filter('[data-conflict-group="mautic.asset.quick_filters.type"]'));
        $this->assertCount(1, $quickFilters->filter('[data-filter="is:image"]'));

        $typeLabelKeys = [
            'is:image'    => 'mautic.asset.type.image',
            'is:video'    => 'mautic.asset.type.video',
            'is:document' => 'mautic.asset.type.document',
            'is:audio'    => 'mautic.asset.type.audio',
        ];
        foreach ($typeLabelKeys as $command => $labelKey) {
            $this->assertStringContainsString(
                $translator->trans($labelKey),
                $quickFilters->filter('[data-filter="'.$command.'"]')->text()
            );
        }
    }

    public function testAssetSizes(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/ajax?action=email:getAttachmentsSize&assets%5B%5D='.$this->asset->getId());
        $this->assertResponseIsSuccessful();
        $this->assertSame('{"size":"178 bytes"}', $this->client->getResponse()->getContent());
    }

    public function testBatchDownloadRejectsGetRequests(): void
    {
        $this->client->request(Request::METHOD_GET, self::BATCH_DOWNLOAD_PATH);

        self::assertResponseStatusCodeSame(Response::HTTP_METHOD_NOT_ALLOWED);
        $this->assertSame(Request::METHOD_POST, $this->client->getResponse()->headers->get('Allow'));
    }

    public function testBatchDownloadRejectsPostWithoutCsrfToken(): void
    {
        $this->client->request(Request::METHOD_POST, self::BATCH_DOWNLOAD_PATH);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testBatchDownloadRejectsPostWithInvalidCsrfToken(): void
    {
        $this->client->request(Request::METHOD_POST, self::BATCH_DOWNLOAD_PATH, ['_token' => 'invalid']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testBatchDownloadRequiresViewPermission(): void
    {
        $user = $this->getUser(self::SALES_USER);
        $this->setPermission($user, ['asset:assets' => []]);

        $this->logoutUser();
        $this->loginUser($user);
        $this->requestBatchDownload(['ids' => json_encode([$this->asset->getId()], JSON_THROW_ON_ERROR)]);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testBatchDownloadRequiresViewOtherPermissionForAnotherUsersAsset(): void
    {
        $assetOwner = $this->getUser(self::ADMIN_USER);
        $downloader = $this->getUser(self::SALES_USER);
        $this->setPermission($downloader, ['asset:assets' => ['viewown']]);
        $this->asset->setCreatedBy($assetOwner->getId());
        $this->em->persist($this->asset);
        $this->em->flush();

        $this->logoutUser();
        $this->loginUser($downloader);
        $this->requestBatchDownload(['ids' => json_encode([$this->asset->getId()], JSON_THROW_ON_ERROR)]);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testBatchDownloadWithoutIdsReturnsError(): void
    {
        $this->requestBatchDownload();

        $response   = $this->client->getResponse();
        $translator = $this->getService(Translator::class);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $content = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('message', $content);
        $this->assertSame($translator->trans('mautic.asset.asset.batch_download.error.no_selection', [], 'flashes'), $content['message']);
        $this->assertArrayHasKey('flashes', $content);
    }

    public function testBatchDownloadRejectsObjectShapedIds(): void
    {
        $this->requestBatchDownload(['ids' => '{"asset": 1}']);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testBatchDownloadRejectsMoreThanOneHundredAssets(): void
    {
        $ids = json_encode(array_fill(0, 101, 99999999), JSON_THROW_ON_ERROR);
        $this->requestBatchDownload(['ids' => $ids]);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $content    = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $translator = $this->getService(Translator::class);

        $this->assertSame(
            $translator->trans('mautic.asset.asset.batch_download.error.too_many', [], 'flashes'),
            $content['message']
        );
    }

    public function testBatchDownloadRejectsAssetsAboveMaximumTotalSize(): void
    {
        $file = fopen($this->csvPath, 'c+');
        $this->assertNotFalse($file);

        try {
            $this->assertTrue(ftruncate($file, ArchiveBuilder::MAX_TOTAL_ASSET_SIZE_BYTES + 1));
        } finally {
            fclose($file);
        }

        $ids = json_encode([$this->asset->getId()], JSON_THROW_ON_ERROR);
        $this->requestBatchDownload(['ids' => $ids]);

        $response   = $this->client->getResponse();
        $archivePath = $response instanceof BinaryFileResponse ? $response->getFile()->getPathname() : null;

        try {
            self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

            $content    = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $translator = $this->getService(Translator::class);

            $this->assertSame(
                $translator->trans('mautic.asset.asset.batch_download.error.too_large', [], 'flashes'),
                $content['message']
            );
        } finally {
            if (null !== $archivePath && is_file($archivePath)) {
                unlink($archivePath);
            }
        }
    }

    public function testBatchDownloadReturnsZipWithSanitizedTitles(): void
    {
        $this->asset->setOriginalFileName('Asset controller test. Preview action.png');
        $this->em->persist($this->asset);
        $this->em->flush();

        $assetId = $this->asset->getId();
        $ids     = json_encode([$assetId, $assetId], JSON_THROW_ON_ERROR);

        $this->requestBatchDownload(['ids' => $ids]);

        $response = $this->client->getResponse();

        self::assertResponseIsSuccessful();
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));

        $contentDisposition = $response->headers->get('Content-Disposition');
        $this->assertStringContainsString('assets-batch-', (string) $contentDisposition);
        $this->assertStringEndsWith('.zip', $contentDisposition);

        $zipContent = $this->client->getInternalResponse()->getContent();

        $zipPath = tempnam(sys_get_temp_dir(), 'mautic_asset_batch_test_');
        $this->assertNotFalse($zipPath);
        file_put_contents($zipPath, $zipContent);

        $zipArchive = new \ZipArchive();
        $this->assertTrue($zipArchive->open($zipPath));
        $this->assertSame(1, $zipArchive->numFiles);

        $entryName     = $zipArchive->getNameIndex(0);
        $entryContents = $zipArchive->getFromName($entryName);

        $this->assertStringContainsString('asset', mb_strtolower($entryName));
        $this->assertStringContainsString('controller', mb_strtolower($entryName));
        $this->assertStringContainsString('test', mb_strtolower($entryName));
        $this->assertStringEndsWith('.png', $entryName);
        $this->assertSame($this->expectedPngContent, $entryContents);

        $zipArchive->close();
        unlink($zipPath);
    }

    public function testBatchDownloadRejectsRemoteAssets(): void
    {
        $remoteAsset = $this->createAsset([
            'title'   => 'Remote asset',
            'storage' => 'remote',
            'path'    => 'http://127.0.0.1/internal-resource',
        ]);

        $ids = json_encode([$remoteAsset->getId()], JSON_THROW_ON_ERROR);

        $this->requestBatchDownload(['ids' => $ids]);

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        $content    = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $translator = $this->getService(Translator::class);

        $this->assertSame(
            $translator->trans('mautic.asset.asset.batch_download.error.remote_unsupported', [], 'flashes'),
            $content['message']
        );
    }

    /**
     * Preview action should return the file content.
     */
    public function testPreviewActionStreamByDefault(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/assets/preview/'.$this->asset->getId());
        ob_start();
        $response = $this->client->getResponse();
        $response->sendContent();
        $content = ob_get_contents();
        ob_end_clean();

        $this->assertResponseIsSuccessful();
        $this->assertSame($this->expectedMimeType, $response->headers->get('Content-Type'));
        $this->assertNotSame($this->expectedContentDisposition.$this->asset->getOriginalFileName(), $response->headers->get('Content-Disposition'));
        $this->assertSame($this->expectedPngContent, $content);
    }

    /**
     * Preview action should return the file content.
     */
    public function testPreviewActionStreamIsZero(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/assets/preview/'.$this->asset->getId().'?stream=0&download=1');
        ob_start();
        $response = $this->client->getResponse();
        $response->sendContent();
        $content = ob_get_contents();
        ob_end_clean();

        $this->assertResponseIsSuccessful();
        $this->assertSame($this->expectedContentDisposition.$this->asset->getOriginalFileName(), $response->headers->get('Content-Disposition'));
        $this->assertSame($this->expectedPngContent, $content);
    }

    /**
     * Preview action should return the html code.
     */
    public function testPreviewActionStreamDownloadAreZero(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/assets/preview/'.$this->asset->getId().'?stream=0&download=0');
        ob_start();
        $response = $this->client->getResponse();
        $response->sendContent();
        $content = ob_get_contents();
        ob_end_clean();

        $this->assertResponseIsSuccessful($content);
        $this->assertNotSame($this->expectedPngContent, $content);
        self::assertResponseIsSuccessful();

        PageControllerTest::assertStringContainsString(
            '/asset/'.$this->asset->getSlug(),
            (string) $content,
            'The return must contain the assert slug'
        );
    }

    /**
     * @param list<string> $permission
     */
    #[DataProvider('getValuesProvider')]
    public function testEditWithPermissions(string $route, array $permission, int $expectedStatusCode, string $userCreatorUN): void
    {
        $userCreator = $this->getUser($userCreatorUN);
        $userEditor  = $this->getUser(self::SALES_USER);
        $this->setPermission($userEditor, ['asset:assets' => $permission]);

        $asset = new Asset();
        $asset->setTitle('Asset A');
        $asset->setAlias('asset-a');
        $asset->setStorageLocation('local');
        $asset->setPath('broken-image.jpg');
        $asset->setExtension('jpg');
        $asset->setCreatedByUser($userCreator->getUserIdentifier());
        $asset->setCreatedBy($userCreator->getId());
        $this->em->persist($asset);
        $this->em->flush();
        $this->em->clear();

        $this->logoutUser();

        $this->loginUser($userEditor);

        $this->client->request(Request::METHOD_GET, "/s/assets/{$route}/{$asset->getId()}");

        self::assertResponseStatusCodeSame($expectedStatusCode);
    }

    /**
     * @return \Generator<string, mixed[]>
     */
    public static function getValuesProvider(): \Generator
    {
        yield 'The sales user with edit own permission can edits its own asset' => [
            'route'              => 'edit',
            'permission'         => ['editown'],
            'expectedStatusCode' => Response::HTTP_OK,
            'userCreatorUN'      => self::SALES_USER,
        ];

        yield 'The sales user with edit own permission cannot edit asset created by admin' => [
            'route'              => 'edit',
            'permission'         => ['editown'],
            'expectedStatusCode' => Response::HTTP_FORBIDDEN,
            'userCreatorUN'      => self::ADMIN_USER,
        ];

        yield 'The sales user with edit other permission can edit asset created by admin' => [
            'route'              => 'edit',
            'permission'         => ['editown', 'editother'],
            'expectedStatusCode' => Response::HTTP_OK,
            'userCreatorUN'      => self::ADMIN_USER,
        ];

        yield 'The sales user with view own permission cannot edit or asset created by admin' => [
            'route'              => 'edit',
            'permission'         => ['viewown'],
            'expectedStatusCode' => Response::HTTP_FORBIDDEN,
            'userCreatorUN'      => self::ADMIN_USER,
        ];

        yield 'The sales user with view other permission cannot edit asset created by admin' => [
            'route'              => 'edit',
            'permission'         => ['viewown', 'viewother'],
            'expectedStatusCode' => Response::HTTP_FORBIDDEN,
            'userCreatorUN'      => self::ADMIN_USER,
        ];

        yield 'The sales user with view own permission cannot view asset created by admin' => [
            'route'              => 'view',
            'permission'         => ['viewown'],
            'expectedStatusCode' => Response::HTTP_FORBIDDEN,
            'userCreatorUN'      => self::ADMIN_USER,
        ];

        yield 'The sales user with view others permission can view asset created by admin' => [
            'route'              => 'view',
            'permission'         => ['viewown', 'viewother'],
            'expectedStatusCode' => Response::HTTP_OK,
            'userCreatorUN'      => self::ADMIN_USER,
        ];

        yield 'The sales user with view own permission can view its own asset' => [
            'route'              => 'view',
            'permission'         => ['viewown'],
            'expectedStatusCode' => Response::HTTP_OK,
            'userCreatorUN'      => self::SALES_USER,
        ];
    }

    public function testAssetUploadPathTraversal(): void
    {
        $container = $this->getContainer();

        // Get CSRF token
        $csrfToken = $container->get(CsrfTokenManagerInterface::class)->getToken('mautic_ajax_post')->getValue();

        // Create a temporary file
        $tempFile = tempnam(sys_get_temp_dir(), 'test_');
        file_put_contents($tempFile, '111');

        // Prepare the file for upload
        $uploadedFile = new UploadedFile(
            $tempFile,
            'test.txt',
            'text/plain',
            null,
            true
        );

        $tmpDir = 'tmp_'.substr(md5(uniqid()), 0, 13);

        $this->client->request(
            Request::METHOD_POST,
            '/s/_uploader/asset/upload',
            ['tempId' => '../../'.$tmpDir],
            ['file'   => $uploadedFile],
            [
                'HTTP_X-Requested-With' => 'XMLHttpRequest',
                'HTTP_X-CSRF-Token'     => $csrfToken,
            ]
        );

        $response = $this->client->getResponse();

        // Assert response is successful
        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());

        // Decode JSON response
        $responseData = json_decode($response->getContent(), true);

        // Assert the response contains expected keys
        $this->assertArrayHasKey('tmpFileName', $responseData);

        // Assert file was created in the correct directory
        $expectedDir      = $container->getParameter('mautic.upload_dir').implode('/', ['', 'tmp', $tmpDir]);
        $expectedFilePath = implode('/', [$expectedDir, $responseData['tmpFileName']]);
        $this->assertFileExists($expectedFilePath);

        // Clean up
        if (file_exists($expectedFilePath)) {
            unlink($expectedFilePath);
        }
        if (is_dir($expectedDir)) {
            rmdir($expectedDir);
        }
        if (file_exists($tempFile)) {
            unlink($tempFile);
        }
    }

    private function getUser(string $username): User
    {
        $repository = $this->getService(UserRepository::class);

        return $repository->findOneBy(['username' => $username]);
    }

    /**
     * @param array<string, list<string>> $permissions
     */
    private function setPermission(User $user, array $permissions): void
    {
        $role = $user->getRole();
        $this->assertInstanceOf(Role::class, $role);

        // Delete previous permissions
        $this->em->createQueryBuilder()
            ->delete(Permission::class, 'p')
            ->where('p.bundle = :bundle')
            ->andWhere('p.role = :role_id')
            ->setParameter('bundle', 'asset')
            ->setParameter('role_id', $role->getId())
            ->getQuery()
            ->execute();

        // Set new permissions
        $role->setIsAdmin(false);
        $roleModel = $this->getService(RoleModel::class);
        $roleModel->setRolePermissions($role, $permissions);
        $this->em->persist($role);
        $this->em->flush();
    }

    public function testPostRequestWithWrongTempNameAndOriginalFileNameFileExtension(): void
    {
        $response = $this->client->request(
            Request::METHOD_GET,
            '/s/assets/new',
        );
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $form                              = $response->filter('form[name="asset"]')->form();
        $data                              = $form->getPhpValues();
        $data['asset']['tempName']         = 'image2.php';
        $data['asset']['originalFileName'] = 'originalImage2.php';
        $data['asset']['storageLocation']  = 'local';
        $data['asset']['title']            = 'title';
        $data['asset']['description']      = 'description';
        $this->client->submit($form, $data);
        preg_match_all('/Upload failed as the file extension, php/', $this->client->getResponse()->getContent(), $matches);
        $this->assertCount(1, $matches[0]);
        $this->assertStringContainsString('Upload failed as the file extension, php', (string) $this->client->getResponse()->getContent());
    }

    public function testPostRequestWithWrongTempNameFileExtension(): void
    {
        $response = $this->client->request(
            Request::METHOD_GET,
            '/s/assets/new',
        );
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $form                              = $response->filter('form[name="asset"]')->form();
        $data                              = $form->getPhpValues();
        $data['asset']['tempName']         = 'image2.php';
        $data['asset']['originalFileName'] = 'originalImage2.png';
        $data['asset']['storageLocation']  = 'local';
        $data['asset']['title']            = 'title';
        $data['asset']['description']      = 'description';
        $this->client->submit($form, $data);
        preg_match_all('/Upload failed as the file extension, php/', $this->client->getResponse()->getContent(), $matches);
        $this->assertCount(1, $matches[0]);
        $this->assertStringContainsString('Upload failed as the file extension, php', (string) $this->client->getResponse()->getContent());
    }

    public function testPostResquetSuccessWithCorrectFileExtension(): void
    {
        $response = $this->client->request(
            Request::METHOD_GET,
            '/s/assets/new',
        );
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $form                              = $response->filter('form[name="asset"]')->form();
        $data                              = $form->getPhpValues();
        $data['asset']['tempName']         = 'image.png';
        $data['asset']['originalFileName'] = 'originalImage.png';
        $data['asset']['storageLocation']  = 'local';
        $data['asset']['title']            = 'title';
        $data['asset']['description']      = 'description';
        $this->client->submit($form, $data);
        $this->assertResponseStatusCodeSame(Response::HTTP_OK);
        $this->assertStringNotContainsString('Upload failed as the file extension, php', (string) $this->client->getResponse()->getContent());
    }

    public function testAssetWithProject(): void
    {
        $asset = new Asset();
        $asset->setTitle('test');
        $asset->setAlias('test');
        $this->em->persist($asset);

        $project = new Project();
        $project->setName('Test Project');
        $this->em->persist($project);

        $this->em->flush();
        $this->em->clear();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/assets/edit/'.$asset->getId());
        $form    = $crawler->selectButton('Save')->form();
        $form['asset[projects]']->setValue((string) $project->getId());

        $this->client->submit($form);

        $this->assertResponseIsSuccessful();

        $savedAsset = $this->em->find(Asset::class, $asset->getId());
        $this->assertInstanceOf(Asset::class, $savedAsset);
        $this->assertSame($project->getId(), $savedAsset->getProjects()->first()->getId());
    }

    /**
     * @return iterable<array{string, bool}>
     */
    public static function dataCreateNewRemoteAssetWithValidateRemoteDomainsEnabled(): iterable
    {
        yield 'Not in allowed domains' => ['https://some-domain.com/foo.jpg', false];
        yield 'Is in allowed domains' => ['https://second-allowed.tld/foo.jpg', true];
        yield 'Using site URL' => ['https://site.tld/foo.jpg', true];
    }

    #[DataProvider('dataCreateNewRemoteAssetWithValidateRemoteDomainsEnabled')]
    public function testCreateNewRemoteAssetWithValidateRemoteDomainsEnabled(string $file, bool $isAllowed): void
    {
        $message = 'The remote domain in the URL is not allowed due to security reasons.';
        $crawler = $this->client->request(Request::METHOD_GET, '/s/assets/new');
        $form    = $crawler->selectButton('Save')->form();
        $form->setValues([
            'asset[title]'           => 'Title',
            'asset[storageLocation]' => 'remote',
            'asset[remotePath]'      => $file,
        ]);

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $content = $this->client->getResponse()->getContent();

        if ($isAllowed) {
            $this->assertStringNotContainsString($message, (string) $content);
        } else {
            $this->assertStringContainsString($message, (string) $content);
        }
    }

    private function getQuickFiltersCrawler(): Crawler
    {
        return new Crawler($this->client->getCrawler()->filter('[data-quick-filter]')->attr('data-bs-content'));
    }
}
