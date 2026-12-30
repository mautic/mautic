<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit;

use Mautic\CoreBundle\Tests\Fixtures\UnopenableFolderStream;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class AppKernelTest extends TestCase
{
    private string $applicationDir;

    private bool $testDirectoryCreated = false;

    protected function setUp(): void
    {
        $this->applicationDir = sys_get_temp_dir().'/mautic_app_kernel_'.bin2hex(random_bytes(6));
        mkdir($this->applicationDir.'/app/config', 0777, true);
        file_put_contents($this->applicationDir.'/app/config/paths.php', '<?php $paths = [];');
        mkdir($this->applicationDir.'/plugins', 0777, true);
        mkdir($this->applicationDir.'/plugins/ReadablePluginBundle', 0777, true);
        file_put_contents(
            $this->applicationDir.'/plugins/ReadablePluginBundle/ReadablePluginBundle.php',
            <<<'PHP'
<?php

namespace MauticPlugin\ReadablePluginBundle;

final class ReadablePluginBundle extends \Symfony\Component\HttpKernel\Bundle\Bundle
{
}
PHP
        );
        require_once $this->applicationDir.'/plugins/ReadablePluginBundle/ReadablePluginBundle.php';
        mkdir($this->applicationDir.'/plugins/.unreadable', 0000);
        $this->testDirectoryCreated = true;

        if (is_readable($this->applicationDir.'/plugins/.unreadable')) {
            $this->markTestSkipped('The test process can read mode-000 directories.');
        }
    }

    protected function tearDown(): void
    {
        if (!$this->testDirectoryCreated) {
            return;
        }

        chmod($this->applicationDir.'/plugins/.unreadable', 0700);
        rmdir($this->applicationDir.'/plugins/.unreadable');
        unlink($this->applicationDir.'/plugins/ReadablePluginBundle/ReadablePluginBundle.php');
        rmdir($this->applicationDir.'/plugins/ReadablePluginBundle');
        rmdir($this->applicationDir.'/plugins');
        unlink($this->applicationDir.'/app/config/paths.php');
        rmdir($this->applicationDir.'/app/config');
        rmdir($this->applicationDir.'/app');
        rmdir($this->applicationDir);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testUnreadablePluginDirectoryDoesNotPreventBundleRegistration(): void
    {
        $logFile = tempnam(sys_get_temp_dir(), 'mautic_app_kernel_log_');
        $this->assertNotFalse($logFile);
        ini_set('log_errors', '1');
        ini_set('error_log', $logFile);

        try {
            $kernel = new class($this->applicationDir) extends \AppKernel {
                public function __construct(private readonly string $testApplicationDir)
                {
                    parent::__construct('prod', false);
                }

                public function getApplicationDir(): string
                {
                    return $this->testApplicationDir;
                }
            };

            $bundles = iterator_to_array($kernel->registerBundles());

            $this->assertContains(
                'MauticPlugin\\ReadablePluginBundle\\ReadablePluginBundle',
                array_map(get_class(...), $bundles)
            );

            $this->assertStringContainsString('.unreadable', (string) file_get_contents($logFile));
        } finally {
            unlink($logFile);
        }
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testUnreadablePluginRootDoesNotPreventBundleRegistration(): void
    {
        $pluginRoot = $this->applicationDir.'/plugins';
        chmod($pluginRoot, 0000);

        if (is_readable($pluginRoot)) {
            chmod($pluginRoot, 0700);
            $this->markTestSkipped('The test process can read mode-000 plugin roots.');
        }

        $logFile = tempnam(sys_get_temp_dir(), 'mautic_app_kernel_log_');
        $this->assertNotFalse($logFile);
        ini_set('log_errors', '1');
        ini_set('error_log', $logFile);

        try {
            $kernel = new class($this->applicationDir) extends \AppKernel {
                public function __construct(private readonly string $testApplicationDir)
                {
                    parent::__construct('prod', false);
                }

                public function getApplicationDir(): string
                {
                    return $this->testApplicationDir;
                }
            };

            $this->assertIsArray(iterator_to_array($kernel->registerBundles()));
            $this->assertStringContainsString('/plugins', (string) file_get_contents($logFile));
        } finally {
            unlink($logFile);
            chmod($pluginRoot, 0700);
        }
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testPluginFolderThatFailsToOpenDoesNotPreventBundleRegistration(): void
    {
        $this->assertTrue(stream_wrapper_register(UnopenableFolderStream::PROTOCOL, UnopenableFolderStream::class));

        $logFile = tempnam(sys_get_temp_dir(), 'mautic_app_kernel_log_');
        $this->assertNotFalse($logFile);
        ini_set('log_errors', '1');
        ini_set('error_log', $logFile);

        try {
            $kernel = new class($this->applicationDir) extends \AppKernel {
                public function __construct(private string $testApplicationDir)
                {
                    parent::__construct('prod', false);
                    $this->testApplicationDir = UnopenableFolderStream::PROTOCOL.'://application';
                }

                public function getApplicationDir(): string
                {
                    return $this->testApplicationDir;
                }
            };

            $this->assertContains(
                'MauticPlugin\\ReadablePluginBundle\\ReadablePluginBundle',
                array_map(get_class(...), iterator_to_array($kernel->registerBundles(), false))
            );
            $this->assertStringContainsString('/plugins/UnopenablePluginBundle" could not be opened', (string) file_get_contents($logFile));
        } finally {
            unlink($logFile);
        }
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testPluginReachedThroughALinkIsRegisteredAndAHiddenOneIsNot(): void
    {
        $pluginsDir = $this->applicationDir.'/plugins';
        $linkedDir  = $this->applicationDir.'/linked/LinkedPluginBundle';
        $this->writePluginBundle($linkedDir, 'LinkedPluginBundle');
        symlink($linkedDir, $pluginsDir.'/LinkedPluginBundle');
        $this->writePluginBundle($pluginsDir.'/.HiddenPluginBundle', 'HiddenPluginBundle');
        file_put_contents($pluginsDir.'/README.txt', 'Not a plugin.');

        $logFile = tempnam(sys_get_temp_dir(), 'mautic_app_kernel_log_');
        $this->assertNotFalse($logFile);
        ini_set('log_errors', '1');
        ini_set('error_log', $logFile);

        try {
            $kernel = new class($this->applicationDir) extends \AppKernel {
                public function __construct(private readonly string $testApplicationDir)
                {
                    parent::__construct('prod', false);
                }

                public function getApplicationDir(): string
                {
                    return $this->testApplicationDir;
                }
            };

            $bundleClasses = array_map(get_class(...), iterator_to_array($kernel->registerBundles(), false));

            $this->assertEqualsCanonicalizing(
                ['MauticPlugin\\ReadablePluginBundle\\ReadablePluginBundle', 'MauticPlugin\\LinkedPluginBundle\\LinkedPluginBundle'],
                array_values(array_filter($bundleClasses, static fn (string $bundleClass): bool => str_starts_with($bundleClass, 'MauticPlugin\\')))
            );
        } finally {
            unlink($logFile);
            unlink($pluginsDir.'/README.txt');
            unlink($pluginsDir.'/.HiddenPluginBundle/HiddenPluginBundle.php');
            rmdir($pluginsDir.'/.HiddenPluginBundle');
            unlink($pluginsDir.'/LinkedPluginBundle');
            unlink($linkedDir.'/LinkedPluginBundle.php');
            rmdir($linkedDir);
            rmdir($this->applicationDir.'/linked');
        }
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testBundlesInVersionControlFoldersAreNotRegistered(): void
    {
        $pluginsDir = $this->applicationDir.'/plugins';
        foreach (['CVS', '_svn', '_darcs'] as $folder) {
            $this->writePluginBundle($pluginsDir.'/'.$folder, 'VersionControlBundle', $folder);
        }

        $logFile = tempnam(sys_get_temp_dir(), 'mautic_app_kernel_log_');
        $this->assertNotFalse($logFile);
        ini_set('log_errors', '1');
        ini_set('error_log', $logFile);

        try {
            $kernel = new class($this->applicationDir) extends \AppKernel {
                public function __construct(private readonly string $testApplicationDir)
                {
                    parent::__construct('prod', false);
                }

                public function getApplicationDir(): string
                {
                    return $this->testApplicationDir;
                }
            };

            $bundleClasses = array_map(get_class(...), iterator_to_array($kernel->registerBundles(), false));

            $this->assertSame(
                ['MauticPlugin\\ReadablePluginBundle\\ReadablePluginBundle'],
                array_values(array_filter($bundleClasses, static fn (string $bundleClass): bool => str_starts_with($bundleClass, 'MauticPlugin\\')))
            );
        } finally {
            unlink($logFile);
            foreach (['CVS', '_svn', '_darcs'] as $folder) {
                unlink($pluginsDir.'/'.$folder.'/VersionControlBundle.php');
                rmdir($pluginsDir.'/'.$folder);
            }
        }
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testApplicationFolderWithPatternCharactersStillFindsItsPlugins(): void
    {
        $bracketedApplicationDir = $this->applicationDir.'[1]';
        symlink($this->applicationDir, $bracketedApplicationDir);

        $logFile = tempnam(sys_get_temp_dir(), 'mautic_app_kernel_log_');
        $this->assertNotFalse($logFile);
        ini_set('log_errors', '1');
        ini_set('error_log', $logFile);

        try {
            $kernel = new class($bracketedApplicationDir) extends \AppKernel {
                public function __construct(private readonly string $testApplicationDir)
                {
                    parent::__construct('prod', false);
                }

                public function getApplicationDir(): string
                {
                    return $this->testApplicationDir;
                }
            };

            $this->assertContains(
                'MauticPlugin\\ReadablePluginBundle\\ReadablePluginBundle',
                array_map(get_class(...), iterator_to_array($kernel->registerBundles(), false))
            );
        } finally {
            unlink($logFile);
            unlink($bracketedApplicationDir);
        }
    }

    /**
     * Writes a plugin folder holding one empty bundle class and loads that class.
     */
    private function writePluginBundle(string $pluginDir, string $bundleName, ?string $pluginNamespace = null): void
    {
        mkdir($pluginDir, 0777, true);
        file_put_contents(
            $pluginDir.'/'.$bundleName.'.php',
            sprintf("<?php\n\nnamespace MauticPlugin\\%s;\n\nfinal class %s extends \\Symfony\\Component\\HttpKernel\\Bundle\\Bundle\n{\n}\n", $pluginNamespace ?? $bundleName, $bundleName)
        );
        require_once $pluginDir.'/'.$bundleName.'.php';
    }
}
