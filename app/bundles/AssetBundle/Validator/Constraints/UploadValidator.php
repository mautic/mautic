<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Validator\Constraints;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\CoreBundle\Exception\FileInvalidException;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Validator\FileUploadValidator;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class UploadValidator extends ConstraintValidator
{
    public function __construct(
        private readonly FileUploadValidator $fileUploadValidator,
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$value instanceof Asset) {
            throw new UnexpectedTypeException($value, Asset::class);
        }

        if (!$constraint instanceof Upload) {
            throw new UnexpectedTypeException($constraint, Upload::class);
        }

        if ($value->isLocal()) {
            $this->validateLocal($value);
            $value->setRemotePath(null);

            return;
        }

        if ($value->isRemote()) {
            $this->validateRemote($value);
            $value->setPath(null);
        }
    }

    private function validateLocal(Asset $asset): void
    {
        if ($asset->isNew() && null === $asset->getTempName() && null === $asset->getPath()) {
            $this->context->buildViolation('mautic.asset.asset.error.missing.file')
                ->atPath('tempName')
                ->addViolation();
        }

        if (null === $asset->getTitle()) {
            $this->context->buildViolation('mautic.asset.asset.error.missing.title')
                ->atPath('title')
                ->addViolation();
        }

        $this->validateExtensionAndMimeType($asset->getExtension(), $asset->loadFile())
            && $this->validateExtensionAndMimeType($this->parseExtension($asset->getTempName()), $asset->loadFile(true))
            && $this->validateExtensionAndMimeType($this->parseExtension($asset->getOriginalFileName()), null);
    }

    private function validateRemote(Asset $asset): void
    {
        if (null === $asset->getRemotePath()) {
            $this->context->buildViolation('mautic.asset.asset.error.missing.remote.path')
                ->atPath('remotePath')
                ->addViolation();
        }

        $extension      = $this->parseExtension(parse_url((string) $asset->getRemotePath(), PHP_URL_PATH) ?: null);
        $headerMimeType = $asset->getRemoteMimeTypeFromHeader();

        // An unresolved header (e.g. HEAD returned 404) already fails
        // validation, so reject before requesting the body for magic bytes.
        if (!$headerMimeType) {
            $this->validateMimeType('');

            return;
        }

        // Reject a recognized disallowed header before requesting the body:
        // only a generic zip header for an allowed zip-based document
        // extension is inconclusive enough to need magic-bytes detection.
        try {
            $this->fileUploadValidator->checkRemoteHeaderMimeType($headerMimeType, $extension, $this->getAllowedExtensions());
        } catch (FileInvalidException $fileInvalidException) {
            $this->addViolation($fileInvalidException);

            return;
        }

        $magicMimeType = $asset->getRemoteMimeTypeFromMagicBytes(
            $this->fileUploadValidator->isAllowedZipBasedDocumentExtension($extension, $this->getAllowedExtensions())
        );

        // An unresolved mimetype keeps its dedicated violation. Otherwise
        // both signals are judged together: a generic application/zip
        // header is inconclusive for zip-based formats (docx/xlsx/pptx, ODF,
        // EPUB), and the sampled content must identify the file
        // specifically; a specific header cannot vouch for generic zip
        // content. See
        // FileUploadValidator::checkRemoteMimeTypes().
        if (!$magicMimeType) {
            $this->validateMimeType('');

            return;
        }

        try {
            $this->fileUploadValidator->checkRemoteMimeTypes($headerMimeType, $magicMimeType, $extension, $this->getAllowedExtensions());
        } catch (FileInvalidException $fileInvalidException) {
            $this->addViolation($fileInvalidException);
        }
    }

    private function parseExtension(?string $fileName): ?string
    {
        if (null === $fileName) {
            return null;
        }

        return pathinfo($fileName, PATHINFO_EXTENSION);
    }

    private function validateExtensionAndMimeType(?string $extension, ?File $file): bool
    {
        if (null === $extension) {
            return true;
        }

        try {
            $this->fileUploadValidator->checkExtension($extension, $this->getAllowedExtensions());
        } catch (FileInvalidException $fileInvalidException) {
            $this->addViolation($fileInvalidException);

            return false;
        }

        if ($file && ($mimeType = $file->getMimeType())) {
            try {
                $this->fileUploadValidator->checkMimeTypesMatchExtension([$mimeType], $extension);
            } catch (FileInvalidException $fileInvalidException) {
                $this->addViolation($fileInvalidException);

                return false;
            }
        }

        return true;
    }

    /**
     * @return string[]
     */
    private function getAllowedExtensions(): array
    {
        return $this->coreParametersHelper->get('allowed_extensions');
    }

    private function validateMimeType(string $mimeType): bool
    {
        if (!$mimeType) {
            $this->context->buildViolation('mautic.asset.asset.error.remote.mimetype.not.resolved')
                ->atPath('file')
                ->addViolation();

            return false;
        }

        try {
            $this->fileUploadValidator->checkMimeType($mimeType, $this->getAllowedExtensions());

            return true;
        } catch (FileInvalidException $fileInvalidException) {
            $this->addViolation($fileInvalidException);

            return false;
        }
    }

    private function addViolation(FileInvalidException $e): void
    {
        $this->context->buildViolation($e->getMessageId(), $e->getParameters())
            ->atPath('file')
            ->addViolation();
    }
}
