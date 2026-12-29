<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Model;

use Doctrine\DBAL\Exception as DBALException;
use Doctrine\ORM\OptimisticLockException;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Entity\LeadEventLogRepository;
use Mautic\CampaignBundle\Entity\Summary;
use Mautic\CampaignBundle\Entity\SummaryRepository;
use Mautic\CoreBundle\Helper\ProgressBarHelper;
use Mautic\CoreBundle\Model\AbstractCommonModel;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends AbstractCommonModel<Summary>
 */
class SummaryModel extends AbstractCommonModel
{
    private LeadEventLogRepository $leadEventLogRepository;

    private SummaryRepository $summaryRepository;

    #[Required]
    public function autowireSummaryModel(
        SummaryRepository $summaryRepository,
        LeadEventLogRepository $leadEventLogRepository,
    ): void {
        $this->summaryRepository = $summaryRepository;
        $this->leadEventLogRepository = $leadEventLogRepository;
    }

    private array $logData = [];

    /**
     * Collapse Event Log entities into insert/update queries for the campaign summary.
     */
    public function updateSummary(iterable $logs): void
    {
        /** @var LeadEventLog $log */
        foreach ($logs as $log) {
            if (!$log->getDateTriggered()) {
                // This shouldn't normally happen but it's possible to have a log without a date triggered
                // as it is a nullable field and it can be created without date triggered for example via API.
                continue;
            }

            $campaign = $log->getCampaign();
            $event    = $log->getEvent();
            $hour     = $this->getHour($log->getDateTriggered());
            $this->queueHour($campaign->getId(), $event->getId(), $hour);

            // A scheduled log leaves the hour it was created in when it is executed, and its event when that is redirected.
            // It may have been the last log there.
            $previousEvent = $log->getPreviousEvent() ?? $event;
            $previousHour  = $this->getHour($log->getPreviousDateTriggered() ?? $log->getDateTriggered());
            if ($previousEvent !== $event) {
                $this->queueHour($previousEvent->getCampaign()->getId(), $previousEvent->getId(), $previousHour, true);
            }
            if ($previousHour !== $hour) {
                // This includes a redirected log, which may have been saved with its new event before it was executed.
                $this->queueHour($campaign->getId(), $event->getId(), $previousHour, true);
            }
        }

        if (count($this->logData) >= 100) {
            $this->persistSummaries();
        }
    }

    public function getRepository(): SummaryRepository
    {
        return $this->summaryRepository;
    }

    public function getPermissionBase(): string
    {
        return 'campaign:campaigns';
    }

    /**
     * Summarize all of history.
     *
     * @throws DBALException
     */
    public function summarize(OutputInterface $output, int $hoursPerBatch = 1, ?int $maxHours = null, bool $rebuild = false): void
    {
        $start = null;

        if (!$rebuild) {
            $start = $this->summaryRepository->getOldestTriggeredDate();
        }

        // Start with the current hour.
        $start ??= new \DateTime('+1 hour');
        $start->setTimestamp($start->getTimestamp() - ($start->getTimestamp() % 3600));
        $end = $this->leadEventLogRepository->getOldestTriggeredDate();

        if (!$end) {
            $output->writeln('There are no records in the campaign lead event log table. Nothing to summarize.');

            return;
        }

        $end       = $end->setTimestamp($end->getTimestamp() - ($end->getTimestamp() % 3600));
        $startedAt = new \DateTime();
        $output->writeln('<comment>Started at: '.$startedAt->format('Y-m-d H:i:s').'</comment>');

        if ($end <= $start) {
            $hours = ($end->diff($start)->days * 24) + $end->diff($start)->h;

            if ($maxHours && $hours > $maxHours) {
                $end = clone $start;
                $end = $end->sub(new \DateInterval('PT'.$maxHours.'H'));
            }

            $progressBar = ProgressBarHelper::init($output, $hours);
            $progressBar->start();

            $interval = new \DateInterval('PT'.$hoursPerBatch.'H');
            $dateFrom = clone $start;
            $dateTo   = (clone $start)->modify('-1 second');

            do {
                $dateFrom          = $dateFrom->sub($interval);
                $dateFromFormatted = $dateFrom->format('Y-m-d H:i:s');
                $dateToFormatted   = $dateTo->format('Y-m-d H:i:s');
                $output->write("\t".$dateFromFormatted.' - '.$dateToFormatted);
                $this->summaryRepository->summarize($dateFrom, $dateTo);
                $progressBar->advance($hoursPerBatch);
                $dateTo = $dateTo->sub($interval);
            } while ($end < $dateFrom);

            $progressBar->finish();

            $output->writeln("\n".'<info>Updating summary for log counts processed</info>');
        }

        $this->outputProcessTime($startedAt, $output);
    }

    public function getCampaignLeadEventLogRepository(): LeadEventLogRepository
    {
        return $this->leadEventLogRepository;
    }

    /**
     * Update the summaries of the affected hours. The events have already been executed, so a failure is only logged
     * and must not replace their result or stop their children. The hours that are left are kept for the next update.
     */
    public function persistSummaries(): void
    {
        try {
            foreach ($this->logData as $key => $log) {
                $this->summaryRepository->summarize($log['dateFrom'], $log['dateTo'], $log['campaignId'], $log['eventId']);
                if ($log['mayBeEmpty']) {
                    $this->summaryRepository->deleteWithoutLogs($log['dateFrom'], $log['dateTo'], $log['campaignId'], $log['eventId']);
                }

                unset($this->logData[$key]);
            }
        } catch (DBALException|OptimisticLockException $exception) {
            try {
                $this->logger->error('CAMPAIGN: Could not update the campaign summary: '.$exception->getMessage());
            } catch (\Throwable) {
                // Not being able to write to the log must not stop the events either
            }
        }
    }

    private function queueHour(int $campaignId, int $eventId, int $timestamp, bool $mayBeEmpty = false): void
    {
        $dateFrom = (new \DateTime())->setTimestamp($timestamp);
        $key      = $campaignId.'.'.$eventId.'.'.$timestamp;

        $this->logData[$key] = [
            'campaignId' => $campaignId,
            'eventId'    => $eventId,
            'dateFrom'   => $dateFrom,
            'dateTo'     => (clone $dateFrom)->modify('+1 hour -1 second'),
            'mayBeEmpty' => $mayBeEmpty || ($this->logData[$key]['mayBeEmpty'] ?? false),
        ];
    }

    private function getHour(\DateTimeInterface $dateTime): int
    {
        $timestamp = $dateTime->getTimestamp();

        return $timestamp - ($timestamp % 3600);
    }

    private function outputProcessTime(\DateTime $startedAt, OutputInterface $output): void
    {
        $endedAt = new \DateTime();
        $output->writeln("\n".'<comment>Ended at: '.$endedAt->format('Y-m-d H:i:s').'</comment>');
        $completedInterval = $startedAt->diff($endedAt);
        $output->writeln('<info>Summary completed in: '.$completedInterval->format('%H:%I:%S').'</info>');
    }
}
