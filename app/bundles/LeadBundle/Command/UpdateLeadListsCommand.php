<?php

namespace Mautic\LeadBundle\Command;

use Mautic\CoreBundle\Command\ModeratedCommand;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadListRepository;
use Mautic\LeadBundle\Model\ListModel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\NullStore;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(
    name: UpdateLeadListsCommand::NAME,
    description: 'Update contacts in smart segments based on new contact data.',
    aliases: ['mautic:segments:rebuild']
)]
final class UpdateLeadListsCommand extends ModeratedCommand
{
    public const string NAME = 'mautic:segments:update';

    public const string SEGMENT_LOCK_KEY_PREFIX = self::NAME.'-segment-';

    private LockFactory $segmentLockFactory;

    /**
     * The segments this run found while another run was rebuilding them.
     *
     * @var array<int, true>
     */
    private array $segmentIdsOfOtherRuns = [];

    public function __construct(
        private readonly ListModel $listModel,
        private readonly TranslatorInterface $translator,
        PathsHelper $pathsHelper,
        CoreParametersHelper $coreParametersHelper,
        private readonly LeadListRepository $leadListRepository,
    ) {
        parent::__construct($pathsHelper, $coreParametersHelper);
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                '--batch-limit',
                '-b',
                InputOption::VALUE_OPTIONAL,
                'Set batch size of contacts to process per round. Defaults to 300.',
                300
            )
            ->addOption(
                '--max-contacts',
                '-m',
                InputOption::VALUE_OPTIONAL,
                'Set max number of contacts to process per segment for this script execution. Defaults to all.',
                false
            )
            ->addOption(
                '--list-id',
                '-i',
                InputOption::VALUE_OPTIONAL,
                'Specific ID to rebuild. Defaults to all.',
                false
            )
            ->addOption(
                '--timing',
                '-tm',
                InputOption::VALUE_OPTIONAL,
                'Measure timing of build with output to CLI .',
                false
            )
            ->addOption(
                'exclude',
                'd',
                InputOption::VALUE_IS_ARRAY | InputOption::VALUE_OPTIONAL,
                'Exclude a specific segment from being rebuilt. Otherwise, all segments will be rebuilt.',
                []
            )
            ->addOption(
                'only-due',
                null,
                InputOption::VALUE_NONE,
                'Rebuild only the segments with their own rebuild interval, when that interval has passed.'
            );

        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id                    = $input->getOption('list-id');
        $batch                 = $input->getOption('batch-limit');
        $max                   = $input->getOption('max-contacts') ? (int) $input->getOption('max-contacts') : null;
        $enableTimeMeasurement = (bool) $input->getOption('timing');
        $output                = ($input->getOption('quiet')) ? new NullOutput() : $output;
        $excludeSegments       = $input->getOption('exclude');
        $onlyDue               = (bool) $input->getOption('only-due');

        if ($id && $onlyDue) {
            $output->writeln('<error>'.$this->translator->trans('mautic.lead.list.rebuild.only_due_with_list_id').'</error>');

            return Command::INVALID;
        }

        if (!$this->checkRunStatus($input, $output, $onlyDue ? '-only-due' : $id)) {
            return Command::SUCCESS;
        }

        $isLockingBypassed           = $input->getOption('bypass-locking') || $input->getOption('force');
        $this->segmentLockFactory    = $isLockingBypassed ? new LockFactory(new NullStore()) : $this->createLockFactory((string) $input->getOption('lock_mode'));
        $this->segmentIdsOfOtherRuns = [];

        if ($enableTimeMeasurement) {
            $startTime = microtime(true);
        }

        if ($id) {
            $list = $this->listModel->getEntity($id);

            if (!$list) {
                $output->writeln('<error>'.$this->translator->trans('mautic.lead.list.rebuild.not_found', ['%id%' => $id]).'</error>');

                return Command::FAILURE;
            }

            // Track already rebuilt lists to avoid rebuilding them multiple times
            $rebuiltLists = [];

            // First check if this segment has dependencies and rebuild them
            if ($list->hasFilterTypeOf('leadlist')) {
                $this->rebuildDependentSegments($list, $rebuiltLists, $batch, $max, $output, $enableTimeMeasurement, [], $excludeSegments);
            }

            // Add the current list ID to the rebuilt lists to avoid rebuilding it again
            $rebuiltLists[] = (int) $list->getId();

            $this->rebuildSegment($list, $batch, $max, $output, $enableTimeMeasurement);
        } else {
            $filter = [
                'iterable_mode' => true,
            ];

            if (is_array($excludeSegments) && count($excludeSegments) > 0) {
                $filter['filter']['force'][] = [
                    'expr'   => 'notIn',
                    'column' => $this->leadListRepository->getTableAlias().'.id',
                    'value'  => $excludeSegments,
                ];
            }

            if ($onlyDue) {
                $filter['filter']['force'][] = [
                    'expr'   => 'isNotNull',
                    'column' => $this->leadListRepository->getTableAlias().'.rebuildIntervalMinutes',
                ];
                $filter['filter']['force'][] = [
                    'expr'   => 'eq',
                    'column' => $this->leadListRepository->getTableAlias().'.isPublished',
                    'value'  => true,
                ];
            }

            $rebuiltLists = [];
            $leadLists    = $this->listModel->getEntities($filter);

            foreach ($leadLists as $leadList) {
                $listId = $leadList->getId();

                // Skip if already rebuilt
                if (in_array($listId, $rebuiltLists) || !$leadList->isRebuildDue(new \DateTime())) {
                    continue;
                }

                // Process any dependent segments first (segments that are used as filters in this segment)
                if ($leadList->hasFilterTypeOf('leadlist')) {
                    $this->rebuildDependentSegments($leadList, $rebuiltLists, $batch, $max, $output, $enableTimeMeasurement, [], $excludeSegments);
                }

                // Add the current list ID to the rebuilt lists to avoid rebuilding it again
                $rebuiltLists[] = $listId;

                // Rebuild the current segment
                $this->rebuildSegment($leadList, $batch, $max, $output, $enableTimeMeasurement);
            }
        }

        $this->completeRun();

        if ($enableTimeMeasurement) {
            $totalTime = round(microtime(true) - $startTime, 2);
            $output->writeln('<fg=magenta>'.$this->translator->trans('mautic.lead.list.rebuild.total.time', ['%time%' => $totalTime]).'</>'."\n");
        }

        return Command::SUCCESS;
    }

    /**
     * @param array<int>        $rebuiltLists    List of segment IDs that have already been rebuilt
     * @param array<int>        $dependencyChain Chain of segment IDs to detect circular dependencies
     * @param array<int|string> $excludeSegments List of segment IDs to exclude from rebuilding
     *
     * @param-out array<int> $rebuiltLists Updated list of segment IDs that have been rebuilt
     */
    private function rebuildDependentSegments(
        LeadList $leadList,
        array &$rebuiltLists,
        int $batch,
        ?int $max,
        OutputInterface $output,
        bool $enableTimeMeasurement,
        array $dependencyChain = [],
        array $excludeSegments = [],
    ): void {
        // Track the current segment in our dependency chain
        $currentId         = $leadList->getId();
        $dependencyChain[] = $currentId;

        foreach ($leadList->getFilters() as $filter) {
            if ('leadlist' === $filter['type']) {
                foreach ($filter['filter'] ?? [] as $dependentListId) {
                    $dependentListId = (int) $dependentListId;

                    // Skip if already rebuilt
                    if (in_array($dependentListId, $rebuiltLists)) {
                        continue;
                    }

                    // Check for circular dependency
                    if (in_array($dependentListId, $dependencyChain)) {
                        $output->writeln(
                            '<error>'.$this->translator->trans(
                                'Circular dependency detected in segment chain: %chain%',
                                ['%chain%' => implode(' → ', array_merge($dependencyChain, [$dependentListId]))]
                            ).'</error>'
                        );
                        continue; // Skip this dependency to prevent infinite recursion
                    }

                    $dependentLeadList = $this->listModel->getEntity($dependentListId);
                    if (!$dependentLeadList) {
                        continue; // Skip if the dependent segment doesn't exist - it may have been deleted
                    }

                    if (in_array($dependentListId, $excludeSegments) || !$dependentLeadList->isRebuildDue(new \DateTime())) {
                        $this->acquireRebuildLock($dependentLeadList)?->release();
                        continue;
                    }

                    // Check if this dependent segment has its own dependencies
                    if ($dependentLeadList->hasFilterTypeOf('leadlist')) {
                        // Recursively process this segment's dependencies first, passing the current chain
                        $this->rebuildDependentSegments(
                            $dependentLeadList,
                            $rebuiltLists,
                            $batch,
                            $max,
                            $output,
                            $enableTimeMeasurement,
                            $dependencyChain,
                            $excludeSegments
                        );
                    }

                    // Now rebuild this dependent segment
                    $this->rebuildSegment($dependentLeadList, $batch, $max, $output, $enableTimeMeasurement);
                    $rebuiltLists[] = $dependentListId;
                }
            }
        }
    }

    private function rebuildSegment(LeadList $segment, int $batch, ?int $max, OutputInterface $output, bool $enableTimeMeasurement = false): void
    {
        if (!$segment->isPublished()) {
            return;
        }

        $lock = $this->acquireRebuildLock($segment);

        if (null === $lock || (null !== $segment->getRebuildIntervalMinutes() && !$this->leadListRepository->saveRebuildStartDate($segment, new \DateTime()))) {
            $lock?->release();
            $output->writeln('<comment>'.$this->translator->trans('mautic.lead.list.rebuild.started_by_another_run', ['%id%' => $segment->getId()]).'</comment>');

            return;
        }

        try {
            $this->rebuildLockedSegment($segment, $batch, $max, $output, $enableTimeMeasurement);
        } finally {
            $lock->release();
        }
    }

    /**
     * Keeps every other run away from the segment until the lock is released. Returns null, and remembers the segment,
     * when another run is rebuilding it.
     */
    private function acquireRebuildLock(LeadList $segment): ?LockInterface
    {
        $lock = $this->segmentLockFactory->createLock(self::SEGMENT_LOCK_KEY_PREFIX.$segment->getId(), $this->lockExpiration);

        if ($lock->acquire()) {
            return $lock;
        }

        $this->segmentIdsOfOtherRuns[(int) $segment->getId()] = true;

        return null;
    }

    private function rebuildLockedSegment(LeadList $segment, int $batch, ?int $max, OutputInterface $output, bool $enableTimeMeasurement): void
    {
        $output->writeln('<info>'.$this->translator->trans('mautic.lead.list.rebuild.rebuilding', ['%id%' => $segment->getId()]).'</info>');
        $lastBuiltDateBefore = $segment->getLastBuiltDate();
        $startTime           = microtime(true);
        $processed           = $this->listModel->rebuildListLeads($segment, $batch, $max, $output);
        $rebuildTime         = round(microtime(true) - $startTime, 2);

        // ListModel sets lastBuiltDate only when membership work is fully finished
        // (including runs capped by --max-contacts that still drain the queue).
        if ($segment->getLastBuiltDate() !== $lastBuiltDateBefore) {
            if (!$this->areSegmentFilterDependenciesComplete($segment)) {
                $segment->setLastBuiltDate(null);
            } else {
                $segment->setLastBuiltTime($rebuildTime);
            }

            $this->listModel->saveEntity($segment);
        }

        $output->writeln(
            '<comment>'.$this->translator->trans('mautic.lead.list.rebuild.leads_affected', ['%leads%' => $processed]).'</comment>'
        );

        if ($enableTimeMeasurement) {
            $output->writeln('<fg=cyan>'.$this->translator->trans(
                'mautic.lead.list.rebuild.contacts.time',
                ['%time%' => $rebuildTime]
            ).'</>'."\n");
        }
    }

    /**
     * A segment that filters on other segments must not be marked complete while
     * any of those dependencies still need rebuilding (e.g. after a capped run),
     * when the last rebuild of one of them did not finish, or when another run
     * was rebuilding one of them.
     */
    private function areSegmentFilterDependenciesComplete(LeadList $segment): bool
    {
        foreach ($segment->getFilters() as $filter) {
            if ('leadlist' !== $filter['type']) {
                continue;
            }

            foreach ($filter['filter'] ?? [] as $dependentListId) {
                $dependentListId = (int) $dependentListId;
                $dependentList   = $this->listModel->getEntity($dependentListId);

                if (!$dependentList instanceof LeadList) {
                    continue;
                }

                $this->leadListRepository->refreshSegment($dependentList);

                if (isset($this->segmentIdsOfOtherRuns[$dependentListId]) || $dependentList->needsRebuild()) {
                    return false;
                }

                if ($dependentList->isPublished() && !$dependentList->isLastRebuildFinished()) {
                    return false;
                }
            }
        }

        return true;
    }
}
