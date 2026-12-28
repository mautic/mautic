<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper\Language;

use Mautic\CoreBundle\Helper\Language\Installer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class InstallerTest extends TestCase
{
    private string $translationsDirectory;

    protected function setUp(): void
    {
        // Other tests use the resource directory at the same time, so extract the files to a separate one.
        $this->translationsDirectory = sys_get_temp_dir().'/language_installer_test_'.bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->translationsDirectory);
    }

    public function testInstaller(): void
    {
        $translationsDirectory = $this->translationsDirectory;

        $installer = new Installer($translationsDirectory.'/translations');

        $zipper  = new \ZipArchive();
        $zipper->open(__DIR__.'/../resource/language/es.zip');
        $zipper->extractTo($translationsDirectory.'/tmp');

        $this->assertFileExists($translationsDirectory.'/tmp/es');

        $installer->install($translationsDirectory.'/tmp', 'es');

        // did the installer create the language folder?
        $languagePath = $translationsDirectory.'/translations/es';
        $this->assertFileExists($languagePath);

        // did it copy the config?
        $this->assertFileExists($languagePath.'/config.json');

        // did it ignore the php config?
        $this->assertFileDoesNotExist($languagePath.'/config.php');

        // did it ignore the extra files?
        $this->assertFileDoesNotExist($languagePath.'/random.txt');
        $this->assertFileDoesNotExist($languagePath.'/RandomFolder');

        // did it create the bundles?
        $this->assertFileExists($languagePath.'/CoreBundle');
        $this->assertFileExists($languagePath.'/CampaignBundle');

        // did it copy the INI files?
        $this->assertFileExists($languagePath.'/CoreBundle/messages.ini');
        $this->assertFileExists($languagePath.'/CoreBundle/flashes.ini');
        $this->assertFileExists($languagePath.'/CampaignBundle/messages.ini');
        $this->assertFileExists($languagePath.'/CampaignBundle/flashes.ini');

        // did it ignore the bundle's extra files?
        $this->assertFileDoesNotExist($languagePath.'/CoreBundle/random.txt');

        // did the installer cleanup appropriately
        $this->assertFileExists($translationsDirectory.'/tmp/es');
        $installer->cleanup();
        $this->assertFileDoesNotExist($translationsDirectory.'/tmp/es');
    }
}
