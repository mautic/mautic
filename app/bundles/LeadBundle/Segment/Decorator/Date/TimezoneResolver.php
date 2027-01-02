<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Segment\Decorator\Date;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\DateTimeHelper;

class TimezoneResolver
{
    public function __construct(
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
    }

    /**
     * @param bool $hasTimePart
     */
    public function getDefaultDate($hasTimePart): DateTimeHelper
    {
        /**
         * $hasTimePart tells us if field in a database is date or datetime
         * All datetime fields are stored in UTC
         * Date field, however, is always stored in a local time (there is no time information, so it cannot be converted to UTC).
         *
         * We will generate default date according to this. We need now as a default date (for relative intervals like "today" or "-1 day"
         *  1) in UTC for datetime fields
         *  2) in the local timezone for date fields
         *
         * For datetime fields, periods such as "today" are later moved to the local timezone to find the local midnight, and compared in UTC.
         */
        $timezone = $hasTimePart ? 'UTC' : $this->coreParametersHelper->getDefaultTimezone();

        $date = new \DateTime('now', new \DateTimeZone($timezone));

        return new DateTimeHelper($date, null, $timezone);
    }
}
