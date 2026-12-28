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
 * the format from entry contents. For OOXML, [Content_Types].xml must
 * declare the main part itself (an Override for that exact part with
 * the main-part content type -- a token appearing anywhere in the file
 * is not evidence) and the main part must actually start with the
 * named document's root element. For ODF, the stored mimetype entry
 * must be accompanied by a content.xml whose root is the ODF document
 * content element; for EPUB, META-INF/container.xml must declare a
 * rootfile that exists in the archive. Entry names alone, and marker
 * strings alone, are not trusted.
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

    /** Compressed prefix read to identify an entry's root element. */
    private const MAX_ENTRY_PREFIX_SIZE = 16384;

    /**
     * OOXML main-part content type => [mimetype, main part, root element
     * local name, root element namespace].
     */
    private const OOXML_MAIN_PARTS = [
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml'   => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'word/document.xml', 'document', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml'         => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xl/workbook.xml', 'workbook', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'ppt/presentation.xml', 'presentation', 'http://schemas.openxmlformats.org/presentationml/2006/main'],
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

        $declaredParts = self::parseDeclaredParts($contentTypes);

        if (null === $declaredParts) {
            return null;
        }

        foreach (self::OOXML_MAIN_PARTS as $mainPartContentType => [$mimeType, $mainPart, $rootName, $rootNamespace]) {
            // The declaration must name this exact part: a main-part
            // content type token appearing elsewhere in
            // [Content_Types].xml (another part, a comment, an
            // unrelated attribute) does not declare the main part.
            if (($declaredParts[$mainPart] ?? null) !== $mainPartContentType || !isset($entries[$mainPart])) {
                continue;
            }

            // And the part itself must be the named document, not just
            // an entry with the right name.
            if (self::entryRootMatches($fetchRange, $entries[$mainPart], $rootName, $rootNamespace)) {
                return $mimeType;
            }
        }

        return null;
    }

    /**
     * Parses [Content_Types].xml into part name (without the leading
     * slash) => declared content type, from Override elements only.
     *
     * @return array<string, string>|null
     */
    private static function parseDeclaredParts(string $contentTypes): ?array
    {
        $xml = self::parseXml($contentTypes);

        if (null === $xml || 'Types' !== $xml->getName()) {
            return null;
        }

        $parts = [];

        foreach ($xml->children('http://schemas.openxmlformats.org/package/2006/content-types') as $child) {
            if ('Override' !== $child->getName()) {
                continue;
            }

            $attributes = $child->attributes();
            $partName   = isset($attributes['PartName']) ? ltrim((string) $attributes['PartName'], '/') : '';
            $type       = isset($attributes['ContentType']) ? (string) $attributes['ContentType'] : '';

            if ('' !== $partName && '' !== $type && !isset($parts[$partName])) {
                $parts[$partName] = $type;
            }
        }

        return $parts;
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

        if (null === $mimeType) {
            return null;
        }

        if ('application/epub+zip' === $mimeType) {
            return self::epubRootfileExists($fetchRange, $entries) ? $mimeType : null;
        }

        // ODF: the stored marker alone is not a document. content.xml
        // must be present and actually be ODF document content.
        if (!isset($entries['content.xml'])) {
            return null;
        }

        return self::entryRootMatches(
            $fetchRange,
            $entries['content.xml'],
            'document-content',
            'urn:oasis:names:tc:opendocument:xmlns:office:1.0'
        ) ? $mimeType : null;
    }

    /**
     * EPUB: META-INF/container.xml must parse as a container document
     * and declare a rootfile that exists in the archive.
     *
     * @param callable(int, int): ?string                                                    $fetchRange
     * @param array<string, array{method: int, compressedSize: int, localHeaderOffset: int}> $entries
     */
    private static function epubRootfileExists(callable $fetchRange, array $entries): bool
    {
        if (!isset($entries['META-INF/container.xml'])) {
            return false;
        }

        $container = self::readEntryContent($fetchRange, $entries['META-INF/container.xml']);
        $xml       = null !== $container ? self::parseXml($container) : null;

        if (null === $xml || 'container' !== $xml->getName()) {
            return false;
        }

        $namespace = 'urn:oasis:names:tc:opendocument:xmlns:container';

        if (!in_array($namespace, $xml->getNamespaces(true), true)) {
            return false;
        }

        foreach ($xml->children($namespace) as $rootfiles) {
            if ('rootfiles' !== $rootfiles->getName()) {
                continue;
            }

            foreach ($rootfiles->children($namespace) as $rootfile) {
                $attributes = $rootfile->attributes();
                $fullPath   = isset($attributes['full-path']) ? (string) $attributes['full-path'] : '';

                if ('rootfile' === $rootfile->getName() && '' !== $fullPath && isset($entries[$fullPath])) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function parseXml(string $xml): ?\SimpleXMLElement
    {
        if (!function_exists('simplexml_load_string') || str_contains(strtoupper($xml), '<!DOCTYPE')) {
            // These parts never need a DOCTYPE; refusing one keeps
            // entity declarations out of the parse entirely.
            return null;
        }

        $previous = libxml_use_internal_errors(true);
        $parsed   = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return false === $parsed ? null : $parsed;
    }

    /**
     * Whether an entry starts with the given root element. Only a
     * bounded prefix is read and inflated, so a large main part does
     * not have to be transferred or decompressed in full.
     *
     * @param callable(int, int): ?string                                         $fetchRange
     * @param array{method: int, compressedSize: int, localHeaderOffset: int} $entry
     */
    private static function entryRootMatches(callable $fetchRange, array $entry, string $rootName, string $rootNamespace): bool
    {
        $prefix = self::readEntryPrefix($fetchRange, $entry);

        if (null === $prefix) {
            return false;
        }

        $root = self::parseRootElement($prefix);

        return null !== $root && $rootName === $root[0] && $rootNamespace === $root[1];
    }

    /**
     * Extracts [local name, namespace] of the first element in an XML
     * prefix, skipping the XML declaration, processing instructions
     * and comments. Returns null when the root start-tag is not
     * complete within the prefix.
     *
     * @return array{string, string|null}|null
     */
    private static function parseRootElement(string $prefix): ?array
    {
        $offset = 0;
        $length = strlen($prefix);

        while ($offset < $length) {
            $tagStart = strpos($prefix, '<', $offset);

            if (false === $tagStart) {
                return null;
            }

            if (str_starts_with(substr($prefix, $tagStart), '<?')) {
                $tagEnd = strpos($prefix, '?>', $tagStart);
            } elseif (str_starts_with(substr($prefix, $tagStart), '<!--')) {
                $tagEnd = strpos($prefix, '-->', $tagStart);
                $tagEnd = false === $tagEnd ? false : $tagEnd + 2;
            } elseif (str_starts_with(substr($prefix, $tagStart), '<!')) {
                return null;
            } else {
                $tagEnd = strpos($prefix, '>', $tagStart);

                if (false === $tagEnd) {
                    return null;
                }

                $tag = substr($prefix, $tagStart + 1, $tagEnd - $tagStart - 1);

                if (!preg_match('/^([A-Za-z_][\w.-]*(?::[A-Za-z_][\w.-]*)?)/', $tag, $matches)) {
                    return null;
                }

                $qualifiedName = $matches[1];
                $prefixName    = str_contains($qualifiedName, ':') ? explode(':', $qualifiedName, 2)[0] : null;
                $localName     = null !== $prefixName ? explode(':', $qualifiedName, 2)[1] : $qualifiedName;
                $attribute     = null !== $prefixName ? 'xmlns:'.$prefixName : 'xmlns';
                $namespace     = null;

                if (preg_match('/\b'.preg_quote($attribute, '/').'\s*=\s*(["\'])(.*?)\1/s', $tag, $nsMatches)) {
                    $namespace = $nsMatches[2];
                }

                return [$localName, $namespace];
            }

            if (false === $tagEnd) {
                return null;
            }

            $offset = $tagEnd + 1;
        }

        return null;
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

        $dataOffset = self::entryDataOffset($fetchRange, $entry);

        if (null === $dataOffset) {
            return null;
        }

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

    /**
     * Reads and inflates only a bounded prefix of an entry, enough to
     * see its root element, however large the entry itself is.
     *
     * @param callable(int, int): ?string                                         $fetchRange
     * @param array{method: int, compressedSize: int, localHeaderOffset: int} $entry
     */
    private static function readEntryPrefix(callable $fetchRange, array $entry): ?string
    {
        $dataOffset = self::entryDataOffset($fetchRange, $entry);

        if (null === $dataOffset || 0 === $entry['compressedSize']) {
            return null;
        }

        $prefixSize = min($entry['compressedSize'], self::MAX_ENTRY_PREFIX_SIZE);
        $data       = $fetchRange($dataOffset, $prefixSize);

        if (null === $data || strlen($data) !== $prefixSize) {
            return null;
        }

        if (0 === $entry['method']) {
            return substr($data, 0, self::MAX_ENTRY_PREFIX_SIZE);
        }

        if (8 !== $entry['method'] || !function_exists('inflate_init')) {
            return null;
        }

        $context = inflate_init(ZLIB_ENCODING_RAW);

        if (false === $context) {
            return null;
        }

        $content = @inflate_add($context, $data, ZLIB_NO_FLUSH);

        return false === $content ? null : substr($content, 0, self::MAX_ENTRY_PREFIX_SIZE);
    }

    /**
     * @param callable(int, int): ?string                                         $fetchRange
     * @param array{method: int, compressedSize: int, localHeaderOffset: int} $entry
     */
    private static function entryDataOffset(callable $fetchRange, array $entry): ?int
    {
        $localHeader = $fetchRange($entry['localHeaderOffset'], 30);

        if (null === $localHeader || 30 !== strlen($localHeader) || "PK\x03\x04" !== substr($localHeader, 0, 4)) {
            return null;
        }

        return $entry['localHeaderOffset'] + 30
            + self::unpackShort($localHeader, 26)
            + self::unpackShort($localHeader, 28);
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
