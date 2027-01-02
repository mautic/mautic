<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\ExportHelper;
use Mautic\CoreBundle\Helper\FilePathResolver;
use Mautic\CoreBundle\Helper\ImportHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\ProcessSignal\ProcessSignalService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ImportHelperTest extends TestCase
{
    private ExportHelper $exportHelper;

    private ImportHelper $importHelper;

    private string $uploadDir;

    private PathsHelper&MockObject $pathsHelper;

    /**
     * @var array<string>
     */
    private array $paths = [];

    protected function setUp(): void
    {
        $this->exportHelper = new ExportHelper(
            $this->createStub(TranslatorInterface::class),
            $this->createStub(CoreParametersHelper::class),
            $this->createStub(FilePathResolver::class),
            $this->createStub(ProcessSignalService::class),
            $this->createStub(EventDispatcherInterface::class),
        );

        $filesystem = new Filesystem();

        $systemTempDirBase = sys_get_temp_dir().'/import_helper_test';
        $this->paths[]     = $systemTempDirBase;
        $pathsHelper       = $this->createMock(PathsHelper::class);

        $testTempDir = $systemTempDirBase.'/tmp';
        $pathsHelper->method('getTemporaryPath')->willReturn($testTempDir);
        $filesystem->mkdir($testTempDir);

        $this->uploadDir = $systemTempDirBase.'/uploads';
        $filesystem->mkdir($this->uploadDir);

        $this->pathsHelper  = $pathsHelper;
        $this->importHelper = new ImportHelper($pathsHelper, $this->createCoreParametersHelper([
            'txt',
            'ics',
            'svg',
            'svgz',
            'php',
            'php6',
            'htw',
            'htt',
            'exe',
            'dll',
            'sh',
            'bash',
        ]));
    }

    protected function tearDown(): void
    {
        $filesystem = new Filesystem();
        $filesystem->remove($this->paths);

        parent::tearDown();
    }

    /**
     * A ZIP entry named `../escape.php` starts with `../`.
     * normalizePath() silently drops the leading `../` (returns `escape.php`),
     * so the validation check sees no `..` and passes.
     * Extraction then uses the raw filename, writing the file outside var/tmp.
     */
    public function testReadZipFileWithLeadingPathTraversalThrowsRuntimeException(): void
    {
        $zipPath       = sys_get_temp_dir().'/traversal_leading_'.uniqid().'.zip';
        $this->paths[] = $zipPath;

        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('campaign.json', json_encode(['key' => 'value']));
        $zip->addFromString('../escape.php', '<?php system($_GET["cmd"]);');
        $zip->close();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/[Uu]nsafe/');

        $this->importHelper->readZipFile($zipPath);
    }

    /**
     * A ZIP entry `assets/../../escape.php` has two `..` segments. normalizePath() correctly pops `assets` for the first `..`,
     * but then the second `..` finds an empty stack and is silently dropped,
     * turning the path into `escape.php` (no `..` remains, passes validation).
     * The assets copy stage uses the raw filename as the destination, escaping media/files/.
     */
    public function testReadZipFileWithDoublePathTraversalInAssetsThrowsRuntimeException(): void
    {
        $zipPath       = sys_get_temp_dir().'/traversal_assets_'.uniqid().'.zip';
        $this->paths[] = $zipPath;

        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('campaign.json', json_encode(['key' => 'value']));
        $zip->addFromString('assets/../../escape.php', '<?php echo "pwned";');
        $zip->close();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/[Uu]nsafe/');

        $this->importHelper->readZipFile($zipPath);
    }

    public function testReadFromZipWithAssets(): void
    {
        $jsonData = ['key' => 'value'];
        $tempDir  = sys_get_temp_dir();

        // Create temporary asset files.
        $assetFilePath1 = $tempDir.'/asset_test1_'.uniqid().'.txt';
        file_put_contents($assetFilePath1, 'Asset content 1');
        $this->paths[] = $assetFilePath1;

        $assetFilePath2 = $tempDir.'/asset_test2_'.uniqid().'.txt';
        file_put_contents($assetFilePath2, 'Asset content 2');
        $this->paths[] = $assetFilePath2;

        $assetList  = [$assetFilePath1, $assetFilePath2];
        $jsonOutput = json_encode($jsonData, JSON_THROW_ON_ERROR);

        // Call the method to create a zip file.
        $zipFilePath   = $this->exportHelper->writeToZipFile($jsonOutput, $assetList, '');
        $this->paths[] = $zipFilePath;

        $this->assertFileExists($zipFilePath);

        $this->assertSame($jsonData, $this->importHelper->readZipFile($zipFilePath));
    }

    #[DataProvider('dangerousAssetProvider')]
    public function testReadFromZipRejectsDangerousAssets(string $filename): void
    {
        $zipPath       = sys_get_temp_dir().'/dangerous_asset_'.uniqid().'.zip';
        $this->paths[] = $zipPath;

        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('campaign.json', json_encode(['key' => 'value']));
        $zip->addFromString('assets/'.$filename, 'malicious content');
        $zip->close();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsafe asset file detected in ZIP');

        $this->importHelper->readZipFile($zipPath);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dangerousAssetProvider(): iterable
    {
        yield 'Apache control file' => ['.htaccess'];
        yield 'hidden file with allowed extension' => ['.notes.txt'];
        yield 'PHP file allowed by configuration' => ['payload.PHP'];
        yield 'PHP 6 file allowed by configuration' => ['payload.php6'];
        yield 'PHP variant' => ['payload.phtml'];
        yield 'compound PHP extension' => ['payload.php.txt'];
        yield 'PHP configuration file' => ['.user.ini'];
        yield 'IIS control file' => ['web.config'];
        yield 'IIS WebHits file allowed by configuration' => ['payload.htw'];
        yield 'IIS hypertext template allowed by configuration' => ['payload.htt'];
        yield 'executable allowed by configuration' => ['payload.exe'];
        yield 'library allowed by configuration' => ['payload.dll'];
        yield 'shell script allowed by configuration' => ['payload.sh'];
        yield 'Bash script allowed by configuration' => ['payload.bash'];
        yield 'extension not on the allowlist' => ['payload.html'];
        yield 'compound PHP extension with SVG' => ['payload.php.svg'];
        yield 'hidden file with WebP extension' => ['.payload.webp'];
    }

    #[DataProvider('allowedAssetProvider')]
    public function testReadFromZipAllowsConfiguredCustomAssetExtension(string $assetFilename): void
    {
        $jsonData      = ['key' => 'value'];
        $zipPath       = sys_get_temp_dir().'/custom_asset_'.uniqid().'.zip';
        $this->paths[] = $zipPath;

        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('campaign.json', json_encode($jsonData));
        $zip->addFromString('assets/'.$assetFilename, '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $zip->close();

        $this->assertSame($jsonData, $this->importHelper->readZipFile($zipPath));
        $this->assertFileExists($this->uploadDir.'/'.$assetFilename);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedAssetProvider(): iterable
    {
        yield 'custom calendar' => ['calendar.ics'];
        yield 'SVG image' => ['image.svg'];
        yield 'compressed SVG image' => ['image.svgz'];
    }

    #[DataProvider('exportedImageProvider')]
    public function testReadFromZipAllowsExportedImagesMissingFromConfiguredExtensions(string $assetFilename): void
    {
        $importHelper = new ImportHelper($this->pathsHelper, $this->createCoreParametersHelper(['csv', 'pdf', 'txt']));

        $jsonData      = ['key' => 'value'];
        $zipPath       = sys_get_temp_dir().'/exported_image_'.uniqid().'.zip';
        $this->paths[] = $zipPath;

        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('entity_data.json', json_encode($jsonData));
        $zip->addFromString('assets/'.$assetFilename, '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $zip->close();

        $this->assertSame($jsonData, $importHelper->readZipFile($zipPath));
        $this->assertFileExists($this->uploadDir.'/'.$assetFilename);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exportedImageProvider(): iterable
    {
        yield 'email builder WebP image' => ['image.webp'];
        yield 'email builder SVG image' => ['image.svg'];
        yield 'campaign share WebP banner' => ['banner.webp'];
        yield 'campaign share gallery PNG image' => ['gallery/image_1.png'];
        yield 'uppercase JPEG image' => ['photo.JPG'];
    }

    public function testReadFromZipAllowsExplicitAssetDirectory(): void
    {
        $jsonData      = ['key' => 'value'];
        $zipPath       = sys_get_temp_dir().'/asset_directory_'.uniqid().'.zip';
        $this->paths[] = $zipPath;

        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('campaign.json', json_encode($jsonData));
        $zip->addEmptyDir('assets/documents');
        $zip->addFromString('assets/documents/readme.txt', 'Safe asset');
        $zip->close();

        $this->assertSame($jsonData, $this->importHelper->readZipFile($zipPath));
        $this->assertStringEqualsFile($this->uploadDir.'/documents/readme.txt', 'Safe asset');
    }

    /**
     * A real campaign/email export is a single highly-compressible JSON blob that compresses far
     * better than 1:10. It must not be rejected as a zip bomb just because of its compression ratio.
     */
    public function testReadFromZipAllowsHighlyCompressibleJson(): void
    {
        $jsonData   = ['custom_html' => str_repeat('<p>Highly compressible content.</p>', 5000)];
        $jsonOutput = json_encode($jsonData, JSON_THROW_ON_ERROR);

        $zipFilePath   = $this->exportHelper->writeToZipFile($jsonOutput, [], '');
        $this->paths[] = $zipFilePath;

        $this->assertSame($jsonData, $this->importHelper->readZipFile($zipFilePath));
    }

    /**
     * A large campaign export above the ratio-check threshold compresses around 1:15 and must still be read.
     */
    public function testReadFromZipAllowsLargeExport(): void
    {
        $events = [];
        for ($i = 1; $i <= 12000; ++$i) {
            $events[] = ['id' => $i, 'name' => 'Send email '.$i, 'type' => 'email.send', 'properties' => ['email' => $i % 50], 'order' => $i % 7];
        }
        $jsonData   = ['events' => $events];
        $jsonOutput = json_encode($jsonData, JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(1024 * 1024, strlen($jsonOutput));

        $zipFilePath   = $this->exportHelper->writeToZipFile($jsonOutput, [], '');
        $this->paths[] = $zipFilePath;

        $this->assertSame($jsonData, $this->importHelper->readZipFile($zipFilePath));
    }

    /**
     * Only entity_data.json gets the relaxed ratio, so any other file compressing like a large export is rejected.
     */
    public function testReadFromZipRejectsOtherFilesBeyondTheDefaultRatio(): void
    {
        $lines = [];
        for ($i = 1; $i <= 12000; ++$i) {
            $lines[] = json_encode(['id' => $i, 'name' => 'Send email '.$i, 'type' => 'email.send', 'properties' => ['email' => $i % 50], 'order' => $i % 7], JSON_THROW_ON_ERROR);
        }
        $filePath = sys_get_temp_dir().'/large_export_'.uniqid().'.txt';
        file_put_contents($filePath, implode("\n", $lines));
        $this->assertGreaterThan(1024 * 1024, filesize($filePath));
        $this->paths[] = $filePath;

        $jsonOutput    = json_encode(['key' => 'value'], JSON_THROW_ON_ERROR);
        $zipFilePath   = $this->exportHelper->writeToZipFile($jsonOutput, [$filePath], '');
        $this->paths[] = $zipFilePath;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Suspicious compression ratio');

        $this->importHelper->readZipFile($zipFilePath);
    }

    /**
     * An entry whose uncompressed size exceeds the threshold and still compresses beyond the
     * allowed ratio is treated as a zip bomb and rejected.
     */
    public function testReadFromZipRejectsLargeZipBomb(): void
    {
        $tempDir = sys_get_temp_dir();

        // 2MB of a single repeated byte: well above the 1MB ratio-check threshold and compresses
        // far beyond 1:100.
        $bombPath = $tempDir.'/zip_bomb_'.uniqid().'.txt';
        file_put_contents($bombPath, str_repeat('A', 2 * 1024 * 1024));
        $this->paths[] = $bombPath;

        $jsonOutput    = json_encode(['key' => 'value'], JSON_THROW_ON_ERROR);
        $zipFilePath   = $this->exportHelper->writeToZipFile($jsonOutput, [$bombPath], '');
        $this->paths[] = $zipFilePath;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Suspicious compression ratio');

        $this->importHelper->readZipFile($zipFilePath);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function provideUnreadableData(): iterable
    {
        yield 'invalid JSON' => [['entity_data.json' => '{"key": '], 'Invalid JSON'];
        yield 'null' => [['entity_data.json' => 'null'], 'Invalid JSON'];
        yield 'text' => [['entity_data.json' => '"campaign"'], 'Invalid JSON'];
        yield 'no JSON file' => [[], 'JSON file not found'];
    }

    /**
     * @param array<string, string> $dataFiles
     */
    #[DataProvider('provideUnreadableData')]
    public function testFilesInTheUploadDirStayWhenTheDataCannotBeRead(array $dataFiles, string $expectedMessage): void
    {
        file_put_contents($this->uploadDir.'/logo.png', 'used by an asset');
        $zipPath      = $this->createZip($dataFiles + ['assets/logo.png' => 'from the archive']);
        $errorMessage = '';

        try {
            $this->importHelper->readZipFile($zipPath);
        } catch (\RuntimeException $exception) {
            $errorMessage = $exception->getMessage();
        }

        $this->assertStringContainsString($expectedMessage, $errorMessage);
        $this->assertStringEqualsFile($this->uploadDir.'/logo.png', 'used by an asset');
        $this->assertNull($this->importHelper->getImportedFilePath('logo.png'));
    }

    /**
     * The import can still be cancelled after its preview.
     */
    #[TestWith(['/uploads'], 'outside the temporary directory')]
    #[TestWith(['/tmp/assets'], 'inside the temporary directory')]
    public function testOnlyTheImportChangesTheUploadDir(string $uploadDir): void
    {
        $this->uploadDir = dirname($this->pathsHelper->getTemporaryPath()).$uploadDir;
        (new Filesystem())->dumpFile($this->uploadDir.'/logo.png', 'used by an asset');
        $importHelper = new ImportHelper($this->pathsHelper, $this->createCoreParametersHelper([]));
        $zipPath      = $this->createZip([
            'entity_data.json' => '{"key": "value"}',
            'assets/logo.png'  => 'from the archive',
            'assets/new.png'   => 'from the archive',
        ]);

        $this->assertSame(['key' => 'value'], $importHelper->readZipFileWithoutAssets($zipPath));
        $this->assertStringEqualsFile($this->uploadDir.'/logo.png', 'used by an asset');
        $this->assertFileDoesNotExist($this->uploadDir.'/new.png');

        $this->assertSame(['key' => 'value'], $importHelper->readZipFile($zipPath));
        $this->assertStringEqualsFile($this->uploadDir.'/logo.png', 'from the archive');
        $this->assertStringEqualsFile($this->uploadDir.'/new.png', 'from the archive');
    }

    #[TestWith(['readZipFile', '{"key": "value"}'], 'import')]
    #[TestWith(['readZipFile', '{"key": '], 'import of invalid JSON')]
    #[TestWith(['readZipFileWithoutAssets', '{"key": "value"}'], 'preview')]
    #[TestWith(['readZipFileWithoutAssets', '{"key": '], 'preview of invalid JSON')]
    public function testNoExtractedFileIsLeft(string $method, string $entityData): void
    {
        $zipPath = $this->createZip(['entity_data.json' => $entityData, 'assets/logo.png' => 'from the archive']);

        try {
            $this->importHelper->{$method}($zipPath);
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Invalid JSON', $exception->getMessage());
        }

        $this->assertSame([], glob($this->pathsHelper->getTemporaryPath().'/*'));
    }

    /**
     * @return iterable<string, array{string, 1?: string}>
     */
    public static function provideSvgScripts(): iterable
    {
        yield 'event attribute' => ['<g onload="alert(1)"/>'];
        yield 'script element' => ['<script>alert(1)</script>'];
        yield 'link' => ['<a href="javascript:alert(1)"/>'];
        yield 'link with another XLink prefix' => ['<a xmlns:x="http://www.w3.org/1999/xlink" x:href="javascript:alert(1)"/>'];
        yield 'link with a tab in its scheme' => ['<a href="java&#9;script:alert(1)"/>'];
        yield 'link to HTML in a data URL' => ['<a href="data:text/html,&lt;script&gt;alert(1)&lt;/script&gt;"/>'];
        yield 'set of a link' => ['<a><set attributeName="href" to="javascript:alert(1)"/></a>'];
        yield 'animation of a link' => ['<a><animate attributeName="xlink:href" values="javascript:alert(1);#"/></a>'];
        yield 'HTML element' => ['<iframe xmlns="http://www.w3.org/1999/xhtml" srcdoc="alert(1)"/>'];
        yield 'entity' => ['&code;', '<!DOCTYPE svg [<!ENTITY code "&#60;script>alert(1)&#60;/script>">]>'];
    }

    /**
     * The upload directory can be one that the web server serves, so an SVG must be safe before it gets there.
     */
    #[DataProvider('provideSvgScripts')]
    public function testImportedSvgLosesItsScripts(string $script, string $documentType = ''): void
    {
        $importedSvg = $this->importSvg('<rect width="10" height="10"/>'.$script, $documentType);

        $this->assertStringNotContainsString('alert(1)', $importedSvg);
        $this->assertStringContainsString('<rect', $importedSvg);
    }

    public function testImportedSvgKeepsItsLinksAndImages(): void
    {
        $contents = '<a href="https://example.com/?a=1&amp;b=2"/><a href="#shape"/><image href="data:image/png;base64,iVBORw0KGgo="/><animate attributeName="opacity" values="0;1"/><text>Año</text>';

        $this->assertStringContainsString($contents, $this->importSvg($contents));
    }

    public function testImportedSvgIsSavedAsUtf8(): void
    {
        $importedSvg = $this->importSvg("<text>A\xF1o</text>", '<?xml version="1.0" encoding="ISO-8859-1"?>');

        $this->assertStringContainsString('<text>Año</text>', $importedSvg);
    }

    /**
     * Some drawing programs, such as Adobe Illustrator, declare entities in the document type and use them in the drawing.
     */
    public function testImportedSvgHoldsTheTextOfItsEntities(): void
    {
        $importedSvg = $this->importSvg(
            '<g xmlns:x="&namespace;" fill="&color;"><text>&label;</text></g>',
            '<!DOCTYPE svg [<!ENTITY namespace "http://ns.adobe.com/Extensibility/1.0/"><!ENTITY color "#ff0000"><!ENTITY label "Hello">]>',
        );

        $this->assertStringContainsString('<g xmlns:x="http://ns.adobe.com/Extensibility/1.0/" fill="#ff0000"><text>Hello</text></g>', $importedSvg);
    }

    public function testImportedSvgDoesNotGetTheContentsOfAnotherFile(): void
    {
        $privateFile = $this->uploadDir.'/private.txt';
        file_put_contents($privateFile, 'private');

        $importedSvg = $this->importSvg('<text>&file;</text>', '<!DOCTYPE svg [<!ENTITY file SYSTEM "file://'.$privateFile.'">]>');

        $this->assertStringContainsString('<text/>', $importedSvg);
    }

    public function testCompressedSvgLosesItsScriptsAndStaysCompressed(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><text>Hello</text></svg>';

        $this->importHelper->readZipFile($this->createZip([
            'entity_data.json'       => '{"key": "value"}',
            'assets/compressed.svgz' => (string) gzencode($svg),
            'assets/plain.svgz'      => $svg,
        ]));

        $expectedSvg = '<svg xmlns="http://www.w3.org/2000/svg"><text>Hello</text></svg>';
        $this->assertSame($expectedSvg, gzdecode((string) file_get_contents($this->uploadDir.'/compressed.svgz')));
        $this->assertStringEqualsFile($this->uploadDir.'/plain.svgz', $expectedSvg);
    }

    /**
     * Imports an archive with one SVG and returns what the upload directory gets.
     */
    private function importSvg(string $contents, string $prolog = ''): string
    {
        $this->importHelper->readZipFile($this->createZip([
            'entity_data.json' => '{"key": "value"}',
            'assets/logo.SVG'  => $prolog.'<svg xmlns="http://www.w3.org/2000/svg">'.$contents.'</svg>',
        ]));

        return (string) file_get_contents($this->uploadDir.'/logo.SVG');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidSvgs(): iterable
    {
        yield 'not XML' => ['<html><script>alert(1)</script>'];
        yield 'empty' => ['  '];
        yield 'cut compressed file' => [substr((string) gzencode('<svg xmlns="http://www.w3.org/2000/svg"><text>Hello</text></svg>'), 0, 40)];
    }

    #[DataProvider('provideInvalidSvgs')]
    public function testSvgThatIsNotXmlIsNotImported(string $contents): void
    {
        $this->importHelper->readZipFile($this->createZip(['entity_data.json' => '{"key": "value"}', 'assets/broken.svg' => $contents]));

        $this->assertFileDoesNotExist($this->uploadDir.'/broken.svg');
        $this->assertNull($this->importHelper->getImportedFilePath('broken.svg'));
        $this->assertSame(['broken.svg'], $this->importHelper->getSkippedFilePaths());
    }

    /**
     * The limits of the archive count only the compressed size of the image.
     */
    public function testCompressedSvgThatIsTooLargeIsNotImported(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg">'.str_repeat('<text>'.str_repeat('a', 1024 * 1024).'</text>', 10).'</svg>';

        $this->importHelper->readZipFile($this->createZip(['entity_data.json' => '{"key": "value"}', 'assets/large.svgz' => (string) gzencode($svg)]));

        $this->assertFileDoesNotExist($this->uploadDir.'/large.svgz');
        $this->assertNull($this->importHelper->getImportedFilePath('large.svgz'));
        $this->assertSame(['large.svgz'], $this->importHelper->getSkippedFilePaths());
    }

    public function testSkippedFilesAreThoseOfTheLastArchive(): void
    {
        $this->importHelper->readZipFile($this->createZip(['entity_data.json' => '{"key": "value"}', 'assets/first.svg' => 'not XML']));
        $this->importHelper->readZipFile($this->createZip(['entity_data.json' => '{"key": "value"}', 'assets/sub/second.svg' => 'not XML', 'assets/logo.png' => 'logo']));

        $this->assertSame(['sub/second.svg'], $this->importHelper->getSkippedFilePaths());
    }

    public function testImportedFilesAreThoseOfTheLastArchive(): void
    {
        file_put_contents($this->uploadDir.'/private.png', 'used by an asset');

        $this->importHelper->readZipFile($this->createZip(['entity_data.json' => '{"key": "value"}', 'assets/first.png' => 'first']));
        $this->assertSame($this->uploadDir.'/first.png', $this->importHelper->getImportedFilePath('first.png'));
        $this->assertNull($this->importHelper->getImportedFilePath('private.png'));

        $this->importHelper->readZipFile($this->createZip(['entity_data.json' => '{"key": "value"}', 'assets/sub/second.png' => 'second']));
        $this->assertSame($this->uploadDir.'/sub/second.png', $this->importHelper->getImportedFilePath('sub/second.png'));
        $this->assertNull($this->importHelper->getImportedFilePath('first.png'));
    }

    /**
     * Creates an archive and returns its path.
     *
     * @param array<string, string> $contents the content of each file by its path in the archive
     */
    private function createZip(array $contents): string
    {
        $zipPath       = sys_get_temp_dir().'/import_files_'.uniqid().'.zip';
        $this->paths[] = $zipPath;

        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        foreach ($contents as $path => $content) {
            $zip->addFromString($path, $content);
        }
        $zip->close();

        return $zipPath;
    }

    /**
     * Returns settings with the given allowed extensions and an upload directory outside the media directory.
     *
     * @param list<string> $allowedExtensions
     */
    private function createCoreParametersHelper(array $allowedExtensions): CoreParametersHelper
    {
        $coreParametersHelper = $this->createStub(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->willReturnMap([
            ['allowed_extensions', [], $allowedExtensions],
            ['upload_dir', null, $this->uploadDir],
        ]);

        return $coreParametersHelper;
    }
}
