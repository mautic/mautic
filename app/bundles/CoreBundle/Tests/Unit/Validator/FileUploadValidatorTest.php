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

    #[TestDox('Remote asset: specific header with generic zip magic bytes is accepted')]
    public function testRemoteSpecificHeaderGenericMagicBytes(): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->expects($this->never())
            ->method('trans');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        // The sampled prefix of an OOXML container is detected as plain zip,
        // while the server declares the specific spreadsheet mimetype.
        $fileUploadValidator->checkRemoteMimeTypes(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/zip',
            'xlsx',
            ['xlsx', 'docx', 'pdf']
        );
        $this->addToAssertionCount(1);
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
}
