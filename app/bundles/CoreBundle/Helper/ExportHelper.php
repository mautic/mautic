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

    public function exportDataIntoFile(IteratorExportDataModel $data, string $type, string $fileName): string
    {
        if (!$data->valid()) {
            throw new \Exception('No or invalid data given');
        }

        if (self::EXPORT_TYPE_CSV === $type) {
            return $this->exportAsCsvIntoFile($data, $fileName);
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
     * @throws SignalCaughtException
     */
    private function exportAsCsvIntoFile(IteratorExportDataModel $data, string $fileName): string
    {
        $filePath  = $this->getValidContactExportFileName($fileName);
        $handler   = @fopen($filePath, 'ab+');
        $headerSet = false;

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

    private function getValidContactExportFileName(string $fileName): string
    {
        $contactExportDir = $this->coreParametersHelper->get('contact_export_dir');
        $this->filePathResolver->createDirectory($contactExportDir);
        $filePath     = $contactExportDir.'/'.$fileName;
        $fileName     = pathinfo($filePath, PATHINFO_FILENAME);
        $extension    = pathinfo($filePath, PATHINFO_EXTENSION);
        $originalName = $fileName;
        $i            = 1;

        while (file_exists($filePath)) {
            $fileName = $originalName.'_'.$i;
            $filePath = $contactExportDir.'/'.$fileName.'.'.$extension;
            ++$i;
        }

        return $filePath;
    }

    /**
     * @return array<string, string>
     *
     * @deprecated since Mautic 8.0, will be removed in 9.0. Use LeadModel::getExportRows() instead.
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
     * @param string                    $path      Directory for entity_data.zip. If empty, a uniquely named file is created in the
     *                                             system temporary directory, and the caller has to delete it.
     *
     * @throws \RuntimeException when the ZIP file cannot be created
     */
    public function writeToZipFile(string $jsonOutput, array $assetList, string $path): string
    {
        if ('' === $path) {
            // Use a unique name, so that exports running at the same time do not overwrite or delete each other's files.
            $zipFilePath = sprintf('%s/entity_data_%s.zip', sys_get_temp_dir(), bin2hex(random_bytes(16)));
        } else {
            $zipFilePath = sprintf('%s/entity_data.zip', $path);
        }

        if (file_exists($zipFilePath)) {
            unlink($zipFilePath);
        }

        $jsonFilePath = false;
        $isSaved      = false;
        $zip          = new \ZipArchive();

        try {
            // Other users of the server must not be able to read exports in the system temporary directory.
            // The ZIP file is created first, because ZipArchive keeps the permissions of an existing file.
            $isInTemporaryDirectory = '' === $path || rtrim($path, '/') === rtrim(sys_get_temp_dir(), '/');
            if ($isInTemporaryDirectory && (!@touch($zipFilePath) || !@chmod($zipFilePath, 0600))) {
                throw new \RuntimeException(sprintf('Could not create "%s".', $zipFilePath));
            }

            // Add the JSON from a file, because addFromString() would keep a second copy of it in memory.
            // Only the owner can read files created by tempnam(). It is next to the ZIP file, because PHP may not
            // be allowed to write to the system temporary directory.
            $jsonFilePath = @tempnam(dirname($zipFilePath), 'entity_data_');
            if (false === $jsonFilePath || strlen($jsonOutput) !== @file_put_contents($jsonFilePath, $jsonOutput)) {
                throw new \RuntimeException(sprintf('Could not write the export data for "%s" to a temporary file.', $zipFilePath));
            }

            if (true !== $zip->open($zipFilePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
                throw new \RuntimeException(sprintf('Could not create "%s".', $zipFilePath));
            }

            if (!@$zip->addFile($jsonFilePath, 'entity_data.json')) {
                throw new \RuntimeException(sprintf('Could not add the export data to "%s".', $zipFilePath));
            }

            foreach ($assetList as $assetPath) {
                if (file_exists($assetPath)) {
                    if (!@$zip->addFile($assetPath, 'assets/'.basename($assetPath))) {
                        throw new \RuntimeException(sprintf('Could not add the asset "%s" to "%s".', $assetPath, $zipFilePath));
                    }
                } else {
                    // Surface the gap instead of silently shipping an archive without the
                    // file — a missing asset here means the export/share ZIP is incomplete.
                    $this->logger?->warning('Export asset file not found; skipping it in the ZIP archive.', [
                        'assetPath' => $assetPath,
                        'zipFilePath' => $zipFilePath,
                    ]);
                }
            }

            if (!@$zip->close()) {
                throw new \RuntimeException(sprintf('Could not save "%s".', $zipFilePath));
            }

            $isSaved = true;
        } catch (\ErrorException $exception) {
            // In dev mode Mautic turns PHP warnings into exceptions, even with @.
            throw new \RuntimeException(sprintf('Could not save "%s": %s', $zipFilePath, $exception->getMessage()), 0, $exception);
        } finally {
            if (false !== $jsonFilePath && file_exists($jsonFilePath)) {
                unlink($jsonFilePath);
            }

            if (!$isSaved) {
                // Otherwise PHP would still try to save the incomplete ZIP when it destroys the object.
                if ($zip->numFiles > 0) {
                    $zip->unchangeAll();
                }

                if (file_exists($zipFilePath)) {
                    unlink($zipFilePath);
                }
            }
        }

        return $zipFilePath;
    }
}
