<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Segment\Decorator\Date;

use Mautic\CoreBundle\Helper\DateTimeHelper;

trait UtcRangeTrait
{
    /**
     * Returns the first and the last second of a period in UTC.
     *
     * @param DateTimeHelper $periodStart the local midnight at the start of the period
     * @param string         $length      the length of the period in whole days, such as "+1 day" or "+1 month"
     *
     * @return array{string, string}
     */
    private function getUtcRange(DateTimeHelper $periodStart, string $length): array
    {
        $firstSecond = $periodStart->toUtcString(DateTimeHelper::FORMAT_DB);
        $periodStart->modify($length.' midnight');
        $lastSecond = $periodStart->getUtcDateTime()->modify('-1 second')->format(DateTimeHelper::FORMAT_DB);

        return [$firstSecond, $lastSecond];
    }
}
