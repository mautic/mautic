<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[AllowMockObjectsWithoutExpectations]
final class PathsHelperTest extends TestCase
{
    private string $cacheDir = __DIR__.'/resource/paths/cache';

    private string $logsDir  = __DIR__.'/resource/paths/logs';

    private string $rootDir  = __DIR__.'/resource/paths';

    /**
     * @var MockObject&CoreParametersHelper
     */
    private MockObject $coreParametersHelper;

    private PathsHelper $helper;

    protected function setUp(): void
    {
        $this->coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $this->coreParametersHelper->method('get')
            ->willReturnCallback(
                fn (string $key): string => match ($key) {
                    'image_path' => 'media/images',
                    'tmp_path'   => __DIR__.'/resource/paths/tmp',
                    default      => '',
                }
            );
        $this->helper = new PathsHelper(
            $this->createStub(UserHelper::class),
            $this->coreParametersHelper,
            $this->cacheDir,
            $this->logsDir,
            $this->rootDir
        );
    }

    public function testGetLocalConfigFile(): void
    {
        // Under paratest each worker sets MAUTIC_LOCAL_CONFIG_FILE to isolate its
        // config/local.php; neutralize it here so this test asserts the default resolution.
        $previous = getenv('MAUTIC_LOCAL_CONFIG_FILE');
        putenv('MAUTIC_LOCAL_CONFIG_FILE');

        try {
            $this->assertSame(__DIR__.'/resource/paths/config/local.php', realpath($this->helper->getLocalConfigurationFile()));
        } finally {
            if (false !== $previous) {
                putenv('MAUTIC_LOCAL_CONFIG_FILE='.$previous);
            }
        }
    }

    public function testGetCachePath(): void
    {
        $this->assertSame($this->cacheDir, $this->helper->getCachePath());
    }

    public function testGetRootPath(): void
    {
        $this->assertSame(__DIR__.'/resource/paths', $this->helper->getRootPath());
    }

    public function testGetTemporaryPath(): void
    {
        $this->assertSame(__DIR__.'/resource/paths/tmp', $this->helper->getTemporaryPath());
    }

    public function testGetLogsPath(): void
    {
        $this->assertSame($this->logsDir, $this->helper->getLogsPath());
    }

    public function testGetImagesPath(): void
    {
        $this->assertSame(__DIR__.'/resource/paths/media/images', $this->helper->getImagePath());
    }

    public function testExplicitImagesRootTakesPrecedenceOverLocalRoot(): void
    {
        $helper = $this->withPaths([
            'images_root' => __DIR__.'/resource/paths/public-images/',
        ]);

        $this->assertSame(
            __DIR__.'/resource/paths/public-images/media/images',
            $helper->getImagePath(),
        );
    }

    public function testConfiguredRootMustBeAtTheStartOfThePath(): void
    {
        $helper = $this->withPaths([
            'translations_root' => '/configured-root',
            'translations'      => 'prefix/configured-root/translations',
        ]);

        $this->assertSame(
            '/configured-root/prefix/configured-root/translations',
            $helper->getTranslationsPath(),
        );
    }

    public function testPathBeginningWithConfiguredRootIsUnchanged(): void
    {
        $helper = $this->withPaths([
            'translations_root' => '/configured-root/',
            'translations'      => '/configured-root/translations',
        ]);

        $this->assertSame('/configured-root/translations', $helper->getTranslationsPath());
    }

    public function testFilesystemRootPrefixesRelativePath(): void
    {
        $helper = $this->withPaths([
            'translations_root' => '/',
            'translations'      => 'translations',
        ]);

        $this->assertSame('/translations', $helper->getTranslationsPath());
    }

    public function testPathMatchingConfiguredRootExactlyIsUnchanged(): void
    {
        $helper = $this->withPaths([
            'translations_root' => '/configured-root',
            'translations'      => '/configured-root',
        ]);

        $this->assertSame('/configured-root', $helper->getTranslationsPath());
    }

    public function testPathBeginningWithConfiguredRootNameButOutsideDirectoryIsPrefixed(): void
    {
        $helper = $this->withPaths([
            'translations_root' => 'configured-root',
            'translations'      => 'configured-root-other/translations',
        ]);

        $this->assertSame(
            'configured-root/configured-root-other/translations',
            $helper->getTranslationsPath(),
        );
    }

    public function testGetTranslationsPath(): void
    {
        $this->assertSame(__DIR__.'/resource/paths/translations', $this->helper->getTranslationsPath());
    }

    public function testGetThemesPath(): void
    {
        $this->assertSame(__DIR__.'/resource/paths/themes', $this->helper->getThemesPath());
    }

    public function testGetAssetsPath(): void
    {
        $this->assertSame(__DIR__.'/resource/paths/media', $this->helper->getAssetsPath());
    }

    public function testGetCoreBundlesPath(): void
    {
        $this->assertSame(__DIR__.'/resource/paths/app/bundles', $this->helper->getCoreBundlesPath());
    }

    public function testGetPluginsPath(): void
    {
        $this->assertSame(__DIR__.'/resource/paths/plugins', $this->helper->getPluginsPath());
    }

    public function testGetImportCampaignsPath(): void
    {
        $campaignImportPath = __DIR__.'/resource/paths/import/campaigns';

        $this->coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $this->coreParametersHelper->method('get')
            ->willReturnCallback(
                fn (string $key): string => match ($key) {
                    'import_campaigns_dir' => $campaignImportPath,
                    'image_path'           => 'media/images',
                    'tmp_path'             => __DIR__.'/resource/paths/tmp',
                    default                => '',
                }
            );

        $helper = new PathsHelper($this->createStub(UserHelper::class), $this->coreParametersHelper, $this->cacheDir, $this->logsDir, $this->rootDir);

        $this->assertSame($campaignImportPath, $helper->getImportCampaignsPath());
    }

    public function testTempDirectoryIsCreatedIfItDoesNotExist(): void
    {
        $tempPath = __DIR__.'/resource/paths/no_exist/tmp';

        /** @var UserHelper&MockObject $userHelper */
        $userHelper = $this->createStub(UserHelper::class);

        /** @var CoreParametersHelper&MockObject $coreParametersHelper */
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')
            ->willReturnCallback(
                fn (string $key): string => match ($key) {
                    'tmp_path' => $tempPath,
                    default    => '',
                }
            );

        $this->assertFileDoesNotExist($tempPath);

        $helper = new PathsHelper($userHelper, $coreParametersHelper, $this->cacheDir, $this->logsDir, $this->rootDir);

        $helper->getSystemPath('tmp');

        $this->assertFileExists($tempPath);

        // Cleanup
        $fs = new Filesystem();
        $fs->remove(__DIR__.'/resource/paths/no_exist');
    }

    public function testUserDashboardDirectoryIsCreatedIfItDoesNotExist(): void
    {
        $dashboardDir = __DIR__.'/resource/paths/no_exist/dashboard';

        /** @var UserHelper&MockObject $userHelper */
        $userHelper           = $this->createMock(UserHelper::class);
        $user                 = new User();
        ReflectionHelper::setEntityId($user, 1);
        $userHelper->expects($this->once())->method('getUser')
            ->willReturn($user);

        /** @var CoreParametersHelper&MockObject $coreParametersHelper */
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')
            ->willReturnCallback(
                fn (string $key): string => match ($key) {
                    'dashboard_import_dir' => $dashboardDir,
                    default                => '',
                }
            );

        $this->assertFileDoesNotExist($dashboardDir);

        $helper = new PathsHelper($userHelper, $coreParametersHelper, $this->cacheDir, $this->logsDir, $this->rootDir);
        $helper->getSystemPath('dashboard.user');
        $this->assertFileExists($dashboardDir.'/1');

        // Cleanup
        $fs = new Filesystem();
        $fs->remove(__DIR__.'/resource/paths/no_exist');
    }

    /**
     * Copies the helper with some of its paths replaced, as the paths can't change once the helper is built.
     *
     * @param array<string, string> $paths
     */
    private function withPaths(array $paths): PathsHelper
    {
        $class  = new \ReflectionClass(PathsHelper::class);
        $helper = $class->newInstanceWithoutConstructor();

        foreach ($class->getProperties() as $property) {
            if ($property->isStatic() || !$property->isInitialized($this->helper)) {
                continue;
            }

            $value = $property->getValue($this->helper);
            if ('paths' === $property->getName()) {
                $value = array_merge($value, $paths);
            }

            $property->setValue($helper, $value);
        }

        return $helper;
    }
}
