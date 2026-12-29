<?php

namespace Mautic\CoreBundle\Helper;

use Mautic\CoreBundle\Exception\FilePathException;
use Mautic\CoreBundle\Exception\FileUploadException;
use Mautic\CoreBundle\Translation\Translator;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class FileUploader
{
    /**
     * @var string[]
     */
    private array $imageMimes = [
        'image/gif',
        'image/jpeg',
        'image/pjpeg',
        'image/png',
        'image/x-png',
        'image/webp',
        'image/svg+xml',
    ];

    /**
     * @var string[]
     */
    private array $imageExtensions = [
        'jpg',
        'jpeg',
        'png',
        'gif',
        'webp',
        'svg',
    ];

    public function __construct(
        private readonly FilePathResolver $filePathResolver,
        private readonly Translator $translator,
    ) {
    }

    /**
     * @param string $uploadDir
     *
     * @throws FileUploadException
     */
    public function upload($uploadDir, UploadedFile $file): string
    {
        try {
            $fileName = $this->filePathResolver->getUniqueFileName($uploadDir, $file);
            $this->filePathResolver->createDirectory($uploadDir);

            try {
                $file->move($uploadDir, $fileName);

                return $fileName;
            } catch (FileException $e) {
                throw new FileUploadException($this->translator->trans('mautic.core.fileuploader.upload_error'), previous: $e);
            }
        } catch (FilePathException $filePathException) {
            throw new FileUploadException($filePathException->getMessage(), $filePathException->getCode(), $filePathException);
        }
    }

    /**
     * Verify that the file is an image.
     *
     * @throws FileUploadException
     */
    public function validateImage(File $file): void
    {
        // Check if the file is an image
        if (!in_array($file->getMimeType(), $this->imageMimes)) {
            throw new FileUploadException($this->translator->trans('mautic.core.fileuploader.unsupported_image', ['%types%' => implode(', ', $this->imageExtensions)]));
        }
        // Also check the file extension
        $extension = strtolower(pathinfo($file instanceof UploadedFile ? $file->getClientOriginalName() : $file->getFilename(), PATHINFO_EXTENSION));
        if (!in_array($extension, $this->imageExtensions)) {
            throw new FileUploadException($this->translator->trans('mautic.core.fileuploader.unsupported_image', ['%types%' => implode(', ', $this->imageExtensions)]));
        }
    }

    /**
     * @param string $path
     */
    public function delete($path): void
    {
        $this->filePathResolver->delete($path);
    }

    /**
     * @return string[]
     */
    public function getAllowedImageMimeTypes(): array
    {
        return $this->imageMimes;
    }

    /**
     * @return string[]
     */
    public function getAllowedImageExtensions(): array
    {
        return $this->imageExtensions;
    }

    /**
     * Allow compiler passes to add additional image MIME types.
     */
    public function addAllowedImageMimeType(string $mimeType): self
    {
        $this->imageMimes[] = $mimeType;

        return $this;
    }

    /**
     * Allow compiler passes to add additional image extensions.
     */
    public function addAllowedImageExtension(string $extension): self
    {
        $this->imageExtensions[] = $extension;

        return $this;
    }
}
