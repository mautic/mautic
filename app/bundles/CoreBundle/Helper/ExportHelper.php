<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Helper;

use Mautic\CoreBundle\Event\JobExtendTimeEvent;
use Mautic\CoreBundle\Exception\FilePathException;
use Mautic\CoreBundle\Model\IteratorExportDataModel;
use Mautic\CoreBundle\ProcessSignal\Exception\SignalCaughtException;
use Mautic\CoreBundle\ProcessSignal\ProcessSignalService;
use Mautic\LeadBundle\Entity\Lead;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Csv;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Provides several functions for export-related tasks,
 * like exporting to CSV or Excel.
 */
final readonly class ExportHelper
{
    public const string EXPORT_TYPE_EXCEL = 'xlsx';

    public const string EXPORT_TYPE_CSV   = 'csv';

    public function __construct(
        private TranslatorInterface $translator,
        private CoreParametersHelper $coreParametersHelper,
        private FilePathResolver $filePathResolver,
        private ProcessSignalService $processSignalService,
        private EventDispatcherInterface $eventDispatcher,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Returns supported export types as an array.
     *
     * @return array<int, string>
     */
    public function getSupportedExportTypes(): array
    {
        return [
            self::EXPORT_TYPE_CSV,
            self::EXPORT_TYPE_EXCEL,
        ];
    }

    /**
     * Exports data as the given export type. You can get available export types with getSupportedExportTypes().
     */
    public function exportDataAs(array|\Iterator $data, string $type, string $filename): StreamedResponse
    {
        if (is_array($data)) {
            $data = new \ArrayIterator($data);
        }

        if (!$data->valid()) {
            throw new \Exception('No or invalid data given');
        }

        if (self::EXPORT_TYPE_EXCEL === $type) {
            return $this->exportAsExcel($data, $filename);
        }

        if (self::EXPORT_TYPE_CSV === $type) {
            return $this->exportAsCsv($data, $filename);
        }

        throw new \InvalidArgumentException($this->translator->trans('mautic.error.invalid.specific.export.type', ['%type%' => $type, '%expected_type%' => self::EXPORT_TYPE_EXCEL]));
    }

    /**
     * @param string[]|null $header    column labels written instead of the first row's keys
     * @param string|null   $directory written to instead of contact_export_dir
     */
    public function exportDataIntoFile(IteratorExportDataModel $data, string $type, string $fileName, ?array $header = null, ?string $directory = null): string
    {
        if (!$data->valid()) {
            throw new \Exception('No or invalid data given');
        }

        if (self::EXPORT_TYPE_CSV === $type) {
            return $this->exportAsCsvIntoFile($data, $fileName, $header, $directory);
        }

        throw new \InvalidArgumentException($this->translator->trans('mautic.error.invalid.specific.export.type', ['%type%' => $type, '%expected_type%' => self::EXPORT_TYPE_CSV]));
    }

    public function zipFile(string $filePath, string $fileName): string
    {
        $zipFilePath = str_replace('.csv', '.zip', $filePath);
        $zipArchive  = new \ZipArchive();

        if (true === $zipArchive->open($zipFilePath, \ZipArchive::OVERWRITE | \ZipArchive::CREATE)) {
            $zipArchive->addFile($filePath, $fileName);
            $zipArchive->close();
            $this->filePathResolver->delete($filePath);

            return $zipFilePath;
        }

        throw new FilePathException("Could not create zip archive at {$zipFilePath}.");
    }

    private function exportAsExcel(\Iterator $data, string $filename): StreamedResponse
    {
        $spreadsheet = $this->getSpreadsheetGeneric($data, $filename);

        $objWriter = IOFactory::createWriter($spreadsheet, 'Xlsx');
        $objWriter->setPreCalculateFormulas(false);

        $response = new StreamedResponse(
            function () use ($objWriter): void {
                $objWriter->save('php://output');
            }
        );

        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$filename.'"');
        $response->headers->set('Expires', '0');
        $response->headers->set('Cache-Control', 'must-revalidate');
        $response->headers->set('Pragma', 'public');

        return $response;
    }

    private function getSpreadsheetGeneric(\Iterator $data, string $filename): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()->setTitle($filename);
        $spreadsheet->createSheet();

        $rowCount = 2;
        foreach ($data as $key => $row) {
            if (0 === $key) {
                // Build the header row from keys in the current row.
                $spreadsheet->getActiveSheet()->fromArray(array_keys($row), null, 'A1');
            }

            $spreadsheet->getActiveSheet()->fromArray($row, null, "A{$rowCount}");

            // Increment row
            ++$rowCount;
        }

        return $spreadsheet;
    }

    private function exportAsCsv(\Iterator $data, string $filename): StreamedResponse
    {
        $spreadsheet = $this->getSpreadsheetGeneric($data, $filename);
        $objWriter   = new Csv($spreadsheet);
        $objWriter->setPreCalculateFormulas(false);
        // For UTF-8 support
        $objWriter->setUseBOM(true);

        $response = new StreamedResponse(
            function () use ($objWriter): void {
                $objWriter->save('php://output');
            }
        );

        $response->headers->set('Content-Type', 'text/csv');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$filename.'"');
        $response->headers->set('Expires', '0');
        $response->headers->set('Cache-Control', 'must-revalidate');
        $response->headers->set('Pragma', 'public');

        return $response;
    }

    /**
     * @param string[]|null $header
     *
     * @throws SignalCaughtException
     */
    private function exportAsCsvIntoFile(IteratorExportDataModel $data, string $fileName, ?array $header, ?string $directory): string
    {
        $filePath  = $this->getValidExportFileName($fileName, $directory ?? $this->coreParametersHelper->get('contact_export_dir'));
        $handler   = @fopen($filePath, 'ab+');
        $headerSet = null !== $header;

        if ($headerSet) {
            CsvHelper::putCsv($handler, $header);
        }

        foreach ($data as $row) {
            if (!$headerSet) {
                CsvHelper::putCsv($handler, array_keys($row));
                $headerSet = true;
            }

            $this->eventDispatcher->dispatch(new JobExtendTimeEvent());
            CsvHelper::putCsv($handler, $row);

            // Check if signal caught here
            $this->processSignalService->throwExceptionIfSignalIsCaught();
        }

        fclose($handler);

        return $filePath;
    }

    private function getValidExportFileName(string $fileName, string $exportDir): string
    {
        $this->filePathResolver->createDirectory($exportDir);
        $filePath     = $exportDir.'/'.$fileName;
        $fileName     = pathinfo($filePath, PATHINFO_FILENAME);
        $extension    = pathinfo($filePath, PATHINFO_EXTENSION);
        $originalName = $fileName;
        $i            = 1;

        while (file_exists($filePath)) {
            $fileName = $originalName.'_'.$i;
            $filePath = $exportDir.'/'.$fileName.'.'.$extension;
            ++$i;
        }

        return $filePath;
    }

    /**
     * @return array<string, string>
     */
    public function parseLeadToExport(Lead $lead): array
    {
        $leadExport = $lead->getProfileFields();

        $stage               = $lead->getStage();
        $leadExport['stage'] = $stage ? $stage->getName() : null;

        return $leadExport;
    }

    public function downloadAsZip(string $filePath, string $fileName): BinaryFileResponse
    {
        return new BinaryFileResponse(
            $filePath,
            Response::HTTP_OK,
            [
                'Content-Type'        => 'application/zip',
                'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
                'Expires'             => 0,
                'Cache-Control'       => 'must-revalidate',
                'Pragma'              => 'public',
            ]
        );
    }

    /**
     * @param array<string|int, string> $assetList
     */
    public function writeToZipFile(string $jsonOutput, array $assetList, string $path): string
    {
        if ('' === $path) {
            $tempDir      = sys_get_temp_dir();
            $jsonFilePath = sprintf('%s/entity_data.json', $tempDir);
            $zipFilePath  = sprintf('%s/entity_data.zip', $tempDir);
        } else {
            $jsonFilePath = sprintf('%s/entity_data.json', $path);
            $zipFilePath  = sprintf('%s/entity_data.zip', $path);
        }

        if (file_exists($jsonFilePath)) {
            unlink($jsonFilePath);
        }

        if (file_exists($zipFilePath)) {
            unlink($zipFilePath);
        }

        file_put_contents($jsonFilePath, $jsonOutput);

        $zip = new \ZipArchive();
        if (true === $zip->open($zipFilePath, \ZipArchive::CREATE)) {
            $zip->addFile($jsonFilePath, 'entity_data.json');
            foreach ($assetList as $assetPath) {
                if (file_exists($assetPath)) {
                    $zip->addFile($assetPath, 'assets/'.basename($assetPath));
                } else {
                    // Surface the gap instead of silently shipping an archive without the
                    // file — a missing asset here means the export/share ZIP is incomplete.
                    $this->logger?->warning('Export asset file not found; skipping it in the ZIP archive.', [
                        'assetPath' => $assetPath,
                        'zipFilePath' => $zipFilePath,
                    ]);
                }
            }

            $zip->close();
            @unlink($jsonFilePath);
        }

        return $zipFilePath;
    }
}
