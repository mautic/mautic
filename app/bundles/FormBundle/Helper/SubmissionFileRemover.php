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
    public const string LOCK_KEY_PREFIX = 'mautic_form_submission_files_';

    /**
     * Long enough for one batch even on slow storage, for lock stores whose locks expire.
     */
    private const float LOCK_TTL = 3600.0;

    /**
     * InputHelper::filename() removes this character from the name of every upload, so no upload can get a claimed name.
     */
    private const string CLAIMED_FILE_PREFIX = '~';

    private const string CLAIMED_FILE_EXTENSION = '.deleting';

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
        $deletedFileNames = [];
        $filesDeleted     = true;

        foreach ($fileNames as $alias => $fileName) {
            if (!$this->isUploadedFile($fileFields[$alias], $fileName)) {
                $this->logger->warning('A form submission refers to an invalid file name. The file name is ignored.', ['submissionId' => $submissionId, 'fileName' => $fileName]);

                continue;
            }

            $keptFileName = $this->deleteFile($form, $submissionId, $fileFields[$alias], $fileName);

            if (null === $keptFileName) {
                $deletedFileNames[$alias] = null;

                continue;
            }

            $filesDeleted = false;
            $this->logger->error('The uploaded file of a form submission could not be deleted.', ['submissionId' => $submissionId, 'fileName' => $keptFileName]);
        }

        if (!$filesDeleted) {
            // The submission is kept, so it must not know the files that do not exist anymore.
            $this->submissionRepository->updateUploadedFileNames($form, $submissionId, $deletedFileNames);
        }

        return $filesDeleted;
    }

    /**
     * The file first gets a name that no upload can get, and the submission stores that name before the file is deleted.
     * A file that has the old name afterwards belongs to a newer submission and is never touched, also if this run stops halfway.
     *
     * @return string|null The name the file has now, or null if the file does not exist anymore
     */
    private function deleteFile(Form $form, int $submissionId, Field $field, string $fileName): ?string
    {
        // The claimed name is always the same for a file of a submission, so a later run finds a claimed file even if its name was not stored.
        $claimedFileName = self::CLAIMED_FILE_PREFIX.sha1($submissionId.'-'.$field->getAlias()).self::CLAIMED_FILE_EXTENSION;
        $claimedPath     = $this->formUploader->getCompleteFilePath($field, $claimedFileName);

        if (!file_exists($claimedPath)) {
            $filePath = $this->formUploader->getCompleteFilePath($field, $fileName);

            if (!file_exists($filePath)) {
                // A later upload can get this name, so the submission must not know it anymore, also if this run stops before the submission is deleted.
                $this->submissionRepository->updateUploadedFileNames($form, $submissionId, [$field->getAlias() => null]);

                return null;
            }

            try {
                $this->filesystem->rename($filePath, $claimedPath);
            } catch (IOException) {
                return $fileName;
            }
        }

        if ($fileName !== $claimedFileName) {
            $this->submissionRepository->updateUploadedFileNames($form, $submissionId, [$field->getAlias() => $claimedFileName]);
        }

        $this->fileUploader->delete($claimedPath);

        return file_exists($claimedPath) ? $claimedFileName : null;
    }

    /**
     * An upload is always a regular file directly in the folder of its field. A stored name that leads anywhere else,
     * such as "..", a path or the name of a folder, is never renamed or deleted.
     */
    private function isUploadedFile(Field $field, string $fileName): bool
    {
        if (in_array($fileName, ['', '.', '..'], true) || false !== strpbrk($fileName, '/\\')) {
            return false;
        }

        $filePath = $this->formUploader->getCompleteFilePath($field, $fileName);

        // A file that is gone already is fine, its name is only forgotten.
        return !is_link($filePath) && (is_file($filePath) || !file_exists($filePath));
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
