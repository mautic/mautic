<?php

declare(strict_types=1);

namespace Mautic\ReportBundle\Scheduler;

interface SchedulerInterface
{
    public function isScheduled(): bool;

    public function isScheduledNow(): bool;

    public function isScheduledDaily(): bool;

    public function isScheduledWeekly(): bool;

    public function isScheduledMonthly(): bool;

    public function isScheduledWeekDays(): bool;

    public function getScheduleDay(): ?string;

    public function getScheduleMonthFrequency(): ?string;
}
