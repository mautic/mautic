<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\ExportHelper;
use Mautic\CoreBundle\Helper\FilePathResolver;
use Mautic\CoreBundle\Model\IteratorExportDataModel;
use Mautic\CoreBundle\ProcessSignal\ProcessSignalService;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\StageBundle\Entity\Stage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AllowMockObjectsWithoutExpectations]
final class ExportHelperTest extends TestCase
{
    private MockObject&TranslatorInterface $translatorInterfaceMock;

    private MockObject&CoreParametersHelper $coreParametersHelperMock;

    private ExportHelper $exportHelper;

    /**
     * @var array<array<string, int|string>>
     */
    private array $dummyData = [
        [
            'id'        => 1,
            'firstname' => 'Mautibot',
            'lastname'  => 'Mautic',
            'email'     => 'mautibot@mautic.org',
        ],
        [
            'id'        => 2,
            'firstname' => 'Demo',
            'lastname'  => 'Mautic',
            'email'     => 'demo@mautic.org',
        ],
    ];

    /**
     * @var array<string>
     */
    private array $filePaths = [];

    private MockObject&FilePathResolver $filePathResolver;

    protected function setUp(): void
    {
        $this->translatorInterfaceMock  = $this->createMock(TranslatorInterface::class);
        $this->coreParametersHelperMock = $this->createMock(CoreParametersHelper::class);
        $this->filePathResolver         = $this->createMock(FilePathResolver::class);

        $this->exportHelper             = new ExportHelper(
            $this->translatorInterfaceMock,
            $this->coreParametersHelperMock,
            $this->filePathResolver,
            $this->createStub(ProcessSignalService::class),
            $this->createStub(EventDispatcherInterface::class),
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->filePaths as $filePath) {
            if (file_exists($filePath)) {
                unlink($filePath);
            }
        }
        parent::tearDown();
    }

    public function testDownloadAsZip(): void
    {
        $tempDir     = sys_get_temp_dir();
        $zipFilePath = $tempDir.'/test-download.zip';
        $zip         = new \ZipArchive();
        $zip->open($zipFilePath, \ZipArchive::CREATE);
        $zip->addFromString('test.txt', 'This is test content');
        $zip->close();

        $this->filePaths[] = $zipFilePath;

        $response = $this->exportHelper->downloadAsZip($zipFilePath, 'exported.zip');

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('application/zip', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename="exported.zip"', $response->headers->get('Content-Disposition'));
    }

    public function testWriteToZipFileIncludesAssets(): void
    {
        $tempDir = sys_get_temp_dir();

        // Create temporary asset files
        $assetFilePath1 = tempnam($tempDir, 'asset_test1');
        file_put_contents($assetFilePath1, 'Asset content 1');

        $assetFilePath2 = tempnam($tempDir, 'asset_test2');
        file_put_contents($assetFilePath2, 'Asset content 2');

        $assetList  = [$assetFilePath1, $assetFilePath2];
        $jsonOutput = json_encode(['key' => 'value']);

        // Call the method
        $zipFilePath = $this->exportHelper->writeToZipFile($jsonOutput, $assetList, '');

        // Open the ZIP file and verify contents
        $zip = new \ZipArchive();
        $zip->open($zipFilePath);

        $this->assertNotFalse($zip->locateName('entity_data.json'));
        $this->assertNotFalse($zip->locateName('assets/'.basename($assetFilePath1)));
        $this->assertNotFalse($zip->locateName('assets/'.basename($assetFilePath2)));

        $zip->close();

        // Clean up
        unlink($assetFilePath1);
        unlink($assetFilePath2);
        unlink($zipFilePath);
    }

    public function testWriteToZipFileUsesSeparateFileForEachExport(): void
    {
        $firstZipFilePath  = $this->exportHelper->writeToZipFile('{"export":"first"}', [], '');
        $this->filePaths[] = $firstZipFilePath;
        $secondZipFilePath = $this->exportHelper->writeToZipFile('{"export":"second"}', [], '');
        $this->filePaths[] = $secondZipFilePath;

        $this->assertNotSame($firstZipFilePath, $secondZipFilePath);
        $this->assertSame('{"export":"first"}', file_get_contents('zip://'.$firstZipFilePath.'#entity_data.json'));
        $this->assertSame('{"export":"second"}', file_get_contents('zip://'.$secondZipFilePath.'#entity_data.json'));
    }

    public function testWriteToZipFileIsOnlyReadableByOwnerInTemporaryDirectory(): void
    {
        $previousUmask = umask(0022);

        try {
            $zipFilePath       = $this->exportHelper->writeToZipFile('{}', [], '');
            $this->filePaths[] = $zipFilePath;

            $this->assertSame(0600, fileperms($zipFilePath) & 0777);
            $this->assertSame(0022, umask());
        } finally {
            umask($previousUmask);
        }
    }

    public function testWriteToZipFileFailsIfDirectoryDoesNotExist(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Could not save');

        $this->exportHelper->writeToZipFile('{}', [], sys_get_temp_dir().'/missing_'.bin2hex(random_bytes(8)));
    }

    #[DataProvider('unusableAssetProvider')]
    public function testWriteToZipFileFailsWithoutLeavingFilesBehind(string $assetPath, string $expectedMessage, bool $warningsAsExceptions): void
    {
        $customDir  = sys_get_temp_dir().'/export_test_'.bin2hex(random_bytes(8));
        $jsonOutput = json_encode(['id' => bin2hex(random_bytes(16))]);
        mkdir($customDir);

        if ($warningsAsExceptions) {
            // Mautic does this in dev mode, also for warnings suppressed with @.
            set_error_handler(static fn (int $level, string $message, string $file, int $line): bool => throw new \ErrorException($message, 0, $level, $file, $line));
        }

        $message = null;
        try {
            $this->exportHelper->writeToZipFile($jsonOutput, [$assetPath], $customDir);
        } catch (\RuntimeException $exception) {
            $message = $exception->getMessage();
        } finally {
            if ($warningsAsExceptions) {
                restore_error_handler();
            }
        }

        $remainingFiles     = glob($customDir.'/*');
        $remainingJsonFiles = array_filter(
            glob(sys_get_temp_dir().'/entity_data_*'),
            static fn (string $file): bool => @file_get_contents($file) === $jsonOutput
        );
        new Filesystem()->remove($customDir);

        $this->assertStringContainsString($expectedMessage, (string) $message);
        $this->assertSame([], $remainingFiles);
        $this->assertSame([], $remainingJsonFiles);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function unusableAssetProvider(): iterable
    {
        // A directory can be added, but then saving the ZIP fails.
        yield 'ZIP cannot be saved' => [__DIR__, 'Could not save', false];
        yield 'ZIP cannot be saved in dev mode' => [__DIR__, 'Could not save', true];

        // file_exists() supports the file:// prefix, but ZipArchive::addFile() does not.
        yield 'asset cannot be added' => ['file://'.__FILE__, 'Could not add the asset', false];
        yield 'asset cannot be added in dev mode' => ['file://'.__FILE__, 'Could not save', true];
    }

    public function testWriteToZipFileIncludesAssetsWithCustomPath(): void
    {
        $filesystem = new Filesystem();
        $tempDir    = sys_get_temp_dir();
        $customDir  = $tempDir.'/export_test_'.uniqid();
        $filesystem->mkdir($customDir);

        // Create temporary asset files
        $assetFilePath1 = tempnam($tempDir, 'asset_test1');
        file_put_contents($assetFilePath1, 'Asset content 1');

        $assetFilePath2 = tempnam($tempDir, 'asset_test2');
        file_put_contents($assetFilePath2, 'Asset content 2');

        $assetList  = [$assetFilePath1, $assetFilePath2];
        $jsonOutput = json_encode(['key' => 'value']);

        // Call the method with custom path
        $zipFilePath = $this->exportHelper->writeToZipFile($jsonOutput, $assetList, $customDir);

        $this->assertFileExists($zipFilePath);
        $this->assertStringStartsWith($customDir, $zipFilePath);

        // Open the ZIP file and verify contents
        $zip = new \ZipArchive();
        $zip->open($zipFilePath);

        $this->assertNotFalse($zip->locateName('entity_data.json'));
        $this->assertNotFalse($zip->locateName('assets/'.basename($assetFilePath1)));
        $this->assertNotFalse($zip->locateName('assets/'.basename($assetFilePath2)));

        $zip->close();
        $this->assertSame([$zipFilePath], glob($customDir.'/*'), 'Only the ZIP file should be created.');

        // Clean up using Symfony Filesystem
        $filesystem->remove([$assetFilePath1, $assetFilePath2, $zipFilePath, $customDir]);
    }

    /**
     * Test if exportDataAs() correctly generates a CSV file when we input some array data.
     */
    public function testCsvExport(): void
    {
        $stream = $this->exportHelper->exportDataAs($this->dummyData, ExportHelper::EXPORT_TYPE_CSV, 'demo-file.csv');

        $this->assertSame(Response::HTTP_OK, $stream->getStatusCode(), (string) $stream->getContent());
        $this->assertFalse($stream->isEmpty());

        ob_start();
        $stream->sendContent();
        $content = ob_get_contents();
        ob_end_clean();

        $lines = explode(PHP_EOL, $this->removeBomUtf8($content));

        $this->assertSame('"id","firstname","lastname","email"', $lines[0]);
        $this->assertSame('"1","Mautibot","Mautic","mautibot@mautic.org"', $lines[1]);
        $this->assertSame('"2","Demo","Mautic","demo@mautic.org"', $lines[2]);
    }

    /**
     * Test if exportDataAs() correctly generates an Excel file when we input some array data.
     */
    public function testExcelExport(): void
    {
        $stream = $this->exportHelper->exportDataAs($this->dummyData, ExportHelper::EXPORT_TYPE_EXCEL, 'demo-file.xlsx');

        $this->assertSame(Response::HTTP_OK, $stream->getStatusCode(), (string) $stream->getContent());
        $this->assertFalse($stream->isEmpty());

        ob_start();
        $stream->sendContent();
        $content = ob_get_contents();
        ob_end_clean();

        // We need to write to a temp file as PhpSpreadsheet can only read from files
        file_put_contents('./demo-file.xlsx', $content);
        $spreadsheet = IOFactory::load('./demo-file.xlsx');
        unlink('./demo-file.xlsx');

        $this->assertSame(1, $spreadsheet->getActiveSheet()->getCell('A2')->getValue());
        $this->assertSame('Mautibot', $spreadsheet->getActiveSheet()->getCell('B2')->getValue());
        $this->assertSame(2, $spreadsheet->getActiveSheet()->getCell('A3')->getValue());
        $this->assertSame('Demo', $spreadsheet->getActiveSheet()->getCell('B3')->getValue());
    }

    public function testParseLeadResults(): void
    {
        $leadFieldsData = [
            'id'        => 43,
            'email'     => 'tomasz.amg@example.com',
            'firstname' => 'Tomasz',
            'lastname'  => 'Amg',
        ];

        $lead = new Lead();
        $lead->setFields($leadFieldsData);

        $stage = new Stage();
        $stage->setName('Stage 3');
        $lead->setStage($stage);

        $result   = $this->exportHelper->parseLeadToExport($lead);
        $expected = $leadFieldsData + ['stage' => 'Stage 3'];
        $this->assertSame($expected, $result);
    }

    public function testSupportedExportTypes(): void
    {
        $fileTypes = [
            ExportHelper::EXPORT_TYPE_CSV,
            ExportHelper::EXPORT_TYPE_EXCEL,
        ];
        $this->assertSame($fileTypes, $this->exportHelper->getSupportedExportTypes());
    }

    public function testExportDataAsInvalidData(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessageIsOrContains('No or invalid data given');
        $this->exportHelper->exportDataAs([], ExportHelper::EXPORT_TYPE_EXCEL, 'demo.xlsx');
    }

    public function testExportDataAsInvalidFileType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->translatorInterfaceMock->expects($this->once())->method('trans')
            ->with(
                'mautic.error.invalid.specific.export.type',
                [
                    '%type%'          => 'xls',
                    '%expected_type%' => ExportHelper::EXPORT_TYPE_EXCEL,
                ]
            )->willReturn(
                'Invalid export type "xls". Must be of "'.
                ExportHelper::EXPORT_TYPE_EXCEL.'".'
            );
        $this->exportHelper->exportDataAs($this->dummyData, 'xls', 'demo.xls');
    }

    public function testExportDataAsExcel(): void
    {
        $stream = $this->exportHelper->exportDataAs($this->dummyData, ExportHelper::EXPORT_TYPE_EXCEL, 'demo.xlsx');
        $this->assertSame(Response::HTTP_OK, $stream->getStatusCode(), (string) $stream->getContent());
        $this->assertFalse($stream->isEmpty());

        ob_start();
        $stream->sendContent();
        $content = ob_get_clean();

        // We need to write to a temp file as PhpSpreadsheet can only read from files
        file_put_contents('demo.xlsx', $content);
        $spreadsheet       = IOFactory::load('demo.xlsx');
        $this->filePaths[] = 'demo.xlsx';

        $this->assertSame(1, $spreadsheet->getActiveSheet()->getCell('A2')->getValue());
        $this->assertSame('Mautibot', $spreadsheet->getActiveSheet()->getCell('B2')->getValue());
        $this->assertSame(2, $spreadsheet->getActiveSheet()->getCell('A3')->getValue());
        $this->assertSame('Demo', $spreadsheet->getActiveSheet()->getCell('B3')->getValue());
    }

    public function testExportDataIntoFileInvalidData(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessageIsOrContains('No or invalid data given');
        $iteratorExportDataModelMock = $this->iteratorDataMock();
        $this->exportHelper->exportDataIntoFile(
            $iteratorExportDataModelMock,
            ExportHelper::EXPORT_TYPE_CSV,
            'demo.csv'
        );
    }

    public function testExportDataIntoFileInvalidFileType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->translatorInterfaceMock->expects($this->once())->method('trans')->with(
            'mautic.error.invalid.specific.export.type',
            [
                '%type%'          => ExportHelper::EXPORT_TYPE_EXCEL,
                '%expected_type%' => ExportHelper::EXPORT_TYPE_CSV,
            ]
        )->willReturn(
            'Invalid export type "'.ExportHelper::EXPORT_TYPE_EXCEL.'". Must be of "'.ExportHelper::EXPORT_TYPE_CSV.'".'
        );
        $iteratorExportDataModelMock = $this->iteratorDataMock($this->dummyData);
        $this->exportHelper->exportDataIntoFile(
            $iteratorExportDataModelMock,
            ExportHelper::EXPORT_TYPE_EXCEL,
            'demo.xlsx'
        );
    }

    public function testExportDataIntoFileCsvWithExistingFileNameWithZip(): void
    {
        $this->coreParametersHelperMock->expects($this->exactly(2))->method('get')->with('contact_export_dir')->willReturn('/tmp');

        $this->filePathResolver->expects($this->exactly(2))->method('createDirectory')->with('/tmp');

        $iteratorExportDataModelMock1 = $this->iteratorDataMock($this->dummyData);
        $this->filePaths[]            = $filePath = $this->exportHelper->exportDataIntoFile(
            $iteratorExportDataModelMock1,
            ExportHelper::EXPORT_TYPE_CSV,
            'demo.csv'
        );
        $this->assertFileExists($filePath);
        $spreadsheet = IOFactory::load('/tmp/demo.csv');
        $this->assertSame(1, $spreadsheet->getActiveSheet()->getCell('A2')->getValue());
        $this->assertSame('Mautibot', $spreadsheet->getActiveSheet()->getCell('B2')->getValue());
        $this->assertSame(2, $spreadsheet->getActiveSheet()->getCell('A3')->getValue());
        $this->assertSame('Demo', $spreadsheet->getActiveSheet()->getCell('B3')->getValue());

        $iteratorExportDataModelMock2 = $this->iteratorDataMock($this->dummyData);
        $this->filePaths[]            = $filePath2 = $this->exportHelper->exportDataIntoFile(
            $iteratorExportDataModelMock2,
            ExportHelper::EXPORT_TYPE_CSV,
            'demo.csv' // give same file name
        );
        $this->assertSame('/tmp/demo_1.csv', $filePath2);
        $this->assertFileExists($filePath2);
        $spreadsheet = IOFactory::load('/tmp/demo_1.csv');
        $this->assertSame(1, $spreadsheet->getActiveSheet()->getCell('A2')->getValue());
        $this->assertSame('Mautibot', $spreadsheet->getActiveSheet()->getCell('B2')->getValue());
        $this->assertSame(2, $spreadsheet->getActiveSheet()->getCell('A3')->getValue());
        $this->assertSame('Demo', $spreadsheet->getActiveSheet()->getCell('B3')->getValue());

        $this->filePaths[] = $zipFilePath = $this->exportHelper->zipFile($filePath, 'contacts_export.csv');
        $this->assertFileExists($zipFilePath);
    }

    /**
     * Needed to remove the BOM that we add in our CSV exports (for UTF-8 parsing in Excel).
     */
    private function removeBomUtf8(string $s): string
    {
        if (substr($s, 0, 3) === chr(hexdec('EF')).chr(hexdec('BB')).chr(hexdec('BF'))) {
            return substr($s, 3);
        }

        return $s;
    }

    /**
     * @param array<mixed> $data
     */
    private function iteratorDataMock(array $data = []): IteratorExportDataModel
    {
        $iteratorExportDataModelMock = $this->createMock(IteratorExportDataModel::class);
        $iteratorData                = new \stdClass();
        $iteratorData->array         = $data;
        $iteratorData->position      = 0;

        $iteratorExportDataModelMock->method('rewind')
            ->willReturnCallback(
                function () use ($iteratorData): void {
                    $iteratorData->position = 0;
                }
            );

        $iteratorExportDataModelMock->method('current')
            ->willReturnCallback(
                fn (): mixed => $iteratorData->array[$iteratorData->position]
            );

        $iteratorExportDataModelMock->method('key')
            ->willReturnCallback(
                fn (): int => $iteratorData->position
            );

        $iteratorExportDataModelMock->method('next')
            ->willReturnCallback(
                function () use ($iteratorData): void {
                    ++$iteratorData->position;
                }
            );

        $iteratorExportDataModelMock->method('valid')
            ->willReturnCallback(
                fn (): bool => isset($iteratorData->array[$iteratorData->position])
            );

        return $iteratorExportDataModelMock;
    }
}
