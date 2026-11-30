<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use Mautic\CoreBundle\Helper\AppVersion;
use Mautic\CoreBundle\Helper\AssetGenerationHelper;
use Mautic\CoreBundle\Helper\BundleHelper;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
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

    public function testDevAssetsOutsideWebrootAreLinkedIntoMedia(): void
    {
        $vendorFile = $this->projectDir.'/vendor/twbs/bootstrap-sass/assets/javascripts/bootstrap.js';
        $this->filesystem->dumpFile($vendorFile, '// bootstrap');
        $this->filesystem->dumpFile($this->projectDir.'/node_modules/jquery/dist/jquery.js', '// jquery');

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

        $helper = new AssetGenerationHelper(
            $bundleHelper,
            $pathsHelper,
            $this->createStub(CoreParametersHelper::class),
            $this->createStub(AppVersion::class)
        );

        $scripts = $helper->getAssets()['js'];

        $this->assertContains('media/assets/vendor/twbs/bootstrap-sass/assets/javascripts/bootstrap.js', $scripts);
        $this->assertContains('media/assets/node_modules/jquery/dist/jquery.js', $scripts);
        $this->assertSame('// bootstrap', file_get_contents($this->projectDir.'/public/media/assets/vendor/twbs/bootstrap-sass/assets/javascripts/bootstrap.js'));
        $this->assertContains('node_modules/mousetrap/mousetrap.js', $scripts);
    }
}
