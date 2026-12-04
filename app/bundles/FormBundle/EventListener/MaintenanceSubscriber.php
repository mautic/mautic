<?php

declare(strict_types=1);

namespace Mautic\FormBundle\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\MaintenanceEvent;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\FormRepository;
use Mautic\FormBundle\Entity\SubmissionRepository;
use Mautic\FormBundle\Helper\SubmissionFileRemover;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Deletes form submissions that are older than the retention period, with their form results records and uploaded files.
 * The period comes from the form settings only: the --days-old and --gdpr options of the cleanup command do not change it.
 */
final readonly class MaintenanceSubscriber implements EventSubscriberInterface
{
    public const RETENTION_DAYS_PARAMETER = 'form_submission_retention_days';

    private const BATCH_LIMIT = 1000;

    public function __construct(
        private CoreParametersHelper $coreParametersHelper,
        private FormRepository $formRepository,
        private SubmissionRepository $submissionRepository,
        private SubmissionFileRemover $submissionFileRemover,
        private TranslatorInterface $translator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CoreEvents::MAINTENANCE_CLEANUP_DATA => ['onDataCleanup', 0],
        ];
    }

    public function onDataCleanup(MaintenanceEvent $event): void
    {
        $retentionDays = (int) $this->coreParametersHelper->get(self::RETENTION_DAYS_PARAMETER);

        if ($retentionDays < 1) {
            // No retention period is set, so the submissions are kept.
            return;
        }

        $date   = new \DateTimeImmutable("-{$retentionDays} days", new \DateTimeZone('UTC'));
        $counts = $this->submissionRepository->countSubmissionsSubmittedBeforeByForm($date);

        $event->setStat(
            $this->translator->trans('mautic.maintenance.form_submissions'),
            $event->isDryRun() ? array_sum($counts) : $this->deleteSubmissions(array_keys($counts), $date)
        );
    }

    /**
     * @param int[] $formIds
     */
    private function deleteSubmissions(array $formIds, \DateTimeImmutable $date): int
    {
        if ([] === $formIds) {
            return 0;
        }

        $existingResultsTables = array_flip($this->submissionRepository->getExistingResultsTableNames());
        $deleted               = 0;

        foreach ($this->formRepository->findBy(['id' => $formIds], ['id' => 'ASC']) as $form) {
            $resultsTableName = $this->submissionRepository->getResultsTableName($form->getId(), $form->getAlias());
            $deleted += $this->deleteSubmissionsOfForm($form, $date, isset($existingResultsTables[$resultsTableName]));
        }

        return $deleted;
    }

    private function deleteSubmissionsOfForm(Form $form, \DateTimeImmutable $date, bool $resultsTableExists): int
    {
        $deleted = 0;
        $lastId  = 0;

        do {
            $submissionIds = $this->submissionRepository->getSubmissionIdsSubmittedBefore((int) $form->getId(), $date, self::BATCH_LIMIT, $lastId);

            if ([] === $submissionIds) {
                break;
            }

            // The files are deleted first. A submission whose file is still there is kept, so that the next run still knows the file.
            $lastId = max($submissionIds);
            $deleted += $this->submissionFileRemover->runExclusively(
                $form,
                fn (): int => $this->submissionRepository->deleteSubmissions(
                    $form,
                    $this->submissionFileRemover->deleteUploadedFiles($form, $submissionIds, $resultsTableExists),
                    $resultsTableExists
                )
            );
        } while (self::BATCH_LIMIT === count($submissionIds));

        return $deleted;
    }
}
