<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Functional\Controller;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Tests\Functional\Fixtures\FixtureHelper;
use Mautic\CoreBundle\Event\EntityImportEvent;
use Mautic\CoreBundle\Helper\ImportHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class CampaignImportControllerTest extends MauticMysqlTestCase
{
    /**
     * @var string[]
     */
    private array $createdFiles = [];

    protected function setUp(): void
    {
        $this->useCleanupRollback = false;
        parent::setUp();
    }

    protected function beforeTearDown(): void
    {
        (new Filesystem())->remove($this->createdFiles);
    }

    public function testNewAction(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);

        $this->client->request(Request::METHOD_GET, '/s/campaign/import/new');
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringContainsString('campaignImport', (string) $response->getContent());
    }

    public function testCancelAction(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);

        // Start the session by making a request
        $this->client->request(Request::METHOD_GET, '/s/campaign/import/new');

        $this->client->request(Request::METHOD_GET, '/s/campaign/import/cancel');
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testProgressAction(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);

        // Start the session by making a request
        $this->client->request(Request::METHOD_GET, '/s/campaign/import/new');

        $this->client->request(Request::METHOD_GET, '/s/campaign/import/progress');
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringContainsString('campaignImport', (string) $response->getContent());
    }

    public function testUndoAction(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);

        // Make a dummy request to initialize session
        $this->client->request('GET', '/');
        $session = $this->client->getRequest()->getSession();

        // Simulate import summary with NEW entities to trigger undo
        $session->set('mautic.campaign.import.summary', [
            [
                EntityImportEvent::NEW => [
                    Campaign::ENTITY_NAME => [
                        'ids' => [101, 102],
                    ],
                ],
            ],
        ]);
        $session->save();

        $this->client->request('GET', '/s/campaign/import/undo');
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringContainsString('The last import has been undone successfully.', (string) $response->getContent());
    }

    public function testUndoActionWithoutUndoData(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);

        // Dummy request to initialize session
        $this->client->request('GET', '/');
        $session = $this->client->getRequest()->getSession();

        // Simulate import summary with only UPDATE (no NEW data)
        $session->set('mautic.campaign.import.summary', [
            [
                EntityImportEvent::UPDATE => [
                    Campaign::ENTITY_NAME => [
                        'ids' => [201, 202],
                    ],
                ],
            ],
        ]);
        $session->save();

        $this->client->request('GET', '/s/campaign/import/undo');
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());
        $this->assertStringContainsString('No data found for import undo.', (string) $response->getContent());
    }

    public function testProgressActionAnalyzeDataErrors(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);

        $this->client->request('GET', '/');
        $session = $this->client->getRequest()->getSession();
        $session->set('mautic.campaign.import.step', 2);
        $session->set('mautic.campaign.import.file', __DIR__.'/Fixtures/empty.zip');
        $session->save();

        $importHelper = $this->createMock(ImportHelper::class);
        $importHelper->method('readZipFileWithoutAssets')->willReturn([]);
        self::getContainer()->set(ImportHelper::class, $importHelper);

        $this->client->request('GET', '/s/campaign/import/progress');
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testProgressActionAnalyzeDataValid(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->loginUser($user);

        $this->client->request('GET', '/');
        $session = $this->client->getRequest()->getSession();

        $fixturesDir = __DIR__.'/Fixtures';
        if (!is_dir($fixturesDir)) {
            mkdir($fixturesDir, 0775, true);
        }

        $fakePath = $fixturesDir.'/fake.zip';
        file_put_contents($fakePath, 'dummy zip content');

        $session->set('mautic.campaign.import.step', 2);
        $session->set('mautic.campaign.import.file', $fakePath);
        $session->save();

        $importHelper = $this->createMock(ImportHelper::class);
        $importHelper->method('readZipFileWithoutAssets')->willReturn(FixtureHelper::getPayload());
        self::getContainer()->set(ImportHelper::class, $importHelper);

        $this->client->request('GET', '/s/campaign/import/progress');
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());
        @unlink($fakePath);
    }

    /**
     * The import can still be cancelled after its preview, so only the import itself copies the files of the archive.
     */
    public function testOnlyTheImportCopiesTheAssetsAndItNamesTheSkippedImages(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);

        $assetName            = 'import_'.bin2hex(random_bytes(8));
        $assetPath            = self::getContainer()->getParameter('mautic.upload_dir').'/'.$assetName.'.txt';
        $zipPath              = sys_get_temp_dir().'/'.$assetName.'.zip';
        $this->createdFiles[] = $assetPath;
        $this->createdFiles[] = $zipPath;

        (new Filesystem())->dumpFile($assetPath, 'used by an asset');
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('entity_data.json', json_encode(FixtureHelper::getPayload(), JSON_THROW_ON_ERROR));
        $zip->addFromString('assets/'.$assetName.'.txt', 'from the archive');
        $zip->addFromString('assets/'.$assetName.'.svg', 'not XML');
        $zip->close();

        $this->client->request(Request::METHOD_GET, '/');
        $session = $this->client->getRequest()->getSession();
        $session->set('mautic.campaign.import.step', 2);
        $session->set('mautic.campaign.import.file', $zipPath);
        $session->save();

        $this->client->request(Request::METHOD_GET, '/s/campaign/import/progress');
        $this->assertResponseIsSuccessful();
        $this->assertStringEqualsFile($assetPath, 'used by an asset');

        $crawler = $this->client->request(Request::METHOD_GET, '/s/campaign/import/progress');
        $this->assertResponseIsSuccessful();
        $this->assertStringEqualsFile($assetPath, 'from the archive');
        $this->assertStringContainsString('Import successful', $crawler->text());
        $this->assertStringContainsString('The image '.$assetName.'.svg was not imported, because it is not a valid SVG file or is too large.', $crawler->text());
    }

    public function testProgressActionImportEmptyFile(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);

        $this->client->request('GET', '/');
        $session = $this->client->getRequest()->getSession();
        $session->set('mautic.campaign.import.step', 3);
        $session->set('mautic.campaign.import.file', __DIR__.'/Fixtures/empty.zip');
        $session->save();

        $importHelper = $this->createMock(ImportHelper::class);
        $importHelper->method('readZipFile')->willReturn([]);
        self::getContainer()->set(ImportHelper::class, $importHelper);

        $this->client->request('GET', '/s/campaign/import/progress');
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testProgressActionImportValidData(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->loginUser($user);

        $this->client->request('GET', '/');
        $session = $this->client->getRequest()->getSession();

        $fixturesDir = __DIR__.'/Fixtures';
        if (!is_dir($fixturesDir)) {
            mkdir($fixturesDir, 0775, true);
        }

        $fakePath = $fixturesDir.'/fake.zip';
        file_put_contents($fakePath, 'dummy zip content');

        $session->set('mautic.campaign.import.step', 3);
        $session->set('mautic.campaign.import.file', $fakePath);
        $session->save();

        $importHelper = $this->createMock(ImportHelper::class);
        $importHelper->method('readZipFile')->willReturn(FixtureHelper::getPayload());
        self::getContainer()->set(ImportHelper::class, $importHelper);

        $this->client->request('GET', '/s/campaign/import/progress');
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());
        @unlink($fakePath);
    }

    public function testUploadActionWithValidFile(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);

        $tmpFile = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($tmpFile, 'dummy zip content');

        $fileArray = [
            'tmp_name' => $tmpFile,
            'name'     => 'test.zip',
            'type'     => 'application/zip',
            'size'     => filesize($tmpFile),
            'error'    => UPLOAD_ERR_OK,
        ];

        $this->client->request(
            'POST',
            '/s/campaign/import/upload',
            ['campaign_import' => []], // POST data
            ['campaign_import' => ['campaignFile' => $fileArray]]
        );

        $response = $this->client->getResponse();
        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());

        @unlink($tmpFile);
    }
}
