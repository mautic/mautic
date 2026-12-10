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

        if ($event->isDryRun()) {
            $event->setStat($this->translator->trans('mautic.maintenance.form_submissions'), array_sum($counts));

            return;
        }

        ['deleted' => $deleted, 'kept' => $kept] = $this->deleteSubmissions(array_keys($counts), $date);
        $event->setStat($this->translator->trans('mautic.maintenance.form_submissions'), $deleted);

        if ($kept > 0) {
            $event->setStat($this->translator->trans('mautic.maintenance.form_submissions_kept'), $kept);
        }
    }

    /**
     * @param int[] $formIds
     *
     * @return array{deleted: int, kept: int} The number of deleted submissions and of submissions kept because of their files
     */
    private function deleteSubmissions(array $formIds, \DateTimeInterface $date): array
    {
        $totals = ['deleted' => 0, 'kept' => 0];

        if ([] === $formIds) {
            return $totals;
        }

        $existingResultsTables = array_flip($this->submissionRepository->getExistingResultsTableNames());

        foreach ($this->formRepository->findBy(['id' => $formIds], ['id' => 'ASC']) as $form) {
            $counts = $this->deleteSubmissionsOfForm($form, $date, isset($existingResultsTables[$this->submissionRepository->getResultsTableName($form->getId(), $form->getAlias())]));
            $totals['deleted'] += $counts['deleted'];
            $totals['kept'] += $counts['kept'];
        }

        return $totals;
    }

    /**
     * @return array{deleted: int, kept: int}
     */
    private function deleteSubmissionsOfForm(Form $form, \DateTimeInterface $date, bool $resultsTableExists): array
    {
        return $this->submissionFileRemover->deleteSubmissionsInBatches(
            $form,
            $resultsTableExists,
            self::BATCH_LIMIT,
            fn (int $lastId): array => $this->submissionRepository->getSubmissionIdsSubmittedBefore((int) $form->getId(), $date, self::BATCH_LIMIT, $lastId),
            fn (array $submissionIds): int => $this->submissionRepository->deleteSubmissions($form, $submissionIds, $resultsTableExists)
        );
    }
}
