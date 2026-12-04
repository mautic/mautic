<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Helper;

use Mautic\CoreBundle\Helper\FileUploader;
use Mautic\FormBundle\Entity\Field;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\SubmissionRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * Deletes the uploaded files of many submissions of one form, as FormUploader::deleteUploadedFiles() does for a single submission.
 */
final readonly class SubmissionFileRemover
{
    public const LOCK_KEY_PREFIX = 'mautic_form_submission_files_';

    /**
     * Long enough for one batch even on slow storage, for lock stores whose locks expire.
     */
    private const LOCK_TTL = 3600.0;

    public function __construct(
        private SubmissionRepository $submissionRepository,
        private FormUploader $formUploader,
        private FileUploader $fileUploader,
        private LoggerInterface $logger,
        private LockFactory $lockFactory,
    ) {
    }

    /**
     * Runs the callback while no other process deletes uploaded files of submissions of this form.
     * The callback must read the file names, delete the files and delete the submissions, so that no process deletes a file by a name it read earlier.
     *
     * @param \Closure(): int $deleteSubmissions Returns the number of deleted submissions
     */
    public function runExclusively(Form $form, \Closure $deleteSubmissions): int
    {
        $lock = $this->lockFactory->createLock(self::LOCK_KEY_PREFIX.$form->getId(), self::LOCK_TTL);
        $lock->acquire(true);

        try {
            return $deleteSubmissions();
        } finally {
            $lock->release();
        }
    }

    /**
     * A submission whose file could not be deleted is not returned, so that the caller keeps it and the next run still knows the file.
     *
     * @param int[] $submissionIds
     *
     * @return int[] The IDs of the submissions that have no uploaded files anymore
     */
    public function deleteUploadedFiles(Form $form, array $submissionIds, bool $resultsTableExists): array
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
        $deletedAliases = [];
        $filesDeleted   = true;

        foreach ($fileNames as $alias => $fileName) {
            if (basename($fileName) !== $fileName) {
                $this->logger->warning('A form submission refers to an invalid file name. The file name is ignored.', ['submissionId' => $submissionId, 'fileName' => $fileName]);

                continue;
            }

            $filePath = $this->formUploader->getCompleteFilePath($fileFields[$alias], $fileName);
            $this->fileUploader->delete($filePath);

            if (file_exists($filePath)) {
                $filesDeleted = false;
                $this->logger->error('The uploaded file of a form submission could not be deleted.', ['submissionId' => $submissionId, 'filePath' => $filePath]);

                continue;
            }

            $deletedAliases[] = $alias;
        }

        // A later upload can get the name of a deleted file. If the submission is kept, the next run must not know that name anymore.
        $this->submissionRepository->clearUploadedFileNames($form, $submissionId, $deletedAliases);

        return $filesDeleted;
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
