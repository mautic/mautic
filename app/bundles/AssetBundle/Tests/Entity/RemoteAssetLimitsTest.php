<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests\Entity;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Tests\RemoteFileServerTrait;
use Mautic\CoreBundle\DTO\AllowedRemoteDomains;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading the data of a remote file has one limit of time and of bytes, its redirects included.
 */
final class RemoteAssetLimitsTest extends TestCase
{
    use RemoteFileServerTrait;

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideValidationSettings(): iterable
    {
        yield 'domains validated' => [true];
        yield 'domains not validated' => [false];
    }

    /**
     * Checks that slow redirects share the limit of one second.
     */
    #[DataProvider('provideValidationSettings')]
    public function testSlowRedirectsStopAtTheTimeLimit(bool $isValidationOn): void
    {
        $asset = $this->createAsset('redirect-loop.php?milliseconds=300&bytes=0', $isValidationOn);

        $this->assertSame('', $asset->getRemoteMimeTypeFromHeader());
        $this->assertLessThanOrEqual(4, count($this->getRemoteFileRequests()));
    }

    /**
     * Checks that at most 20 redirects are followed.
     */
    #[DataProvider('provideValidationSettings')]
    public function testRedirectLoopStopsAfterTwentyRedirects(bool $isValidationOn): void
    {
        $asset = $this->createAsset('redirect-loop.php?milliseconds=0&bytes=0', $isValidationOn);

        $this->assertSame('', $asset->getRemoteMimeTypeFromHeader());
        $this->assertLessThanOrEqual(21, count($this->getRemoteFileRequests()));
    }

    /**
     * Checks that the bodies of the redirects share the limit of 64 KB.
     */
    public function testRedirectsWithABodyStopAtTheLimitOfBytes(): void
    {
        $asset = $this->createAsset('redirect-loop.php?milliseconds=0&bytes=30000', true);

        $this->assertSame('', $asset->getRemoteMimeTypeFromMagicBytes());
        $this->assertCount(3, $this->getRemoteFileRequests());
    }

    /**
     * Checks that the MIME type is read from the start of a file that is larger than the limit of bytes.
     */
    #[DataProvider('provideValidationSettings')]
    public function testMimeTypeOfALargeFileIsRead(bool $isValidationOn): void
    {
        $asset = $this->createAsset('large-image.php', $isValidationOn);

        $this->assertSame('image/jpeg', $asset->getRemoteMimeTypeFromMagicBytes());
    }

    /**
     * Returns a remote asset with a time limit of one second.
     *
     * @param string $fixture        the path of the file on the local server
     * @param bool   $isValidationOn whether only the domain of the local server is allowed
     */
    private function createAsset(string $fixture, bool $isValidationOn): Asset
    {
        $coreParametersHelper = $this->createStub(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->willReturnMap([
            ['validate_remote_domains', null, $isValidationOn],
            ['allowed_remote_domains', null, ['127.0.0.1']],
            ['site_url', null, 'https://site.tld'],
        ]);

        $asset = new class() extends Asset {
            protected const MAX_REMOTE_LOOKUP_SECONDS = 1;
        };
        $asset->setStorageLocation('remote');
        $asset->setRemotePath($this->serveRemoteFile($fixture));
        $asset->setAllowedRemoteDomains(AllowedRemoteDomains::fromConfiguration($coreParametersHelper));

        return $asset;
    }
}
