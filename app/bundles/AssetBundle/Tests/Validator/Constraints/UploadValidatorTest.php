<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests\Validator\Constraints;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Tests\RemoteFileServerTrait;
use Mautic\AssetBundle\Validator\Constraints\Upload;
use Mautic\AssetBundle\Validator\Constraints\UploadValidator;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Validator\FileUploadValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\ConstraintValidatorInterface;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UploadValidatorTest extends ConstraintValidatorTestCase
{
    use RemoteFileServerTrait;

    protected function createValidator(): ConstraintValidatorInterface
    {
        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturn(['docx', 'pptx', 'xlsx']);

        return new UploadValidator(new FileUploadValidator($this->createStub(TranslatorInterface::class)), $parameters);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function remoteDocuments(): iterable
    {
        $xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

        // The first four entries are [Content_Types].xml, _rels/.rels and two docProps files.
        yield 'workbook' => ['office.xlsx', $xlsx, true];
        // The same workbook written to a non-seekable stream, with sizes in data descriptors.
        yield 'streamed workbook' => ['streamed.xlsx', $xlsx, true];
        yield 'document' => ['office.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', true];
        yield 'presentation' => ['office.pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', true];
        yield 'renamed ZIP' => ['archive.xlsx', $xlsx, false];
        yield 'plain ZIP' => ['archive.zip', 'application/zip', false];
    }

    #[DataProvider('remoteDocuments')]
    public function testRemoteDocument(string $filename, string $header, bool $valid): void
    {
        // The file transport honours cURL byte ranges, unlike the PHP development server.
        $asset = $this->createPartialMock(Asset::class, ['getRemoteMimeTypeFromHeader']);
        $asset->method('getRemoteMimeTypeFromHeader')->willReturn($header);
        $asset->setStorageLocation('remote');
        $asset->setRemotePath('file://'.__DIR__.'/../../Fixtures/remote/'.$filename);

        $this->validator->validate($asset, new Upload());

        if ($valid) {
            $this->assertNoViolation();
            $this->assertSame($header, $asset->getRemoteMimeTypeFromMagicBytes());
        } else {
            $this->assertCount(1, $this->context->getViolations());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function completeWorkbooks(): iterable
    {
        yield 'large manifest' => ['late-workbook.xlsx'];
        yield 'streamed manifest and relationships each over 16 KiB' => ['late-streamed-workbook.xlsx'];
        yield 'streamed core properties before relationships' => ['reordered-streamed.xlsx'];
    }

    #[DataProvider('completeWorkbooks')]
    public function testRemoteWorkbookWhenServerIgnoresRange(string $filename): void
    {
        // The PHP server returns each workbook in full regardless of the requested range.
        $asset = new Asset();
        $asset->setStorageLocation('remote');
        $asset->setRemotePath($this->serveRemoteFile($filename));

        $this->validator->validate($asset, new Upload());

        $this->assertNoViolation();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $asset->getRemoteMimeTypeFromMagicBytes());
    }
}
