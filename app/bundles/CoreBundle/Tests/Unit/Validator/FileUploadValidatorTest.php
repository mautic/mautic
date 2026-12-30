<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Validator;

use Mautic\CoreBundle\Exception\FileInvalidException;
use Mautic\CoreBundle\Validator\FileUploadValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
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

    /**
     * @param string[] $allowedExtensions
     */
    #[DataProvider('remoteMimeTypes')]
    public function testCheckRemoteMimeTypes(string $headerMimeType, string $magicBytesMimeType, array $allowedExtensions, bool $valid): void
    {
        $translatorMock = $this->createMock(TranslatorInterface::class);
        $translatorMock->method('trans')->willReturn('Invalid mimetype');

        $fileUploadValidator = new FileUploadValidator($translatorMock);

        if (!$valid) {
            $this->expectException(FileInvalidException::class);
        }

        $fileUploadValidator->checkRemoteMimeTypes($headerMimeType, $magicBytesMimeType, $allowedExtensions);

        if ($valid) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @return iterable<string, array{string, string, string[], bool}>
     */
    public static function remoteMimeTypes(): iterable
    {
        $xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $xlsm = 'application/vnd.ms-excel.sheet.macroEnabled.12';

        // The server declares application/zip, the content is a spreadsheet.
        yield 'zip header, spreadsheet content' => ['application/zip', $xlsx, ['xlsx', 'pdf'], true];
        yield 'zip header, spreadsheet content, zip allowed' => ['application/zip', $xlsx, ['zip', 'xlsx'], true];
        yield 'zip header, macro spreadsheet content' => ['application/zip', $xlsm, ['xlsm'], true];
        yield 'spreadsheet header and content' => [$xlsx, $xlsx, ['xlsx'], true];
        yield 'pdf header and content' => ['application/pdf', 'application/pdf', ['pdf'], true];
        yield 'plain zip, zip allowed' => ['application/zip', 'application/zip', ['zip'], true];

        yield 'plain zip, zip not allowed' => ['application/zip', 'application/zip', ['xlsx', 'pdf'], false];
        yield 'spreadsheet header, plain zip content' => [$xlsx, 'application/zip', ['xlsx'], false];
        yield 'zip header, unknown content' => ['application/zip', 'application/x-unknown-thing', ['xlsx'], false];
        yield 'zip header, php content' => ['application/zip', 'text/php', ['xlsx'], false];
    }
}
