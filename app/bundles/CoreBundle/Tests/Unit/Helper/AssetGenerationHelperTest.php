<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use Mautic\CoreBundle\Helper\AppVersion;
use Mautic\CoreBundle\Helper\AssetGenerationHelper;
use Mautic\CoreBundle\Helper\BundleHelper;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class AssetGenerationHelperTest extends TestCase
{
    private string $projectDir;

    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->projectDir = sys_get_temp_dir().'/mautic_assets_'.bin2hex(random_bytes(4));
        $this->filesystem->mkdir([$this->projectDir.'/public/media', $this->projectDir.'/node_modules']);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->projectDir);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDevAssetsOutsideWebrootAreLinkedIntoMedia(): void
    {
        $vendorFile = $this->projectDir.'/vendor/twbs/bootstrap-sass/assets/javascripts/bootstrap.js';
        $this->filesystem->dumpFile($vendorFile, '// bootstrap');
        $this->filesystem->dumpFile($this->projectDir.'/node_modules/jquery/dist/jquery.js', '// jquery');

        $scripts = $this->createHelper()->getAssets()['js'];

        $this->assertContains('media/assets/vendor/twbs/bootstrap-sass/assets/javascripts/bootstrap.js', $scripts);
        $this->assertContains('media/assets/node_modules/jquery/dist/jquery.js', $scripts);
        $this->assertSame('// bootstrap', file_get_contents($this->projectDir.'/public/media/assets/vendor/twbs/bootstrap-sass/assets/javascripts/bootstrap.js'));
        $this->assertContains('node_modules/mousetrap/mousetrap.js', $scripts);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLinkToAnotherInstallationIsRepointedToCurrentLibrary(): void
    {
        $this->filesystem->dumpFile($this->projectDir.'/vendor/twbs/bootstrap-sass/assets/javascripts/bootstrap.js', '// bootstrap');
        $this->filesystem->dumpFile($this->projectDir.'/node_modules/jquery/dist/jquery.js', '// jquery');

        $staleLibrary = $this->projectDir.'/old-installation/vendor/twbs/bootstrap-sass/assets/javascripts/bootstrap.js';
        $this->filesystem->dumpFile($staleLibrary, '// stale');
        $mediaLink = $this->projectDir.'/public/media/assets/vendor/twbs/bootstrap-sass/assets/javascripts/bootstrap.js';
        $this->filesystem->symlink($staleLibrary, $mediaLink);

        $this->createHelper()->getAssets();

        $this->assertSame('// bootstrap', file_get_contents($mediaLink));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLinkAlreadyPointingToCurrentLibraryIsKept(): void
    {
        $library = $this->projectDir.'/vendor/twbs/bootstrap-sass/assets/javascripts/bootstrap.js';
        $this->filesystem->dumpFile($library, '// bootstrap');
        $this->filesystem->dumpFile($this->projectDir.'/node_modules/jquery/dist/jquery.js', '// jquery');

        $mediaLink = $this->projectDir.'/public/media/assets/vendor/twbs/bootstrap-sass/assets/javascripts/bootstrap.js';
        $this->filesystem->symlink($library, $mediaLink);

        $this->createHelper()->getAssets();

        $this->assertTrue(is_link($mediaLink));
        $this->assertSame($library, readlink($mediaLink));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testExistingRegularFileInMediaIsNotReplacedByLink(): void
    {
        $this->filesystem->dumpFile($this->projectDir.'/vendor/twbs/bootstrap-sass/assets/javascripts/bootstrap.js', '// bootstrap');
        $this->filesystem->dumpFile($this->projectDir.'/node_modules/jquery/dist/jquery.js', '// jquery');

        $regularFile = $this->projectDir.'/public/media/assets/node_modules/jquery/dist/jquery.js';
        $this->filesystem->dumpFile($regularFile, '// local copy');

        $this->createHelper()->getAssets();

        $this->assertFalse(is_link($regularFile));
        $this->assertSame('// local copy', file_get_contents($regularFile));
    }

    private function createHelper(): AssetGenerationHelper
    {
        $pathsHelper = $this->createMock(PathsHelper::class);
        $pathsHelper->method('getVendorRootPath')->willReturn($this->projectDir);
        $pathsHelper->method('getMediaPath')->willReturn($this->projectDir.'/public/media');
        $pathsHelper->method('getSystemPath')->willReturnCallback(
            fn (string $name): string => match ($name) {
                'assets_root' => $this->projectDir.'/public',
                'media'       => 'media',
                default       => '',
            }
        );

        $bundleHelper = $this->createStub(BundleHelper::class);
        $bundleHelper->method('getMauticBundles')->willReturn([]);

        return new AssetGenerationHelper(
            $bundleHelper,
            $pathsHelper,
            $this->createStub(CoreParametersHelper::class),
            $this->createStub(AppVersion::class)
        );
    }
}
