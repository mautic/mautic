<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Helper;

class ImportHelper
{
    private const BLOCKED_ASSET_EXTENSIONS = [
        'asp',
        'aspx',
        'bash',
        'cgi',
        'dll',
        'exe',
        'htt',
        'htw',
        'inc',
        'jsp',
        'phar',
        'phps',
        'pht',
        'phtml',
        'pl',
        'py',
        'pyc',
        'pyo',
        'rb',
        'sh',
        'shtml',
    ];

    private const BLOCKED_ASSET_FILENAMES = ['web.config'];

    // Builder image types (see FileUploader), allowed even if missing from allowed_extensions.
    private const EXPORTED_IMAGE_EXTENSIONS = ['gif', 'jpg', 'jpeg', 'png', 'webp', 'svg'];

    private const SVG_EXTENSIONS = ['svg', 'svgz'];

    private const MAX_SVG_SIZE = 10 * 1024 * 1024;

    /**
     * @var array<string, string> the full paths of the files from the last archive, by their path in its "assets" folder
     */
    private array $importedFilePaths = [];

    /**
     * @var string[]
     */
    private array $skippedFilePaths = [];

    public function __construct(
        private readonly PathsHelper $pathsHelper,
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
    }

    /**
     * Returns the full path of a file in the upload directory, or null when the last archive did not bring it. The other files there can be private.
     *
     * @param string $path the path in the archive's "assets" folder
     */
    public function getImportedFilePath(string $path): ?string
    {
        return $this->importedFilePaths[$path] ?? null;
    }

    /**
     * Returns the paths in the "assets" folder of the last archive whose SVG image was not copied, because it is not valid or too large.
     *
     * @return string[]
     */
    public function getSkippedFilePaths(): array
    {
        return $this->skippedFilePaths;
    }

    /**
     * Returns the entity data of an archive and copies its assets to the upload directory.
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException If the ZIP file cannot be opened or JSON is invalid
     */
    public function readZipFile(string $filePath): array
    {
        $this->importedFilePaths = [];
        $this->skippedFilePaths  = [];
        $extractionDir           = $this->createExtractionDir();

        try {
            [$entityData, $assetPaths] = $this->extractZipFile($filePath, $extractionDir, true);
            $this->copyAssetsToUploadDir($extractionDir.'/assets/', $assetPaths);
        } finally {
            (new Filesystem())->remove($extractionDir);
        }

        return $entityData;
    }

    /**
     * Returns the entity data of an archive for a preview, so nothing in the upload directory changes. Only the JSON file is extracted.
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException If the ZIP file cannot be opened or JSON is invalid
     */
    public function readZipFileWithoutAssets(string $filePath): array
    {
        $extractionDir = $this->createExtractionDir();

        try {
            return $this->extractZipFile($filePath, $extractionDir, false)[0];
        } finally {
            (new Filesystem())->remove($extractionDir);
        }
    }

    /**
     * Creates an empty directory for the files of one archive, so they never replace other files, even when the upload directory is inside the temporary directory.
     *
     * The temporary directory is the one of Mautic, because other processes can read the one of the system.
     *
     * @throws \RuntimeException If the directory cannot be created
     */
    private function createExtractionDir(): string
    {
        $extractionDir = $this->pathsHelper->getTemporaryPath().'/import_'.bin2hex(random_bytes(16));
        (new Filesystem())->mkdir($extractionDir, 0700);

        return $extractionDir;
    }

    /**
     * Checks an archive, extracts all its files or only the JSON file, and returns its entity data and the paths in its "assets" folder.
     *
     * @return array{array<string, mixed>, string[]}
     *
     * @throws \RuntimeException If the ZIP file cannot be opened or JSON is invalid
     */
    private function extractZipFile(string $filePath, string $extractionDir, bool $hasToExtractAssets): array
    {
        $zip = new \ZipArchive();

        /** @var string[] $allowedAssetExtensions */
        $allowedAssetExtensions = array_merge(
            array_map(strtolower(...), (array) $this->coreParametersHelper->get('allowed_extensions', [])),
            self::EXPORTED_IMAGE_EXTENSIONS,
        );

        // Zip Bomb protection constants
        $maxFiles     = 1000;  // Maximum number of files
        $maxSize      = 100 * 1024 * 1024;  // 100MB total uncompressed size
        $maxRatio     = 10;    // Maximum compression ratio (1:10)
        $maxJsonRatio = 100;   // Maximum compression ratio for entity_data.json (1:100)
        $readLength   = 1024;  // Read buffer size

        // The ratio check only makes sense for sizable entries: legitimate text payloads such as
        // the exported entity_data.json compress far better than 1:10, so enforcing the ratio on
        // small files yields false positives. A real zip bomb still trips the absolute $maxSize
        // and per-file streaming caps below, so we skip the ratio check under this threshold.
        $minRatioCheckSize = 1024 * 1024; // 1MB

        // A large entity_data.json compresses around 1:20, so only that file gets the relaxed ratio
        $maxRatioFor = static fn (string $filename): int => 'entity_data.json' === $filename ? $maxJsonRatio : $maxRatio;

        if (true !== $zip->open($filePath)) {
            throw new \RuntimeException(sprintf('Unable to open ZIP file: %s', $filePath));
        }

        $fileCount   = 0;
        $totalSize   = 0;
        // Store file information before closing the ZIP
        $fileList = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $filename = $zip->getNameIndex($i);
            if (!empty($filename)) {
                $fileList[] = $filename;
            }
        }

        // Validate all files before extraction
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $filename = $zip->getNameIndex($i);
            $stat     = $zip->statIndex($i);

            // Skip empty filenames
            if (empty($filename)) {
                continue;
            }

            // Check file count limit
            if (!str_ends_with($filename, '/')) {
                ++$fileCount;
                if ($fileCount > $maxFiles) {
                    $zip->close();
                    throw new \RuntimeException('ZIP file contains too many files.');
                }
            }

            // Check path traversal
            $normalizedFilename = $this->normalizePath($filename);
            if (str_contains($normalizedFilename, '..') || str_starts_with($normalizedFilename, '/')) {
                $zip->close();
                throw new \RuntimeException('Unsafe file path detected in ZIP: '.$filename);
            }

            if (str_starts_with($normalizedFilename, 'assets/') && !str_ends_with($filename, '/')) {
                $this->assertSafeAsset($normalizedFilename, $allowedAssetExtensions, $zip);
            }

            // Check compression ratio for potential zip bomb
            if (isset($stat['size'], $stat['comp_size']) && $stat['comp_size'] > 0 && $stat['size'] > $minRatioCheckSize) {
                $ratio = $stat['size'] / $stat['comp_size'];
                if ($ratio > $maxRatioFor($normalizedFilename)) {
                    $zip->close();
                    throw new \RuntimeException('Suspicious compression ratio detected in ZIP file.');
                }
            }
        }

        $assetPaths   = [];
        $jsonFilename = null;
        foreach ($fileList as $filename) {
            $normalizedFilename = $this->normalizePath($filename);

            if (str_starts_with($normalizedFilename, 'assets/')) {
                $assetPaths[] = substr($normalizedFilename, strlen('assets/'));
            } elseif ('json' === pathinfo($normalizedFilename, PATHINFO_EXTENSION) && 'composer.json' !== basename($normalizedFilename)) {
                // composer.json carries package metadata in marketplace resource ZIPs,
                // never entity data — picking it here would corrupt the import.
                $jsonFilename = $filename;
            }
        }

        // Extract files using streaming to prevent zip bomb
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $filename = $zip->getNameIndex($i);
            $stat     = $zip->statIndex($i);

            if (empty($filename) || (!$hasToExtractAssets && $filename !== $jsonFilename)) {
                continue;
            }

            $normalizedFilename = $this->normalizePath($filename);
            $sourcePath         = $extractionDir.'/'.$normalizedFilename;

            if (!str_ends_with($filename, '/')) {
                // Create directory if needed
                $dirPath = dirname($sourcePath);
                if (!is_dir($dirPath) && !mkdir($dirPath, 0755, true) && !is_dir($dirPath)) {
                    $zip->close();
                    throw new \RuntimeException(sprintf('Failed to create directory: %s', $dirPath));
                }

                // Stream extract file to prevent zip bomb
                $fp = $zip->getStream($filename);
                if (!$fp) {
                    $zip->close();
                    throw new \RuntimeException('Failed to open file stream from ZIP.');
                }

                $currentSize = 0;
                $fileHandle  = fopen($sourcePath, 'wb');
                if (!$fileHandle) {
                    fclose($fp);
                    $zip->close();
                    throw new \RuntimeException('Failed to create file: '.$sourcePath);
                }

                while (!feof($fp)) {
                    $data = fread($fp, $readLength);
                    if (false === $data) {
                        break;
                    }

                    $currentSize += strlen($data);
                    $totalSize += strlen($data);

                    // Check total size limit
                    if ($totalSize > $maxSize) {
                        fclose($fileHandle);
                        fclose($fp);
                        $zip->close();
                        throw new \RuntimeException('Uncompressed ZIP contents exceed allowed size.');
                    }

                    // Check compression ratio during extraction
                    if (isset($stat['comp_size']) && $stat['comp_size'] > 0 && $currentSize > $minRatioCheckSize) {
                        $ratio = $currentSize / $stat['comp_size'];
                        if ($ratio > $maxRatioFor($normalizedFilename)) {
                            fclose($fileHandle);
                            fclose($fp);
                            $zip->close();
                            throw new \RuntimeException('Suspicious compression ratio detected during extraction.');
                        }
                    }

                    fwrite($fileHandle, $data);
                }

                fclose($fileHandle);
                fclose($fp);
            } else {
                // Create directory
                if (!is_dir($sourcePath) && !mkdir($sourcePath, 0755, true) && !is_dir($sourcePath)) {
                    $zip->close();
                    throw new \RuntimeException(sprintf('Failed to create directory: %s', $sourcePath));
                }
            }
        }

        $zip->close();

        $jsonFilePath = $extractionDir.'/'.$this->normalizePath((string) $jsonFilename);
        if (null === $jsonFilename || !is_readable($jsonFilePath)) {
            throw new \RuntimeException('JSON file not found or not readable in ZIP archive.');
        }

        $fileContents = file_get_contents($jsonFilePath);
        if (false === $fileContents) {
            throw new \RuntimeException('Failed to read JSON file contents.');
        }

        $jsonData = json_decode($fileContents, true);
        if (JSON_ERROR_NONE !== json_last_error()) {
            throw new \RuntimeException('Invalid JSON: '.json_last_error_msg());
        }

        if (!is_array($jsonData)) {
            throw new \RuntimeException('Invalid JSON: the file holds no list of entities.');
        }

        return [$jsonData, $assetPaths];
    }

    /**
     * Copies the extracted assets to the configured upload directory. An SVG is copied without its scripts, because the web server can serve that directory.
     *
     * @param string[] $assetPaths the paths in the archive's "assets" folder
     */
    private function copyAssetsToUploadDir(string $extractedDir, array $assetPaths): void
    {
        $uploadDir = rtrim((string) $this->coreParametersHelper->get('upload_dir'), '/').'/';

        foreach ($assetPaths as $assetPath) {
            $sourcePath      = $extractedDir.$assetPath;
            $destinationPath = $uploadDir.$assetPath;
            $isDirectory     = is_dir($sourcePath);
            $dirPath         = $isDirectory ? $destinationPath : dirname($destinationPath);

            if (!is_dir($dirPath) && !mkdir($dirPath, 0755, true) && !is_dir($dirPath)) {
                throw new \RuntimeException(sprintf('Failed to create directory: %s', $dirPath));
            }

            if ($isDirectory) {
                continue;
            }

            if (in_array(strtolower(pathinfo($assetPath, PATHINFO_EXTENSION)), self::SVG_EXTENSIONS, true) && !$this->removeScriptsFromSvg($sourcePath)) {
                $this->skippedFilePaths[] = $assetPath;

                continue;
            }

            if (!copy($sourcePath, $destinationPath)) {
                throw new \RuntimeException(sprintf('Failed to copy file to destination: %s', $destinationPath));
            }

            $this->importedFilePaths[$assetPath] = $destinationPath;
        }
    }

    /**
     * Removes what can run code when a browser opens an SVG file: scripts, HTML, event attributes, links that are not safe and animations of links. Only the root element is saved, without the document type. Entities are replaced by their text first, except those that would be read from another file. A compressed file stays compressed.
     *
     * @return bool false when the file is not valid XML, so no browser shows it as an image, or when its uncompressed contents are too large to check
     */
    private function removeScriptsFromSvg(string $filePath): bool
    {
        $isCompressed = "\x1f\x8b" === file_get_contents($filePath, length: 2);
        $svgPath      = $isCompressed ? 'compress.zlib://'.$filePath : $filePath;
        $contents     = (string) file_get_contents($svgPath, length: self::MAX_SVG_SIZE + 1);
        if ('' === trim($contents) || strlen($contents) > self::MAX_SVG_SIZE) {
            return false;
        }

        $document              = new \DOMDocument();
        $previousErrorHandling = libxml_use_internal_errors(true);
        $previousEntityLoader  = libxml_get_external_entity_loader();
        libxml_set_external_entity_loader(static fn (): null => null);
        $isValidXml = $document->loadXML($contents, LIBXML_NOENT | LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_set_external_entity_loader($previousEntityLoader);
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrorHandling);

        if (!$isValidXml) {
            return false;
        }

        $xpath    = new \DOMXPath($document);
        $elements = $xpath->query('//*[local-name()="script" or local-name()="handler" or local-name()="foreignObject" or namespace-uri()="http://www.w3.org/1999/xhtml" or contains(@attributeName, "href")]');
        foreach (iterator_to_array($elements ?: []) as $element) {
            $element->parentNode?->removeChild($element);
        }

        foreach (iterator_to_array($xpath->query('//@*') ?: []) as $attribute) {
            if ($attribute instanceof \DOMAttr && $this->isExecutableSvgAttribute($attribute)) {
                $attribute->ownerElement?->removeAttributeNode($attribute);
            }
        }

        $document->encoding = 'UTF-8';

        return null !== $document->documentElement && false !== file_put_contents($svgPath, $document->saveXML($document->documentElement));
    }

    /**
     * Tells whether an attribute of an SVG handles an event, or is a link with a scheme other than http, https, mailto or an image as a data URL. Browsers skip white space and control characters in a scheme.
     */
    private function isExecutableSvgAttribute(\DOMAttr $attribute): bool
    {
        $name = strtolower((string) $attribute->localName);
        if (str_starts_with($name, 'on')) {
            return true;
        }

        $url = (string) preg_replace('/[\x00-\x20]+/', '', (string) $attribute->nodeValue);

        return in_array($name, ['href', 'src'], true)
            && 1 === preg_match('#^(?!https?:|mailto:|data:image/(?:gif|jpeg|png|webp)[;,])[a-z][a-z0-9+.-]*:#i', $url);
    }

    /**
     * @param string[] $allowedExtensions
     */
    private function assertSafeAsset(string $filename, array $allowedExtensions, \ZipArchive $zip): void
    {
        $basename            = strtolower(basename($filename));
        $extension           = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
        $extensions          = array_slice(explode('.', $basename), 1);
        $hasBlockedExtension = [] !== array_filter(
            $extensions,
            static fn (string $candidate): bool => in_array($candidate, self::BLOCKED_ASSET_EXTENSIONS, true)
                || 1 === preg_match('/^(?:php|pcgi|pchi)\d*$/', $candidate),
        );

        if (str_starts_with($basename, '.')
            || in_array($basename, self::BLOCKED_ASSET_FILENAMES, true)
            || $hasBlockedExtension
            || !in_array($extension, $allowedExtensions, true)
        ) {
            $zip->close();
            throw new \RuntimeException('Unsafe asset file detected in ZIP: '.$filename);
        }
    }

    private function normalizePath(string $path): string
    {
        $parts    = [];
        $unixPath = str_replace('\\', '/', $path);
        $absolute = str_starts_with($unixPath, '/');
        $segments = explode('/', $unixPath);

        foreach ($segments as $segment) {
            if ('' === $segment || '.' === $segment) {
                continue;
            }
            if ('..' === $segment) {
                if ([] !== $parts) {
                    array_pop($parts);
                } else {
                    // Cannot resolve upward — preserve so callers detect traversal.
                    $parts[] = '..';
                }
            } else {
                $parts[] = $segment;
            }
        }

        return ($absolute ? '/' : '').implode('/', $parts);
    }

    /**
     * @param array<string, string|array<mixed, mixed>> $input
     */
    public function recursiveRemoveEmailaddress(array &$input): void
    {
        foreach ($input as &$value) {
            if (is_string($value)) {
                if (filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    $value = '';
                } else {
                    $value = preg_replace(
                        '/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/',
                        '',
                        $value
                    );
                }
            } elseif (is_array($value)) {
                $this->recursiveRemoveEmailaddress($value);
            }
        }
    }
}
