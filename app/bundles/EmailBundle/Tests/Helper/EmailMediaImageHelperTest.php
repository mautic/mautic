<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\ImportHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\EmailBundle\Helper\EmailMediaImageHelper;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class EmailMediaImageHelperTest extends TestCase
{
    private Filesystem $filesystem;

    private string $mediaDir;

    private string $imageDir;

    private string $uploadDir;

    /**
     * @var array<string, string>
     */
    private array $importedFilePaths = [];

    private EmailMediaImageHelper $helper;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->mediaDir   = sys_get_temp_dir().'/email_media_helper_test/media';
        $this->imageDir   = $this->mediaDir.'/images';
        $this->uploadDir  = \dirname($this->mediaDir).'/uploads';
        $this->filesystem->mkdir([$this->imageDir.'/sub', $this->uploadDir]);

        $pathsHelper = $this->createMock(PathsHelper::class);
        $pathsHelper->method('getImagePath')->willReturn($this->imageDir);

        $importHelper = $this->createStub(ImportHelper::class);
        $importHelper->method('getImportedFilePath')->willReturnCallback(fn (string $path): ?string => $this->importedFilePaths[$path] ?? null);

        $this->helper = new EmailMediaImageHelper($pathsHelper, $this->coreParametersHelper(), $importHelper);
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove(\dirname($this->mediaDir));
    }

    public function testExtractLocalImageFilesResolvesExistingReferences(): void
    {
        file_put_contents($this->imageDir.'/banner.png', 'png');
        file_put_contents($this->imageDir.'/sub/inline.jpg', 'jpg');

        $content = '<img src="https://example.ddev.site/media/images/banner.png">'
            .'background:url(https://example.ddev.site/media/images/sub/inline.jpg)';

        $this->assertEqualsCanonicalizing([$this->imageDir.'/banner.png', $this->imageDir.'/sub/inline.jpg'], $this->helper->extractLocalImageFiles($content));
    }

    public function testExtractLocalImageFilesIgnoresMissingForeignAndTraversal(): void
    {
        file_put_contents($this->mediaDir.'/secret.png', 'secret');

        $content = '<img src="https://example.ddev.site/media/images/missing.png">'
            .'<img src="https://cdn.example.com/assets/remote.png">'
            .'<img src="/media/images/../secret.png">';

        $this->assertSame([], $this->helper->extractLocalImageFiles($content));
    }

    public function testRestoreInHtmlRelocatesFileAndRewritesUrl(): void
    {
        $this->addImportedFile('banner.png', 'png-bytes');

        $html = '<img src="https://origin.example.com/media/images/promo/banner.png">';

        $result = $this->helper->restoreInHtml($html);

        $this->assertSame('<img src="/media/images/banner.png">', $result);
        $this->assertFileExists($this->imageDir.'/banner.png');
        $this->assertSame('png-bytes', file_get_contents($this->imageDir.'/banner.png'));
    }

    public function testRestoreInContentRewritesNestedReferences(): void
    {
        $this->addImportedFile('hero.png', 'hero-bytes');

        $content = [
            'slots' => [
                'hero' => '<img src="https://origin.example.com/media/images/hero.png">',
            ],
            'meta' => ['title' => 'No image here'],
        ];

        $result = $this->helper->restoreInContent($content);

        $this->assertSame('<img src="/media/images/hero.png">', $result['slots']['hero']);
        $this->assertSame('No image here', $result['meta']['title']);
        $this->assertFileExists($this->imageDir.'/hero.png');
    }

    /**
     * The upload directory holds the files of all assets, also of unpublished ones. An email must not make them public.
     */
    public function testUploadedFileThatIsNotFromTheArchiveIsNotCopied(): void
    {
        file_put_contents($this->uploadDir.'/private.png', 'private');

        $result = $this->helper->restoreInHtml('<img src="https://origin.example.com/media/images/private.png">');

        $this->assertSame('<img src="/media/images/private.png">', $result);
        $this->assertFileDoesNotExist($this->imageDir.'/private.png');
    }

    /**
     * Puts a file into the upload directory, as the import does with a file from the archive.
     */
    private function addImportedFile(string $fileName, string $contents): void
    {
        file_put_contents($this->uploadDir.'/'.$fileName, $contents);
        $this->importedFilePaths[$fileName] = $this->uploadDir.'/'.$fileName;
    }

    private function coreParametersHelper(): CoreParametersHelper&MockObject
    {
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->willReturnCallback(
            fn (string $key, mixed $default = null): mixed => 'image_path' === $key ? 'media/images' : $default,
        );

        return $coreParametersHelper;
    }
}
