<?php

namespace Mautic\LeadBundle\Segment\Decorator\Date\Other;

use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\LeadBundle\Segment\ContactSegmentFilterCrate;
use Mautic\LeadBundle\Segment\Decorator\Date\DateOptionParameters;
use Mautic\LeadBundle\Segment\Decorator\Date\UtcRangeTrait;
use Mautic\LeadBundle\Segment\Decorator\DateDecorator;
use Mautic\LeadBundle\Segment\Decorator\FilterDecoratorInterface;
use Mautic\LeadBundle\Segment\Decorator\ParseDateFilterValueTrait;
use Mautic\LeadBundle\Segment\OperatorOptions;

final class DateRelativeInterval implements FilterDecoratorInterface
{
    use ParseDateFilterValueTrait;
    use UtcRangeTrait;

    /**
     * @param string $originalValue
     */
    public function __construct(
        private readonly DateDecorator $dateDecorator,
        private $originalValue,
        private readonly DateOptionParameters $dateOptionParameters,
    ) {
    }

    /**
     * @return string|null
     */
    public function getField(ContactSegmentFilterCrate $contactSegmentFilterCrate)
    {
        return $this->dateDecorator->getField($contactSegmentFilterCrate);
    }

    public function getTable(ContactSegmentFilterCrate $contactSegmentFilterCrate): string
    {
        return $this->dateDecorator->getTable($contactSegmentFilterCrate);
    }

    /**
     * @return string
     */
    public function getOperator(ContactSegmentFilterCrate $contactSegmentFilterCrate)
    {
        if ('=' === $contactSegmentFilterCrate->getOperator()) {
            return $contactSegmentFilterCrate->hasTimeParts() ? 'between' : 'like';
        }
        if ('!=' === $contactSegmentFilterCrate->getOperator()) {
            return $contactSegmentFilterCrate->hasTimeParts() ? 'notBetween' : 'notLike';
        }
        if (in_array($contactSegmentFilterCrate->getOperator(), [OperatorOptions::IN_LAST, OperatorOptions::IN_NEXT], true)) {
            return 'between';
        }

        return $this->dateDecorator->getOperator($contactSegmentFilterCrate);
    }

    /**
     * @param array|string $argument
     */
    public function getParameterHolder(ContactSegmentFilterCrate $contactSegmentFilterCrate, $argument): string|array
    {
        return $this->dateDecorator->getParameterHolder($contactSegmentFilterCrate, $argument);
    }

    public function getParameterValue(ContactSegmentFilterCrate $contactSegmentFilterCrate): mixed
    {
        $filterOperator = $contactSegmentFilterCrate->getOperator();
        $interval       = $this->parseDateFilterValue($this->originalValue, $filterOperator);
        $hasTimeParts   = $contactSegmentFilterCrate->hasTimeParts();

        if (OperatorOptions::IN_LAST === $filterOperator) {
            return [$this->getDayRange($interval, $hasTimeParts)[0], $this->getDayRange('today', $hasTimeParts)[1]];
        }
        if (OperatorOptions::IN_NEXT === $filterOperator) {
            return [$this->getDayRange('today', $hasTimeParts)[0], $this->getDayRange($interval, $hasTimeParts)[1]];
        }
        if ($hasTimeParts && $this->dateOptionParameters->isBetweenRequired()) {
            return $this->getDayRange($interval, $hasTimeParts);
        }

        $date = $this->dateOptionParameters->getDefaultDate();
        $date->modify($interval);

        $operator = $this->getOperator($contactSegmentFilterCrate);
        $format   = 'Y-m-d';

        $isLikeOperator = 'like' === $operator || 'notLike' === $operator;
        if (!$isLikeOperator && $hasTimeParts) {
            $format .= ' H:i:s';
        }
        if ($isLikeOperator) {
            $format .= '%';
        }
        if (!$hasTimeParts && 'gt' === $operator) {
            $format .= ' 23:59:59';
        }

        return $date->getString($format);
    }

    /**
     * Returns the first and the last second of a local day, in UTC for a date and time field and in local time for a date field.
     *
     * @param string $interval     the time between now and the day, such as "today" or "-3 days"
     * @param bool   $hasTimeParts whether the field is a date and time field
     *
     * @return array{string, string}
     */
    private function getDayRange(string $interval, bool $hasTimeParts): array
    {
        $localMidnight = new DateTimeHelper($this->dateOptionParameters->getDefaultDate()->getLocalDateTime());
        $localMidnight->modify($interval);
        $localMidnight->modify('midnight');

        if ($hasTimeParts) {
            return $this->getUtcRange($localMidnight, '+1 day');
        }

        return [$localMidnight->getString('Y-m-d 00:00:00'), $localMidnight->getString('Y-m-d 23:59:59')];
    }

    public function getQueryType(ContactSegmentFilterCrate $contactSegmentFilterCrate): string
    {
        return $this->dateDecorator->getQueryType($contactSegmentFilterCrate);
    }

    public function getAggregateFunc(ContactSegmentFilterCrate $contactSegmentFilterCrate): string|bool
    {
        return $this->dateDecorator->getAggregateFunc($contactSegmentFilterCrate);
    }

    public function getWhere(ContactSegmentFilterCrate $contactSegmentFilterCrate): CompositeExpression|string|null
    {
        return $this->dateDecorator->getWhere($contactSegmentFilterCrate);
    }
}
