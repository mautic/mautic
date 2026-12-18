<?php

namespace Mautic\ReportBundle\Event;

use Mautic\CoreBundle\Doctrine\Query\QueryBuilder;
use Mautic\ReportBundle\Entity\Report;

final class ReportQueryEvent extends AbstractReportEvent
{
    private readonly int $totalResults;

    public function __construct(
        Report $report,
        private QueryBuilder $query,
        int|string $totalResults,
        private readonly array $options,
    ) {
        $this->context      = $report->getSource();
        $this->report       = $report;
        $this->totalResults = (int) $totalResults;
    }

    public function getQuery(): QueryBuilder
    {
        return $this->query;
    }

    public function setQuery(QueryBuilder $query): void
    {
        $this->query = $query;
    }

    public function getOptions(): array
    {
        return $this->options;
    }

    public function getTotalResults(): int
    {
        return $this->totalResults;
    }
}
