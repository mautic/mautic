<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests\Controller;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Entity\Download;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Download counts are aggregate analytics: they never depend on the visitor being tracked, and nothing links them to the visitor.
 */
final class AssetDownloadCountFunctionalTest extends MauticMysqlTestCase
{
    private const string LOCAL_FILE = 'download-count-test.txt';

    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        $this->configParams['aggregate_analytics'] = !str_contains($this->name(), 'AggregateAnalyticsOff');
        $this->configParams['do_not_track_ips']    = ['203.0.113.9'];

        parent::setUp();
    }

    public function testTrackedDownloadIsCountedAndRecordedOnTheContact(): void
    {
        $asset = $this->createAsset();

        $this->download($asset, []);

        $this->assertCounts($asset, 1, 1);
        $downloads = $this->getContainer()->get(\Mautic\AssetBundle\Entity\DownloadRepository::class)->findBy(['asset' => $asset->getId()]);
        $this->assertCount(1, $downloads);
        $this->assertInstanceOf(\Mautic\LeadBundle\Entity\Lead::class, $downloads[0]->getLead());
        $this->assertInstanceOf(Cookie::class, $this->client->getCookieJar()->get('mautic_device_id'));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function untrackableRequestProvider(): iterable
    {
        yield 'Do Not Track' => [['HTTP_DNT' => '1']];
        yield 'Global Privacy Control' => [['HTTP_SEC_GPC' => '1']];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('untrackableRequestProvider')]
    public function testUntrackedDownloadIsCountedWithoutLinkingItToTheVisitor(array $server): void
    {
        $asset = $this->createAsset();

        $this->download($asset, $server);

        // Without an identifier it can't count as unique
        $this->assertCounts($asset, 1, 0);
        $this->assertCount(0, $this->getContainer()->get(\Mautic\AssetBundle\Entity\DownloadRepository::class)->findBy(['asset' => $asset->getId()]));
        $this->assertNotInstanceOf(Cookie::class, $this->client->getCookieJar()->get('mautic_device_id'));
        $this->assertNotInstanceOf(Cookie::class, $this->client->getCookieJar()->get('mtc_id'));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function notCountedRequestProvider(): iterable
    {
        // Own address, so the bot check isn't skipped for an address another test already looked up
        yield 'bot' => [['REMOTE_ADDR' => '203.0.113.20', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)']];
        yield 'prefetch' => [['HTTP_SEC_PURPOSE' => 'prefetch']];
        yield 'excluded IP address' => [['REMOTE_ADDR' => '203.0.113.9', 'HTTP_DNT' => '1']];
    }

    /**
     * Privacy signals don't stop a count, but traffic Mautic never counted still isn't counted.
     *
     * @param array<string, string> $server
     */
    #[DataProvider('notCountedRequestProvider')]
    public function testDownloadFromBotsPrefetchesAndExcludedAddressesIsNotCounted(array $server): void
    {
        $asset = $this->createAsset();

        $this->download($asset, $server);

        $this->assertCounts($asset, 0, 0);
        $this->assertCount(0, $this->getContainer()->get(\Mautic\AssetBundle\Entity\DownloadRepository::class)->findBy(['asset' => $asset->getId()]));
    }

    public function testFirstDownloadAfterAMissingFileStillCountsAsUnique(): void
    {
        $uploadDir = self::getContainer()->get(CoreParametersHelper::class)->get('upload_dir');
        $file      = $uploadDir.'/'.self::LOCAL_FILE;
        @unlink($file);

        $asset = new Asset();
        $asset->setTitle('Local asset');
        $asset->setAlias('local-asset');
        $asset->setStorageLocation('local');
        $asset->setPath(self::LOCAL_FILE);
        $asset->setIsPublished(true);
        $this->em->persist($asset);
        $this->em->flush();
        $this->logoutUser();

        try {
            // The same browser first asks for the file while it is missing
            $this->client->request(Request::METHOD_GET, '/asset/'.$asset->getSlug());
            $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
            $this->assertSame(['0', '0'], $this->fetchCounts($asset));
            // The attempt stays on the contact's history
            $this->assertSame(1, $this->getContainer()->get(\Mautic\AssetBundle\Entity\DownloadRepository::class)->count(['asset' => $asset->getId(), 'code' => Response::HTTP_NOT_FOUND]));

            file_put_contents($file, 'restored');

            $this->client->request(Request::METHOD_GET, '/asset/'.$asset->getSlug());
            $this->assertResponseIsSuccessful();
            $this->assertSame(['1', '1'], $this->fetchCounts($asset), 'The first real download is a unique one.');

            $this->client->request(Request::METHOD_GET, '/asset/'.$asset->getSlug());
            $this->assertResponseIsSuccessful();
            $this->assertSame(['2', '1'], $this->fetchCounts($asset), 'The second one is not.');
        } finally {
            @unlink($file);
        }
    }

    public function testDownloadsAreNotCountedWhileAggregateAnalyticsOff(): void
    {
        $asset = $this->createAsset();

        $this->download($asset, []);
        $this->download($asset, ['HTTP_DNT' => '1']);

        $this->assertCounts($asset, 0, 0);
        // Recording the download on the contact is tracking, not aggregate analytics, so it doesn't change
        $this->assertCount(1, $this->getContainer()->get(\Mautic\AssetBundle\Entity\DownloadRepository::class)->findBy(['asset' => $asset->getId()]));
    }

    /**
     * @param array<string, string> $server
     */
    private function download(Asset $asset, array $server): void
    {
        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, '/asset/'.$asset->getSlug(), [], [], $server);
        $this->assertResponseStatusCodeSame(Response::HTTP_FOUND, 'the visitor gets the file either way');
        $this->assertSame($asset->getRemotePath(), $this->client->getResponse()->headers->get('Location'));
    }

    /**
     * Read straight from the table, so the entity manager the requests share is left alone between them.
     *
     * @return array{string, string} the total and the unique download count
     */
    private function fetchCounts(Asset $asset): array
    {
        $counts = $this->connection->fetchNumeric(
            'SELECT download_count, unique_download_count FROM '.MAUTIC_TABLE_PREFIX.'assets WHERE id = ?',
            [$asset->getId()]
        );
        $this->assertIsArray($counts);

        return [(string) $counts[0], (string) $counts[1]];
    }

    private function assertCounts(Asset $asset, int $total, int $unique): void
    {
        $this->em->clear();
        $asset = $this->em->find(Asset::class, $asset->getId());
        $this->assertInstanceOf(Asset::class, $asset);

        $this->assertSame($total, $asset->getDownloadCount(), 'download count');
        $this->assertSame($unique, $asset->getUniqueDownloadCount(), 'unique download count');
    }

    private function createAsset(): Asset
    {
        $asset = new Asset();
        $asset->setTitle('Counted asset');
        $asset->setAlias('counted-asset');
        $asset->setStorageLocation('remote');
        $asset->setRemotePath('https://example.com/counted.pdf');
        $asset->setIsPublished(true);
        $this->em->persist($asset);
        $this->em->flush();

        $this->logoutUser();

        return $asset;
    }
}
