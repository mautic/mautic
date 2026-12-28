<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Helper;

/**
 * Identifies zip-based document formats (OOXML, ODF, EPUB) from the
 * container structure itself, without downloading the whole file.
 *
 * Magic-bytes detection on a sampled prefix cannot do this reliably: a
 * valid spreadsheet may store a large thumbnail before its workbook
 * entries, so the identifying markers can sit beyond any fixed prefix.
 * Instead, this reads the zip central directory (located via the
 * end-of-central-directory record in the file tail) and then verifies
 * the format from entry contents: the main-part content type declared
 * in [Content_Types].xml for OOXML, or the stored mimetype entry for
 * ODF and EPUB. Entry names alone are not trusted.
 *
 * Every read goes through the caller-supplied range fetcher and is
 * bounded: the tail, the central directory and each inspected entry
 * all have hard size caps, so a hostile or huge remote file cannot
 * make validation transfer or allocate unbounded data. Anything
 * malformed, oversized or unrecognized returns null and the caller
 * keeps the generic zip result.
 */
final class ZipContainerMimeTypeDetector
{
    /** End-of-central-directory record (22 bytes) plus the maximum zip comment. */
    private const MAX_TAIL_SIZE = 65557;

    private const MAX_CENTRAL_DIRECTORY_SIZE = 1048576;

    /** Compressed size cap for an entry whose content is inspected. */
    private const MAX_ENTRY_SIZE = 262144;

    /** Decompressed size cap for an inspected entry. */
    private const MAX_ENTRY_CONTENT_SIZE = 1048576;

    /**
     * OOXML main-part content type => [mimetype, required main part].
     */
    private const OOXML_MAIN_PARTS = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml'   => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'word/document.xml'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml'         => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xl/workbook.xml'],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'ppt/presentation.xml'],
    ];

    /**
     * Stored mimetype entry content => mimetype, for ODF and EPUB.
     */
    private const STORED_MIMETYPES = [
        'application/vnd.oasis.opendocument.text'         => 'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet'  => 'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation' => 'application/vnd.oasis.opendocument.presentation',
        'application/epub+zip'                            => 'application/epub+zip',
    ];

    /**
     * @param callable(int, int): ?string $fetchRange fetches exactly the
     *                                                requested byte range, or
     *                                                null when it cannot
     */
    public static function detect(callable $fetchRange, int $fileSize): ?string
    {
        if ($fileSize < 22) {
            return null;
        }

        $entries = self::readCentralDirectory($fetchRange, $fileSize);

        if (null === $entries) {
            return null;
        }

        if (isset($entries['[Content_Types].xml'])) {
            return self::detectOoxml($fetchRange, $entries);
        }

        if (isset($entries['mimetype'])) {
            return self::detectStoredMimetype($fetchRange, $entries);
        }

        return null;
    }

    /**
     * @param callable(int, int): ?string $fetchRange
     *
     * @return array<string, array{method: int, compressedSize: int, localHeaderOffset: int}>|null
     */
    private static function readCentralDirectory(callable $fetchRange, int $fileSize): ?array
    {
        $tailSize = min($fileSize, self::MAX_TAIL_SIZE);
        $tail     = $fetchRange($fileSize - $tailSize, $tailSize);

        if (null === $tail || strlen($tail) !== $tailSize) {
            return null;
        }

        $endOfCentralDirectory = self::findEndOfCentralDirectory($tail);

        if (null === $endOfCentralDirectory) {
            return null;
        }

        [$entryCount, $centralDirectorySize, $centralDirectoryOffset] = $endOfCentralDirectory;

        // 0xFFFF / 0xFFFFFFFF mark zip64 values in the 32-bit record.
        // Those containers stay generic zip rather than being parsed
        // from values this record does not actually contain.
        if (0xFFFF === $entryCount || 0xFFFFFFFF === $centralDirectorySize || 0xFFFFFFFF === $centralDirectoryOffset) {
            return null;
        }

        if (0 === $entryCount || 0 === $centralDirectorySize || $centralDirectorySize > self::MAX_CENTRAL_DIRECTORY_SIZE) {
            return null;
        }

        if ($centralDirectoryOffset + $centralDirectorySize > $fileSize) {
            return null;
        }

        $centralDirectory = $fetchRange($centralDirectoryOffset, $centralDirectorySize);

        if (null === $centralDirectory || strlen($centralDirectory) !== $centralDirectorySize) {
            return null;
        }

        return self::parseCentralDirectory($centralDirectory, $entryCount);
    }

    /**
     * @return array{int, int, int}|null entry count, central directory
     *                                   size and offset
     */
    private static function findEndOfCentralDirectory(string $tail): ?array
    {
        // The record is the last structure in the file, followed only by
        // an optional comment of the length it declares.
        for ($position = strlen($tail) - 22; $position >= 0; --$position) {
            if ("PK\x05\x06" !== substr($tail, $position, 4)) {
                continue;
            }

            $commentLength = self::unpackShort($tail, $position + 20);

            if ($position + 22 + $commentLength !== strlen($tail)) {
                continue;
            }

            return [
                self::unpackShort($tail, $position + 10),
                self::unpackLong($tail, $position + 12),
                self::unpackLong($tail, $position + 16),
            ];
        }

        return null;
    }

    /**
     * @return array<string, array{method: int, compressedSize: int, localHeaderOffset: int}>|null
     */
    private static function parseCentralDirectory(string $centralDirectory, int $entryCount): ?array
    {
        $entries = [];
        $offset  = 0;
        $length  = strlen($centralDirectory);

        for ($i = 0; $i < $entryCount; ++$i) {
            if ($offset + 46 > $length || "PK\x01\x02" !== substr($centralDirectory, $offset, 4)) {
                return null;
            }

            $nameLength    = self::unpackShort($centralDirectory, $offset + 28);
            $extraLength   = self::unpackShort($centralDirectory, $offset + 30);
            $commentLength = self::unpackShort($centralDirectory, $offset + 32);
            $entryLength   = 46 + $nameLength + $extraLength + $commentLength;

            if ($offset + $entryLength > $length) {
                return null;
            }

            $name = substr($centralDirectory, $offset + 46, $nameLength);

            if (!isset($entries[$name])) {
                $entries[$name] = [
                    'method'            => self::unpackShort($centralDirectory, $offset + 10),
                    'compressedSize'    => self::unpackLong($centralDirectory, $offset + 20),
                    'localHeaderOffset' => self::unpackLong($centralDirectory, $offset + 42),
                ];
            }

            $offset += $entryLength;
        }

        return $entries;
    }

    /**
     * @param callable(int, int): ?string                                                    $fetchRange
     * @param array<string, array{method: int, compressedSize: int, localHeaderOffset: int}> $entries
     */
    private static function detectOoxml(callable $fetchRange, array $entries): ?string
    {
        $contentTypes = self::readEntryContent($fetchRange, $entries['[Content_Types].xml']);

        if (null === $contentTypes) {
            return null;
        }

        foreach (self::OOXML_MAIN_PARTS as $mainPartContentType => [$mimeType, $mainPart]) {
            if (str_contains($contentTypes, $mainPartContentType) && isset($entries[$mainPart])) {
                return $mimeType;
            }
        }

        return null;
    }

    /**
     * @param callable(int, int): ?string                                                    $fetchRange
     * @param array<string, array{method: int, compressedSize: int, localHeaderOffset: int}> $entries
     */
    private static function detectStoredMimetype(callable $fetchRange, array $entries): ?string
    {
        // The ODF and EPUB specifications require the mimetype entry to
        // be stored uncompressed; a deflated one is not evidence of
        // either format.
        if (0 !== $entries['mimetype']['method']) {
            return null;
        }

        $mimetype = self::readEntryContent($fetchRange, $entries['mimetype']);

        if (null === $mimetype) {
            return null;
        }

        $mimeType = self::STORED_MIMETYPES[trim($mimetype)] ?? null;

        if ('application/epub+zip' === $mimeType && !isset($entries['META-INF/container.xml'])) {
            return null;
        }

        return $mimeType;
    }

    /**
     * @param callable(int, int): ?string                                         $fetchRange
     * @param array{method: int, compressedSize: int, localHeaderOffset: int} $entry
     */
    private static function readEntryContent(callable $fetchRange, array $entry): ?string
    {
        if ($entry['compressedSize'] > self::MAX_ENTRY_SIZE) {
            return null;
        }

        $localHeader = $fetchRange($entry['localHeaderOffset'], 30);

        if (null === $localHeader || 30 !== strlen($localHeader) || "PK\x03\x04" !== substr($localHeader, 0, 4)) {
            return null;
        }

        $dataOffset = $entry['localHeaderOffset'] + 30
            + self::unpackShort($localHeader, 26)
            + self::unpackShort($localHeader, 28);

        $data = 0 === $entry['compressedSize'] ? '' : $fetchRange($dataOffset, $entry['compressedSize']);

        if (null === $data || strlen($data) !== $entry['compressedSize']) {
            return null;
        }

        return match ($entry['method']) {
            0       => $data,
            8       => self::inflate($data),
            default => null,
        };
    }

    private static function inflate(string $data): ?string
    {
        if (!function_exists('gzinflate')) {
            return null;
        }

        $content = @gzinflate($data, self::MAX_ENTRY_CONTENT_SIZE);

        return false === $content ? null : $content;
    }

    private static function unpackShort(string $data, int $offset): int
    {
        $value = unpack('v', substr($data, $offset, 2));

        return false === $value ? 0 : $value[1];
    }

    private static function unpackLong(string $data, int $offset): int
    {
        $value = unpack('V', substr($data, $offset, 4));

        return false === $value ? 0 : $value[1];
    }
}
