<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Validator;

use Mautic\CoreBundle\Exception\FileInvalidException;
use Mautic\CoreBundle\Validator\FileUploadValidator;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FileUploadValidatorTest extends TestCase
{
    #[TestDox('Check that extension is valid')]
    public function testValidExtension(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->expects($this->never())
            ->method('trans');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        $extension         = 'jpg';
        $allowedExtensions = [
            'jpg',
            'png',
        ];
        $extensionErrorMsg = 'My message';

        $fileUploadValidator->checkExtension($extension, $allowedExtensions, $extensionErrorMsg);
    }

    #[TestDox('Check that extension is not valid')]
    public function testInvalidExtension(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->expects($this->once())
            ->method('trans')
            ->willReturn('Extension is not allowed');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        $extension         = 'gif';
        $allowedExtensions = [
            'jpg',
            'png',
        ];
        $extensionErrorMsg = 'My message';

        $this->expectException(FileInvalidException::class);
        $this->expectExceptionMessageIsOrContains('Extension is not allowed');

        $fileUploadValidator->checkExtension($extension, $allowedExtensions, $extensionErrorMsg);
    }

    #[TestDox('Check file size is ok')]
    public function testFileSizeIsOk(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->expects($this->never())
            ->method('trans');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        $fileSize        = 5_242_880; // 5MB
        $maxUploadSizeMB = '6';
        $sizeErrorMsg    = 'My message';

        $fileUploadValidator->checkFileSize($fileSize, $maxUploadSizeMB, $sizeErrorMsg);
    }

    #[TestDox('Check file size bigger than allowed one')]
    public function testFileSizeIsBiggerThanAllowed(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->expects($this->once())
            ->method('trans')
            ->willReturn('File size limit exceeded');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        $fileSize        = 5_242_880; // 5MB
        $maxUploadSizeMB = '4';
        $sizeErrorMsg    = 'My message';

        $this->expectException(FileInvalidException::class);
        $this->expectExceptionMessageIsOrContains('File size limit exceeded');

        $fileUploadValidator->checkFileSize($fileSize, $maxUploadSizeMB, $sizeErrorMsg);
    }

    #[TestDox('Test concat message from validators')]
    public function testBadExtensionAndBadSize(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->expects($this->exactly(2))
            ->method('trans')
            ->willReturnOnConsecutiveCalls('Extension is not allowed', 'File size limit exceeded');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        $extension         = 'gif';
        $allowedExtensions = [
            'jpg',
            'png',
        ];
        $extensionErrorMsg = 'My message';

        $fileSize        = 5_242_880; // 5MB
        $maxUploadSizeMB = 4;
        $sizeErrorMsg    = 'My message';

        $this->expectException(FileInvalidException::class);
        $this->expectExceptionMessageIsOrContains('Extension is not allowed<br />File size limit exceeded');

        $fileUploadValidator->validate($fileSize, $extension, $maxUploadSizeMB, $allowedExtensions, $extensionErrorMsg, $sizeErrorMsg);
    }

    #[TestDox('Generic zip mimetype is rejected for a document extension in the shared check')]
    public function testGenericZipMimeTypeRejectedForDocumentExtension(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->method('trans')
            ->willReturn('Invalid mimetype');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        // Local uploads use this shared check: a plain zip renamed to a
        // document extension must not pass on the extension alone.
        foreach (['xlsx', 'docx', 'pptx', 'pdf'] as $extension) {
            try {
                $fileUploadValidator->checkMimeTypesMatchExtension(['application/zip'], $extension);
                $this->fail('Expected FileInvalidException for extension '.$extension);
            } catch (FileInvalidException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(FileInvalidException::class);
        $fileUploadValidator->checkMimeType('application/zip', ['xlsx', 'docx', 'pdf']);
    }

    #[TestDox('Remote asset: specific header does not vouch for generic zip content')]
    public function testRemoteSpecificHeaderGenericMagicBytesRejected(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->method('trans')
            ->willReturn('Invalid mimetype');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        // The Content-Type is only the remote server's declaration: content
        // that detection can only identify as a plain zip must not pass as
        // a spreadsheet on the header alone.
        $this->expectException(FileInvalidException::class);
        $fileUploadValidator->checkRemoteMimeTypes(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/zip',
            'xlsx',
            ['xlsx', 'docx', 'pdf']
        );
    }

    #[TestDox('Remote asset: generic zip content is accepted when zip itself is allowed')]
    public function testRemoteGenericZipContentAcceptedWhenZipAllowed(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->expects($this->never())
            ->method('trans');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        $fileUploadValidator->checkRemoteMimeTypes(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/zip',
            'xlsx',
            ['xlsx', 'zip']
        );
        $this->addToAssertionCount(1);
    }

    #[TestDox('Remote asset: content for another format does not vouch for the URL extension')]
    public function testRemoteContentMustMatchDocumentExtension(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->method('trans')
            ->willReturn('Invalid mimetype');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        $this->expectException(FileInvalidException::class);
        $fileUploadValidator->checkRemoteMimeTypes('application/pdf', 'application/pdf', 'xlsx', ['xlsx', 'pdf']);
    }

    #[TestDox('Remote asset: disallowed header is rejected before the body is fetched')]
    public function testRemoteHeaderMimeTypePreCheck(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->method('trans')
            ->willReturn('Invalid mimetype');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        // A generic zip header for an allowed document extension is
        // inconclusive and passes the pre-check; the content decides.
        $fileUploadValidator->checkRemoteHeaderMimeType('application/zip', 'xlsx', ['xlsx', 'pdf']);
        $this->addToAssertionCount(1);

        // A recognized disallowed header fails immediately, so validation
        // never requests the response body for it.
        $this->expectException(FileInvalidException::class);
        $fileUploadValidator->checkRemoteHeaderMimeType('application/x-msdownload', 'xlsx', ['xlsx', 'pdf']);
    }

    #[TestDox('Remote asset: generic zip header with specific magic bytes is accepted')]
    public function testRemoteGenericHeaderSpecificMagicBytes(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->expects($this->never())
            ->method('trans');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        // The server declares application/zip and zip is not an allowed
        // extension, but the content itself is identified as a spreadsheet.
        $fileUploadValidator->checkRemoteMimeTypes(
            'application/zip',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xlsx',
            ['xlsx', 'docx', 'pdf']
        );
        $this->addToAssertionCount(1);
    }

    #[TestDox('Remote asset: generic zip from both signals is rejected')]
    public function testRemoteGenericZipFromBothSignalsRejected(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->method('trans')
            ->willReturn('Invalid mimetype');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        // The .xlsx URL extension alone does not prove the format.
        $this->expectException(FileInvalidException::class);
        $fileUploadValidator->checkRemoteMimeTypes('application/zip', 'application/zip', 'xlsx', ['xlsx', 'docx', 'pdf']);
    }

    #[TestDox('Remote asset: specific mimetype for another format does not vouch for the file')]
    public function testRemoteSpecificMimeTypeMustMatchExtension(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->method('trans')
            ->willReturn('Invalid mimetype');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        $this->expectException(FileInvalidException::class);
        $fileUploadValidator->checkRemoteMimeTypes('application/pdf', 'application/zip', 'xlsx', ['xlsx', 'docx', 'pdf']);
    }

    #[TestDox('Remote asset: unknown mimetype does not vouch for generic zip content')]
    public function testRemoteUnknownMimeTypeDoesNotVouchForGenericZip(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->method('trans')
            ->willReturn('Invalid mimetype');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        foreach ([
            ['application/x-remote-unknown', 'application/zip'],
            ['application/zip', 'application/x-remote-unknown'],
        ] as [$headerMimeType, $magicMimeType]) {
            try {
                $fileUploadValidator->checkRemoteMimeTypes($headerMimeType, $magicMimeType, 'xlsx', ['xlsx', 'pdf']);
                $this->fail('Expected FileInvalidException for '.$headerMimeType.' / '.$magicMimeType);
            } catch (FileInvalidException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[TestDox('Remote asset: generic zip stays rejected for plain zip and other extensions')]
    public function testRemoteGenericZipRejectedForOtherExtensions(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->method('trans')
            ->willReturn('Invalid mimetype');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        foreach ([null, 'zip', 'pdf'] as $extension) {
            try {
                $fileUploadValidator->checkRemoteMimeTypes('application/zip', 'application/zip', $extension, ['xlsx', 'docx', 'pdf']);
                $this->fail('Expected FileInvalidException for extension '.var_export($extension, true));
            } catch (FileInvalidException) {
                $this->addToAssertionCount(1);
            }
        }
    }
    #[TestDox('Remote asset: document classification does not vouch for an unallowed suffix')]
    public function testRemoteDocumentClassificationRejectedForZipSuffix(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->method('trans')
            ->willReturn('Invalid mimetype');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        // Even a genuine spreadsheet, declared and detected as one,
        // must not pass behind a .zip URL when zip is excluded: the
        // document classification is gated to its own extension.
        foreach (['zip', null] as $extension) {
            try {
                $fileUploadValidator->checkRemoteMimeTypes(
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    $extension,
                    ['xlsx', 'docx', 'pdf']
                );
                $this->fail('Expected FileInvalidException for extension '.var_export($extension, true));
            } catch (FileInvalidException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
