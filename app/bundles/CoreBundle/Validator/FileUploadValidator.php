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
     * Judge the remote Content-Type header on its own, before the response
     * body is requested for magic-bytes detection. A generic zip header for
     * an allowed zip-based document extension is inconclusive and passes
     * here; checkRemoteMimeTypes() then requires the content to identify
     * itself. Any other header must already map to an allowed extension,
     * so a recognized disallowed type is rejected without fetching the body.
     *
     * @param string[] $allowedExtensions
     *
     * @throws FileInvalidException
     */
    public function checkRemoteHeaderMimeType(string $headerMimeType, ?string $extension, array $allowedExtensions): void
    {
        $extension         = null !== $extension ? strtolower($extension) : null;
        $allowedExtensions = array_map(strtolower(...), $allowedExtensions);

        if ($this->isInconclusiveZipMimeType($headerMimeType, $extension, $allowedExtensions)) {
            return;
        }

        $this->checkMimeType($headerMimeType, $allowedExtensions);
    }

    /**
     * Validate the two mimetype signals available for a remote asset: the
     * server-declared Content-Type and magic-bytes detection on a sampled
     * prefix of the file.
     *
     * OOXML, ODF and EPUB files are zip containers, so a server may declare
     * application/zip for a .xlsx download even though the content is a
     * spreadsheet. That generic zip header is therefore treated as
     * inconclusive in this remote flow only, and the magic-bytes signal
     * must then identify the file specifically: it has to map to an allowed
     * extension and match the extension in the remote URL.
     *
     * The reverse is not accepted: a specific Content-Type is only the
     * remote server's declaration, so it cannot vouch for content that
     * magic-bytes detection could only identify as a generic zip. When
     * the sampled prefix is inconclusive, the content signal comes from
     * inspecting the zip container structure (central directory and
     * format entries) rather than a larger prefix, because identifying
     * entries can sit beyond any fixed sample; if that still comes back
     * generic zip, the asset is rejected unless zip itself is allowed. The URL
     * extension on its own is never proof of the format either. Local
     * uploads do not use this method and keep the strict
     * checkMimeTypesMatchExtension() rule, so a plain zip renamed to .xlsx
     * is still rejected there.
     *
     * @param string[] $allowedExtensions
     *
     * @throws FileInvalidException
     */
    public function checkRemoteMimeTypes(string $headerMimeType, string $magicBytesMimeType, ?string $extension, array $allowedExtensions): void
    {
        $extension         = null !== $extension ? strtolower($extension) : null;
        $allowedExtensions = array_map(strtolower(...), $allowedExtensions);

        if (null !== $extension && $this->isZipBasedDocumentExtension($extension) && in_array($extension, $allowedExtensions, true)) {
            // The content itself has to prove it is the document format the
            // URL names: a specific header cannot vouch for generic zip
            // content, and specific content for another format cannot vouch
            // for this extension either.
            $this->checkSpecificRemoteMimeType($magicBytesMimeType, $extension, $allowedExtensions);

            if (!$this->isInconclusiveZipMimeType($headerMimeType, $extension, $allowedExtensions)) {
                $this->checkMimeType($headerMimeType, $allowedExtensions);
            }

            return;
        }

        // A zip-based document classification is only meaningful for
        // the document extension it names. Without this, a genuine
        // spreadsheet behind a .zip URL (declared as a spreadsheet)
        // would pass on both signals even when zip is excluded --
        // the supported-suffix restriction must gate the document
        // classification itself, not just the generic-zip header
        // exception.
        $magicExtensions = array_intersect(
            $this->getExtensionsByMimeType(strtolower($magicBytesMimeType)),
            ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'epub']
        );

        if ([] !== $magicExtensions && (null === $extension || !in_array($extension, $magicExtensions, true))) {
            $this->throwException('mautic.asset.asset.error.mimetype.not.match.extension', [
                '%fileMimetype%'  => strtolower($magicBytesMimeType),
                '%fileExtension%' => (string) $extension,
            ]);
        }

        // Any other remote asset: apply the plain allowed-extension rule to
        // both signals.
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
     * The content signal left over when the remote header was a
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
        // mapping, but that is not a specific signal: unknown content
        // must not vouch for a generic zip header. Require a nonempty
        // mapping containing the URL extension.
        $extensions = $this->getExtensionsByMimeType(strtolower($mimeType));

        if (in_array('zip', $allowedExtensions, true) && in_array('zip', $extensions, true)) {
            // Generic zip content is fine when zip itself is allowed.
            return;
        }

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
            && $this->isZipBasedDocumentExtension($extension)
            && in_array($extension, $allowedExtensions, true);
    }

    /**
     * Whether container inspection may resolve a generic zip result
     * for this remote asset: only for a zip-based document extension
     * that is itself allowed. Gating the inspection itself (not just
     * the verdict) keeps unallowed-suffix URLs from being promoted
     * to a document type and from spending extra outbound reads.
     *
     * @param string[] $allowedExtensions
     */
    public function isAllowedZipBasedDocumentExtension(?string $extension, array $allowedExtensions): bool
    {
        if (null === $extension) {
            return false;
        }

        $extension = strtolower($extension);

        return $this->isZipBasedDocumentExtension($extension)
            && in_array($extension, array_map(strtolower(...), $allowedExtensions), true);
    }

    private function isZipBasedDocumentExtension(string $extension): bool
    {
        return in_array($extension, ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'epub'], true);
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
