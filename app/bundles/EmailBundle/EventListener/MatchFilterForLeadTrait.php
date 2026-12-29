<?php

namespace Mautic\EmailBundle\EventListener;

use Mautic\LeadBundle\Entity\LeadListRepository;
use Mautic\LeadBundle\Event\ContactFilterMatchEvent;
use Mautic\LeadBundle\Exception\OperatorsNotFoundException;
use Mautic\LeadBundle\Helper\FormFieldHelper;
use Mautic\LeadBundle\Segment\OperatorOptions;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

trait MatchFilterForLeadTrait
{
    private readonly EventDispatcherInterface $dispatcher;

    private readonly LeadListRepository $segmentRepository;

    /**
     * @param array<int, array<string, mixed>> $filter
     * @param array<string, mixed>             $lead
     */
    protected function matchFilterForLead(array $filter, array $lead): bool
    {
        if (empty($lead['id'])) {
            // Lead in generated for preview with faked data
            return false;
        }
        $groups   = [];
        $groupNum = 0;

        foreach ($filter as $data) {
            $isCompanyField = (str_starts_with((string) $data['field'], 'company') && 'company' !== $data['field']);
            $primaryCompany = ($isCompanyField && !empty($lead['companies'])) ? $lead['companies'][0] : null;

            /*
             * Split the filters into groups based on the glue.
             * The first filter and any filters whose glue is
             * "or" will start a new group.
             */
            if (0 === $groupNum || 'or' === $data['glue']) {
                ++$groupNum;
                $groups[$groupNum] = null;
            }

            /*
             * If the group has been marked as false, there
             * is no need to continue checking the others
             * in the group.
             */
            if (false === $groups[$groupNum]) {
                continue;
            }

            /*
             * If we are checking the first filter in a group
             * assume that the group will not match.
             */
            $groups[$groupNum] ??= false;

            if ($this->dispatcher->hasListeners(ContactFilterMatchEvent::class)) {
                $event = $this->dispatcher->dispatch(new ContactFilterMatchEvent($data, $lead));
                if ($event->isEvaluated()) {
                    $groups[$groupNum] = $event->isMatched();
                    continue;
                }
            }

            if ('leadlist' === $data['type']) {
                $groups[$groupNum] = $this->isContactSegmentRelationshipValid((int) $lead['id'], $data['operator'], $data['filter']);
                continue;
            }

            // A filter without a value to check (no primary company, field not in the contact data) does not match
            if ($isCompanyField) {
                if (empty($primaryCompany)) {
                    $groups[$groupNum] = false;
                    continue;
                }
            } else {
                if (!array_key_exists($data['field'] ?? '', $lead)) {
                    $groups[$groupNum] = false;
                    continue;
                }
            }

            $leadVal   = ($isCompanyField ? $primaryCompany[$data['field']] : $lead[$data['field']]);
            $filterVal = $data['filter'];

            switch ($data['type']) {
                case 'boolean':
                    if (null !== $leadVal) {
                        $leadVal = (bool) $leadVal;
                    }

                    if (null !== $filterVal) {
                        $filterVal = (bool) $filterVal;
                    }
                    break;
                case 'datetime':
                case 'time':
                    $leadValCount   = substr_count($leadVal, ':');
                    $filterValCount = substr_count($filterVal, ':');

                    if (2 === $leadValCount && 1 === $filterValCount) {
                        $filterVal .= ':00';
                    }
                    break;
                case 'tags':
                case 'select':
                case 'multiselect':
                    if (null !== $leadVal && !is_array($leadVal)) {
                        $leadVal = explode('|', $leadVal);
                    }
                    if (null !== $filterVal && !is_array($filterVal)) {
                        $filterVal = explode('|', $filterVal);
                    }
                    break;
                case 'number':
                    // Keep NULL as NULL so it is not conflated with 0, the way SQL treats it for segments.
                    $leadVal   = (null === $leadVal || '' === $leadVal) ? null : (float) $leadVal;
                    $filterVal = (float) $filterVal;
                    break;
                case 'region':
                    $regionChoices = FormFieldHelper::getRegionChoices();
                    $regions       = [];
                    $currentIndex  = is_array($filterVal) ? 1 : 0; // The index starts at 0 for single value, 1 for array

                    foreach ($regionChoices as $countryRegions) {
                        foreach ($countryRegions as $region) {
                            $regions[$currentIndex] = $region;
                            ++$currentIndex;
                        }
                    }

                    if (is_numeric($filterVal) && isset($regions[$filterVal])) {
                        $filterVal = $regions[$filterVal];
                    }

                    if (is_array($filterVal)) {
                        foreach ($filterVal as $key => $value) {
                            if (is_numeric($value) && isset($regions[$value])) {
                                $filterVal[$key] = $regions[$value];
                            }
                        }
                    }
                    break;
            }

            switch ($data['operator']) {
                case '=':
                    if ('number' === $data['type'] && null === $leadVal) {
                        // SQL equality never matches NULL, but PHP's null == 0.0 does.
                        $groups[$groupNum] = false;
                    } elseif ('boolean' === $data['type']) {
                        $groups[$groupNum] = $leadVal === $filterVal;
                    } else {
                        $groups[$groupNum] = $leadVal == $filterVal;
                    }
                    break;
                case '!=':
                    if ('number' === $data['type'] && null === $leadVal) {
                        // The segment neq handler ORs in IS NULL, so NULL always matches.
                        $groups[$groupNum] = true;
                    } elseif ('boolean' === $data['type']) {
                        $groups[$groupNum] = $leadVal !== $filterVal;
                    } else {
                        $groups[$groupNum] = $leadVal != $filterVal;
                    }
                    break;
                case 'gt':
                    // SQL comparisons against NULL never match.
                    $groups[$groupNum] = null !== $leadVal && $leadVal > $filterVal;
                    break;
                case 'gte':
                    $groups[$groupNum] = null !== $leadVal && $leadVal >= $filterVal;
                    break;
                case 'lt':
                    $groups[$groupNum] = null !== $leadVal && $leadVal < $filterVal;
                    break;
                case 'lte':
                    $groups[$groupNum] = null !== $leadVal && $leadVal <= $filterVal;
                    break;
                case 'empty':
                    $groups[$groupNum] = $this->isLeadValueEmpty($leadVal, $data['type']);
                    break;
                case '!empty':
                    $groups[$groupNum] = !$this->isLeadValueEmpty($leadVal, $data['type']);
                    break;
                case 'like':
                    $filterVal         = str_replace(['.', '*', '%'], ['\.', '\*', '.*'], $filterVal);
                    $groups[$groupNum] = 1 === preg_match('/'.$filterVal.'/', $leadVal);
                    break;
                case '!like':
                    $filterVal         = str_replace(['.', '*'], ['\.', '\*'], $filterVal);
                    $filterVal         = str_replace('%', '.*', $filterVal);
                    $groups[$groupNum] = 1 !== preg_match('/'.$filterVal.'/', $leadVal);
                    break;

                case OperatorOptions::INCLUDING_ANY:
                    $groups[$groupNum] = $this->checkLeadValueIsInFilter($leadVal, $filterVal, false);
                    break;
                case OperatorOptions::EXCLUDING_ANY:
                    $groups[$groupNum] = $this->checkLeadValueIsInFilter($leadVal, $filterVal, true);
                    break;
                case OperatorOptions::INCLUDING_ALL:
                    $groups[$groupNum] = $this->checkAllLeadValuesAreInFilter($leadVal, $filterVal, false);
                    break;
                case OperatorOptions::EXCLUDING_ALL:
                    $groups[$groupNum] = $this->checkAllLeadValuesAreInFilter($leadVal, $filterVal, true);
                    break;
                case 'regexp':
                    $groups[$groupNum] = 1 === preg_match('/'.$filterVal.'/i', $leadVal);
                    break;
                case '!regexp':
                    $groups[$groupNum] = 1 !== preg_match('/'.$filterVal.'/i', $leadVal);
                    break;
                case 'startsWith':
                    $groups[$groupNum] = str_starts_with($leadVal, $filterVal);
                    break;
                case 'endsWith':
                    $endOfString       = substr($leadVal, strlen($leadVal) - strlen($filterVal));
                    $groups[$groupNum] = 0 === strcmp($endOfString, $filterVal);
                    break;
                case 'contains':
                    $groups[$groupNum] = str_contains((string) $leadVal, (string) $filterVal);
                    break;
                default:
                    throw new OperatorsNotFoundException('Operator is not defined or invalid operator found.');
            }
        }

        return in_array(true, $groups);
    }

    /**
     * @param mixed[]|string|int|float|bool|null $leadVal
     */
    private function isLeadValueEmpty(array|string|int|float|bool|null $leadVal, ?string $type): bool
    {
        if (null === $leadVal || [] === $leadVal) {
            return true;
        }

        // 0 is a valid value for a numeric field, not an empty one.
        if ('number' === $type) {
            return '' === $leadVal;
        }

        return empty($leadVal);
    }

    /**
     * @param mixed[]|string|int|float|bool|null $leadVal
     * @param mixed[]|string|int|float|bool|null $filterVal
     */
    private function checkLeadValueIsInFilter(array|string|int|float|bool|null $leadVal, array|string|int|float|bool|null $filterVal, bool $defaultFlag): bool
    {
        $leadVal    = !is_array($leadVal) ? [$leadVal] : $leadVal;
        $filterVal  = !is_array($filterVal) ? [$filterVal] : $filterVal;
        $retFlag    = $defaultFlag;
        foreach ($leadVal as $v) {
            if (in_array($v, $filterVal)) {
                $retFlag = !$defaultFlag;
                // Break once we find a match
                break;
            }
        }

        return $retFlag;
    }

    /**
     * @param mixed[]|string|int|float|bool|null $leadVal
     * @param mixed[]|string|int|float|bool|null $filterVal
     */
    private function checkAllLeadValuesAreInFilter(array|string|int|float|bool|null $leadVal, array|string|int|float|bool|null $filterVal, bool $defaultFlag): bool
    {
        $leadVal       = !is_array($leadVal) ? [$leadVal] : $leadVal;
        $filterVal     = !is_array($filterVal) ? [$filterVal] : $filterVal;
        $valuesMatched = 0;

        foreach ($leadVal as $value) {
            if (in_array($value, $filterVal)) {
                ++$valuesMatched;
            }
        }

        return $valuesMatched === count($filterVal) ? !$defaultFlag : $defaultFlag;
    }

    /**
     * @param string $operator   empty, !empty, in, !in
     * @param int[]  $segmentIds
     */
    private function isContactSegmentRelationshipValid(int $contactId, string $operator, ?array $segmentIds = null): bool
    {
        return match ($operator) {
            OperatorOptions::EMPTY         => $this->segmentRepository->isNotContactInAnySegment($contactId), // Contact is not in any segment
            OperatorOptions::NOT_EMPTY     => $this->segmentRepository->isContactInAnySegment($contactId), // Contact is in any segment
            OperatorOptions::INCLUDING_ANY => $this->segmentRepository->isContactInSegments($contactId, $segmentIds), // Contact is in one of the segment provided in $segmentsIds
            OperatorOptions::EXCLUDING_ANY => $this->segmentRepository->isNotContactInSegments($contactId, $segmentIds), // Contact is not in some segments provided in $segmentsIds
            OperatorOptions::INCLUDING_ALL => $this->segmentRepository->isContactInAllSegments($contactId, $segmentIds), // Contact is in all segments provided in $segmentsIds
            OperatorOptions::EXCLUDING_ALL => $this->segmentRepository->isNotContactInAllSegments($contactId, $segmentIds), // Contact is not in all segments provided in $segmentsIds
            default                        => throw new \InvalidArgumentException(sprintf("Unexpected operator '%s'", $operator)),
        };
    }
}
