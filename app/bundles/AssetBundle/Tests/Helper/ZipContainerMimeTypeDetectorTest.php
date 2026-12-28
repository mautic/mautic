<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests\Helper;

use Mautic\AssetBundle\Helper\ZipContainerMimeTypeDetector;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

final class ZipContainerMimeTypeDetectorTest extends TestCase
{
    #[TestDox('A spreadsheet whose thumbnail precedes its workbook entries is identified from the container')]
    public function testXlsxWithThumbnailBeforeWorkbookEntries(): void
    {
        // The thumbnail alone is larger than the 64 KiB prefix sampled
        // for magic-bytes detection, so the workbook entries that
        // identify the spreadsheet sit beyond that prefix.
        $zip = $this->buildZip([
            ['docProps/thumbnail.jpeg', str_repeat("\xFF\xD8\xFF\xE0", 20000)],
            ['[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>'],
            ['xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>'],
        ]);

        $this->assertGreaterThan(65536, strlen($zip));

        $fetchedBytes = 0;
        $fetchRange   = static function (int $offset, int $length) use ($zip, &$fetchedBytes): ?string {
            $fetchedBytes += $length;

            return substr($zip, $offset, $length);
        };

        $this->assertSame(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ZipContainerMimeTypeDetector::detect($fetchRange, strlen($zip))
        );

        // Identification must stay bounded: the thumbnail is never read.
        $this->assertLessThan(strlen($zip), $fetchedBytes);
    }

    #[TestDox('A plain zip without document entries is not identified as a document')]
    public function testPlainZipIsNotIdentified(): void
    {
        $zip = $this->buildZip([
            ['readme.txt', 'hello'],
            ['xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>'],
        ]);

        $this->assertNull(ZipContainerMimeTypeDetector::detect(
            static fn (int $offset, int $length): ?string => substr($zip, $offset, $length),
            strlen($zip)
        ));
    }

    #[TestDox('An EPUB is identified from its stored mimetype entry')]
    public function testEpubFromStoredMimetype(): void
    {
        $zip = $this->buildZip([
            ['mimetype', 'application/epub+zip'],
            ['META-INF/container.xml', '<?xml version="1.0"?><container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="content.opf"/></rootfiles></container>'],
            ['content.opf', '<?xml version="1.0"?><package/>'],
        ]);

        $this->assertSame(
            'application/epub+zip',
            ZipContainerMimeTypeDetector::detect(
                static fn (int $offset, int $length): ?string => substr($zip, $offset, $length),
                strlen($zip)
            )
        );
    }

    #[TestDox('A main-part token that does not declare the main part is not identified')]
    public function testTokenElsewhereInContentTypesIsNotIdentified(): void
    {
        // The spreadsheet main-part content type appears in the file,
        // but the Override declares a different part. Searching the
        // raw text would promote this archive; parsing the declared
        // parts must not.
        $zip = $this->buildZip([
            ['[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/other.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>'],
            ['xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>'],
        ]);

        $this->assertNull(ZipContainerMimeTypeDetector::detect(
            static fn (int $offset, int $length): ?string => substr($zip, $offset, $length),
            strlen($zip)
        ));
    }

    #[TestDox('A declared main part that is not the named document is not identified')]
    public function testMainPartWithWrongRootIsNotIdentified(): void
    {
        $zip = $this->buildZip([
            ['[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/></Types>'],
            ['xl/workbook.xml', '<?xml version="1.0"?><notaworkbook/>'],
        ]);

        $this->assertNull(ZipContainerMimeTypeDetector::detect(
            static fn (int $offset, int $length): ?string => substr($zip, $offset, $length),
            strlen($zip)
        ));
    }

    #[TestDox('An ODF mimetype marker without document content is not identified')]
    public function testOdfMarkerWithoutContentIsNotIdentified(): void
    {
        $zip = $this->buildZip([
            ['mimetype', 'application/vnd.oasis.opendocument.spreadsheet'],
            ['readme.txt', 'hello'],
        ]);

        $this->assertNull(ZipContainerMimeTypeDetector::detect(
            static fn (int $offset, int $length): ?string => substr($zip, $offset, $length),
            strlen($zip)
        ));
    }

    #[TestDox('An ODF document is identified from its marker and content root')]
    public function testOdfWithContentIsIdentified(): void
    {
        $zip = $this->buildZip([
            ['mimetype', 'application/vnd.oasis.opendocument.spreadsheet'],
            ['content.xml', '<?xml version="1.0"?><office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"/>'],
        ]);

        $this->assertSame(
            'application/vnd.oasis.opendocument.spreadsheet',
            ZipContainerMimeTypeDetector::detect(
                static fn (int $offset, int $length): ?string => substr($zip, $offset, $length),
                strlen($zip)
            )
        );
    }

    /**
     * Builds a zip with stored (uncompressed) entries, in the given order.
     *
     * @param array<int, array{string, string}> $entries
     */
    private function buildZip(array $entries): string
    {
        $localEntries     = '';
        $centralDirectory = '';

        foreach ($entries as [$name, $content]) {
            $crc32  = crc32($content);
            $size   = strlen($content);
            $offset = strlen($localEntries);

            $localEntries .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc32, $size, $size, strlen($name), 0)
                .$name.$content;

            $centralDirectory .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0, $crc32, $size, $size, strlen($name), 0, 0, 0, 0, 0, $offset)
                .$name;
        }

        return $localEntries.$centralDirectory.pack(
            'VvvvvVVv',
            0x06054b50,
            0,
            0,
            count($entries),
            count($entries),
            strlen($centralDirectory),
            strlen($localEntries),
            0
        );
    }
}
