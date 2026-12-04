<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Helper;

use Mautic\CoreBundle\Helper\FileUploader;
use Mautic\FormBundle\Entity\Field;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\SubmissionRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;

/**
 * Deletes many submissions of one form in batches. The uploaded files of a submission are deleted first,
 * as FormUploader::deleteUploadedFiles() does for a single submission.
 */
final readonly class SubmissionFileRemover
{
    public const LOCK_KEY_PREFIX = 'mautic_form_submission_files_';

    /**
     * Long enough for one batch even on slow storage, for lock stores whose locks expire.
     */
    private const LOCK_TTL = 3600.0;

    private const CLAIMED_FILE_EXTENSION = '.deleting';

    public function __construct(
        private SubmissionRepository $submissionRepository,
        private FormUploader $formUploader,
        private FileUploader $fileUploader,
        private LoggerInterface $logger,
        private LockFactory $lockFactory,
        private Filesystem $filesystem,
    ) {
    }

    /**
     * A submission whose file could not be deleted is kept, so that the next run still knows the file.
     * Only one process deletes files of submissions of a form at a time, so that no process deletes a file by a name it read earlier.
     *
     * @param \Closure(int): int[] $getSubmissionIds  Gets the ID of the last submission of the previous batch and returns the IDs of the next batch, in ascending order
     * @param \Closure(int[]): int $deleteSubmissions Deletes the submissions with these IDs and returns how many it deleted
     *
     * @return array{deleted: int, kept: int} The number of deleted submissions and of submissions kept because of their files
     */
    public function deleteSubmissionsInBatches(Form $form, bool $resultsTableExists, int $batchLimit, \Closure $getSubmissionIds, \Closure $deleteSubmissions): array
    {
        $deleted = 0;
        $kept    = 0;
        $lastId  = 0;

        do {
            $submissionIds = $getSubmissionIds($lastId);

            if ([] === $submissionIds) {
                break;
            }

            $lastId = max($submissionIds);
            $lock   = $this->lockFactory->createLock(self::LOCK_KEY_PREFIX.$form->getId(), self::LOCK_TTL);
            $lock->acquire(true);

            try {
                $deletableIds = $this->deleteUploadedFiles($form, $submissionIds, $resultsTableExists);
                $kept += count($submissionIds) - count($deletableIds);
                $deleted += $deleteSubmissions($deletableIds);
            } finally {
                $lock->release();
            }
        } while (count($submissionIds) === $batchLimit);

        return ['deleted' => $deleted, 'kept' => $kept];
    }

    /**
     * @param int[] $submissionIds
     *
     * @return int[] The IDs of the submissions that have no uploaded files anymore
     */
    private function deleteUploadedFiles(Form $form, array $submissionIds, bool $resultsTableExists): array
    {
        $fileFields = $resultsTableExists ? $this->getFileFields($form) : [];

        if ([] === $fileFields) {
            return $submissionIds;
        }

        $fileNames    = $this->submissionRepository->getUploadedFileNames($form, array_keys($fileFields), $submissionIds);
        $deletableIds = [];

        foreach ($submissionIds as $submissionId) {
            if ($this->deleteFilesOfSubmission($form, $submissionId, $fileNames[$submissionId] ?? [], $fileFields)) {
                $deletableIds[] = $submissionId;
            }
        }

        return $deletableIds;
    }

    /**
     * @param array<string, string> $fileNames  Field alias => file name
     * @param array<string, Field>  $fileFields Field alias => field
     */
    private function deleteFilesOfSubmission(Form $form, int $submissionId, array $fileNames, array $fileFields): bool
    {
        $changedFileNames = [];
        $filesDeleted     = true;

        foreach ($fileNames as $alias => $fileName) {
            if (basename($fileName) !== $fileName) {
                $this->logger->warning('A form submission refers to an invalid file name. The file name is ignored.', ['submissionId' => $submissionId, 'fileName' => $fileName]);

                continue;
            }

            // The claimed name is always the same for a file of a submission, so a later run finds a claimed file even if its name was not stored.
            $keptFileName = $this->deleteFile(
                $this->formUploader->getCompleteFilePath($fileFields[$alias], $fileName),
                $this->formUploader->getCompleteFilePath($fileFields[$alias], sha1($submissionId.'-'.$alias).self::CLAIMED_FILE_EXTENSION)
            );

            if (null !== $keptFileName) {
                $filesDeleted = false;
                $this->logger->error('The uploaded file of a form submission could not be deleted.', ['submissionId' => $submissionId, 'fileName' => $keptFileName]);
            }

            if ($keptFileName !== $fileName) {
                $changedFileNames[$alias] = $keptFileName;
            }
        }

        if (!$filesDeleted) {
            // The submission is kept. A later upload can get the old name of a file, so the next run must only know the names the files have now.
            $this->submissionRepository->updateUploadedFileNames($form, $submissionId, $changedFileNames);
        }

        return $filesDeleted;
    }

    /**
     * The file first gets a name that no upload can get. A file that has the old name afterwards belongs to a newer submission and is not touched.
     *
     * @return string|null The name the file has now, or null if the file does not exist anymore
     */
    private function deleteFile(string $filePath, string $claimedPath): ?string
    {
        if (!file_exists($claimedPath)) {
            if (!file_exists($filePath)) {
                return null;
            }

            try {
                $this->filesystem->rename($filePath, $claimedPath);
            } catch (IOException) {
                return basename($filePath);
            }
        }

        $this->fileUploader->delete($claimedPath);

        return file_exists($claimedPath) ? basename($claimedPath) : null;
    }

    /**
     * @return array<string, Field> Field alias => field
     */
    private function getFileFields(Form $form): array
    {
        $fileFields = [];

        foreach ($form->getFields() as $field) {
            if ($field->isFileType()) {
                $fileFields[$field->getAlias()] = $field;
            }
        }

        return $fileFields;
    }
}
