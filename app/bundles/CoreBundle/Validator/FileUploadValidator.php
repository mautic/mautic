<?php

namespace Mautic\CoreBundle\Validator;

use Mautic\CoreBundle\Exception\FileInvalidException;
use Mautic\CoreBundle\Helper\FileHelper;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class FileUploadValidator
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param int    $fileSize      In bytes
     * @param string $fileExtension
     * @param int    $maxUploadSize In bytes
     *
     * @throws FileInvalidException
     */
    public function validate($fileSize, $fileExtension, $maxUploadSize, array $allowedExtensions, string $extensionErrorMsg, string $sizeErrorMsg): void
    {
        $errors = [];

        try {
            $this->checkExtension($fileExtension, $allowedExtensions, $extensionErrorMsg);
        } catch (FileInvalidException $fileInvalidException) {
            $errors[] = $fileInvalidException->getMessage();
        }

        try {
            $this->checkFileSize($fileSize, $maxUploadSize, $sizeErrorMsg);
        } catch (FileInvalidException $fileInvalidException) {
            $errors[] = $fileInvalidException->getMessage();
        }

        if ([] !== $errors) {
            $message = implode('<br />', $errors);
            throw new FileInvalidException($message);
        }
    }

    /**
     * @param string             $extension
     * @param lowercase-string[] $allowedExtensions
     *
     * @throws FileInvalidException
     */
    public function checkExtension($extension, array $allowedExtensions, string $extensionErrorMsg = 'mautic.asset.asset.error.file.extension'): void
    {
        $extension         = strtolower($extension);
        $allowedExtensions = array_map(strtolower(...), $allowedExtensions);

        if (!in_array($extension, $allowedExtensions, true)) {
            $this->throwException($extensionErrorMsg, [
                '%fileExtension%' => $extension,
                '%extensions%'    => implode(', ', $allowedExtensions),
            ]);
        }
    }

    /**
     * @param int              $fileSize
     * @param int|float|string $maxUploadSizeMB Max file size in MB
     *
     * @throws FileInvalidException
     */
    public function checkFileSize($fileSize, $maxUploadSizeMB, string $sizeErrorMsg = 'mautic.asset.asset.error.file.size'): void
    {
        if (!$maxUploadSizeMB) {
            return;
        }

        $maxUploadSize = FileHelper::convertMegabytesToBytes($maxUploadSizeMB);

        if ($fileSize > $maxUploadSize) {
            $this->throwException($sizeErrorMsg, [
                '%fileSize%' => FileHelper::convertBytesToMegabytes($fileSize),
                '%maxSize%'  => FileHelper::convertBytesToMegabytes($maxUploadSize),
            ]);
        }
    }

    /**
     * @param string[] $allowedExtensions
     *
     * @throws FileInvalidException
     */
    public function checkMimeType(string $mimeType, array $allowedExtensions, string $messageId = 'mautic.asset.asset.error.invalid.mimetype'): void
    {
        $allowedExtensions = array_map(strtolower(...), $allowedExtensions);
        $extensions        = $this->getExtensionsByMimeType($mimeType);

        foreach ($extensions as $extension) {
            try {
                $this->checkExtension($extension, $allowedExtensions);

                return;
            } catch (FileInvalidException) {
                $e = $this->buildException($messageId, [
                    '%fileMimetype%'      => $mimeType,
                    '%extensions%'        => implode(', ', $extensions),
                    '%allowedExtensions%' => implode(', ', $allowedExtensions),
                ]);
            }
        }

        if (isset($e)) {
            throw $e;
        }
    }

    /**
     * Validate the two mimetype signals available for a remote asset: the
     * server-declared Content-Type and magic-bytes detection on a sampled
     * prefix of the file.
     *
     * OOXML, ODF and EPUB files are zip containers, so either signal can
     * legitimately come back as a generic zip mimetype: a server may declare
     * application/zip for a .xlsx download, and magic-bytes detection on a
     * truncated sample cannot tell the container apart from a plain zip.
     * A generic zip result is therefore treated as inconclusive in this
     * remote flow only, and the other signal must then identify the file
     * specifically: it has to map to an allowed extension and match the
     * extension in the remote URL. The URL extension on its own is never
     * proof of the format, so when both signals are generic zip the asset
     * is rejected (unless zip itself is allowed). Local uploads do not use
     * this method and keep the strict checkMimeTypesMatchExtension() rule,
     * so a plain zip renamed to .xlsx is still rejected there.
     *
     * @param string[] $allowedExtensions
     *
     * @throws FileInvalidException
     */
    public function checkRemoteMimeTypes(string $headerMimeType, string $magicBytesMimeType, ?string $extension, array $allowedExtensions): void
    {
        $extension         = null !== $extension ? strtolower($extension) : null;
        $allowedExtensions = array_map(strtolower(...), $allowedExtensions);

        $headerIsGenericZip = $this->isInconclusiveZipMimeType($headerMimeType, $extension, $allowedExtensions);
        $magicIsGenericZip  = $this->isInconclusiveZipMimeType($magicBytesMimeType, $extension, $allowedExtensions);

        if ($headerIsGenericZip && !$magicIsGenericZip) {
            $this->checkSpecificRemoteMimeType($magicBytesMimeType, $extension, $allowedExtensions);

            return;
        }

        if ($magicIsGenericZip && !$headerIsGenericZip) {
            $this->checkSpecificRemoteMimeType($headerMimeType, $extension, $allowedExtensions);

            return;
        }

        // Neither signal is inconclusive, or both are generic zip and there
        // is no specific signal left to prove the format: apply the plain
        // allowed-extension rule to both.
        $this->checkMimeType($headerMimeType, $allowedExtensions);
        $this->checkMimeType($magicBytesMimeType, $allowedExtensions);
    }

    /**
     * @param string[] $mimeTypes
     *
     * @throws FileInvalidException
     */
    public function checkMimeTypesMatchExtension(array $mimeTypes, string $extension, string $messageId = 'mautic.asset.asset.error.mimetype.not.match.extension'): void
    {
        $extension  = strtolower($extension);

        foreach ($mimeTypes as $mimeType) {
            $mimeType = strtolower((string) $mimeType);

            if (!$this->isMimeTypeAllowed($mimeType, $extension)) {
                $this->throwException($messageId, [
                    '%fileMimetype%'  => $mimeType,
                    '%fileExtension%' => $extension,
                ]);
            }
        }
    }

    private function isMimeTypeAllowed(string $mimeType, string $extension): bool
    {
        $extensions = $this->getExtensionsByMimeType($mimeType);

        return !$extensions || in_array($extension, $extensions, true);
    }

    /**
     * The specific signal left over when the other remote signal was a
     * generic zip: it must map to an allowed extension and match the
     * extension in the remote URL, so a specific mimetype for a different
     * format cannot vouch for the file either.
     *
     * @param string[] $allowedExtensions
     *
     * @throws FileInvalidException
     */
    private function checkSpecificRemoteMimeType(string $mimeType, ?string $extension, array $allowedExtensions): void
    {
        // The shared helpers accept a mimetype with no known extension
        // mapping, but that is not a specific signal: an unknown header
        // must not vouch for generic zip content. Require a nonempty
        // mapping containing the URL extension.
        $extensions = $this->getExtensionsByMimeType(strtolower($mimeType));

        if (null === $extension || !in_array($extension, $extensions, true)) {
            $this->throwException('mautic.asset.asset.error.mimetype.not.match.extension', [
                '%fileMimetype%'  => strtolower($mimeType),
                '%fileExtension%' => (string) $extension,
            ]);
        }

        $this->checkMimeType($mimeType, $allowedExtensions);
    }

    /**
     * A generic zip mimetype is inconclusive for a remote asset only when
     * the URL extension is a zip-based format (OOXML, ODF, EPUB) that is
     * itself allowed. For any other extension it stays a plain zip result
     * and is judged by the normal allowed-extension rule.
     *
     * @param string[] $allowedExtensions
     */
    private function isInconclusiveZipMimeType(string $mimeType, ?string $extension, array $allowedExtensions): bool
    {
        return null !== $extension
            && in_array(strtolower($mimeType), ['application/zip', 'application/x-zip', 'application/x-zip-compressed'], true)
            && in_array($extension, ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'epub'], true)
            && in_array($extension, $allowedExtensions, true);
    }

    /**
     * @return string[]
     */
    private function getExtensionsByMimeType(string $mimeType): array
    {
        $extensions = ['php', 'php3', 'php4', 'php5', 'phps'];
        $mimeTypes  = new MimeTypes([
            'text/php'                       => $extensions,
            'text/x-php'                     => $extensions,
            'application/php'                => $extensions,
            'application/x-httpd-php-source' => $extensions,
        ]);

        return $mimeTypes->getExtensions($mimeType);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function buildException(string $messageId, array $parameters): FileInvalidException
    {
        $exception = new FileInvalidException($this->translator->trans($messageId, $parameters, 'validators'));
        $exception->setMessageId($messageId);
        $exception->setParameters($parameters);

        return $exception;
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @throws FileInvalidException
     */
    private function throwException(string $messageId, array $parameters): never
    {
        throw $this->buildException($messageId, $parameters);
    }
}
