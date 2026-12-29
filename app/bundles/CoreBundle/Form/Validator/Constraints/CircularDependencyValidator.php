<?php

namespace Mautic\CoreBundle\Form\Validator\Constraints;

use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadListRepository;
use Mautic\LeadBundle\Segment\OperatorOptions;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Adds a violation if the filters of a segment use that same segment, directly or through other segments.
 */
final class CircularDependencyValidator extends ConstraintValidator
{
    public function __construct(
        private readonly LeadListRepository $leadListRepository,
    ) {
    }

    /**
     * @param array $filters
     */
    public function validate($filters, Constraint $constraint): void
    {
        $segmentId = $this->getSegmentIdFromForm();
        if (null !== $segmentId && $this->isSegmentUsed($segmentId, $filters)) {
            $this->context->addViolation($constraint->message);
        }
    }

    /**
     * Returns null for a new segment. No other segment can use it yet, so it cannot be part of a circle.
     */
    private function getSegmentIdFromForm(): ?int
    {
        $form    = $this->context->getRoot();
        $segment = $form instanceof FormInterface ? $form->getData() : null;

        return $segment instanceof LeadList ? $segment->getId() : null;
    }

    private function reduceToSegmentIds(array $filters): array
    {
        $segmentFilters = array_filter($filters, fn (array $filter): bool => 'leadlist' === $filter['type']
            && in_array($filter['operator'], [OperatorOptions::INCLUDING_ANY, OperatorOptions::EXCLUDING_ANY, OperatorOptions::EXCLUDING_ALL, OperatorOptions::INCLUDING_ALL]));

        $segentIdsInFilter = array_map(function (array $filter) {
            $bcValue = $filter['filter'] ?? [];

            return $filter['properties']['filter'] ?? $bcValue;
        }, $segmentFilters);

        return $this->flatten($segentIdsInFilter);
    }

    private function flatten(array $array): array
    {
        return array_unique(array_reduce($array, array_merge(...), []));
    }

    /**
     * Checks whether the filters use the segment, directly or through other segments. The filters can still name a deleted segment, which uses nothing.
     *
     * @param array<int, array<string, mixed>> $filters
     */
    private function isSegmentUsed(int $segmentId, array $filters): bool
    {
        $visitedSegmentIds = [];
        $segmentIdsToRead  = $this->reduceToSegmentIds($filters);

        while ([] !== $segmentIdsToRead) {
            $usedSegmentId = (int) array_pop($segmentIdsToRead);

            if ($usedSegmentId === $segmentId) {
                return true;
            }

            if (isset($visitedSegmentIds[$usedSegmentId])) {
                continue;
            }

            $visitedSegmentIds[$usedSegmentId] = true;
            $usedSegment                       = $this->leadListRepository->findOneBy(['id' => $usedSegmentId, 'deleted' => null]);

            if ($usedSegment instanceof LeadList) {
                $segmentIdsToRead = array_merge($segmentIdsToRead, $this->reduceToSegmentIds($usedSegment->getFilters()));
            }
        }

        return false;
    }
}
