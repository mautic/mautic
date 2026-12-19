<?php

declare(strict_types=1);

namespace Mautic\ReportBundle;

/**
 * Events available for ReportBundle.
 */
final class ReportEvents
{
    /**
     * The mautic.report_on_generate event is dispatched when generating a report to build the base query.
     *
     * The event listener receives a Mautic\ReportBundle\Event\ReportGeneratorEvent instance.
     */
    public const string REPORT_ON_GENERATE = 'mautic.report_on_generate';
}
