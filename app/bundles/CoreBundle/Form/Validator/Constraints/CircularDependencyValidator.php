<?php

namespace Mautic\CoreBundle\Form\Validator\Constraints;

use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\LeadBundle\Segment\OperatorOptions;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Throws an exception if the field alias is equal some segment filter keyword.
 * It would cause odd behavior with segment filters otherwise.
 */
final class CircularDependencyValidator extends ConstraintValidator
{
    public function __construct(
        private readonly ListModel $model,
    ) {
    }

    /**
     * @param array $filters
     */
    public function validate($filters, Constraint $constraint): void
    {
        $dependentSegmentIds = $this->getDependentSegmentIds($filters);

        $segmentId = $this->getSegmentIdFromForm();
        if (null !== $segmentId && in_array($segmentId, $dependentSegmentIds)) {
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
     * Returns the IDs of the segments that the filters use, directly or through other segments.
     *
     * @param array<int, array<string, mixed>> $filters
     *
     * @return int[]
     */
    private function getDependentSegmentIds(array $filters): array
    {
        $dependentSegmentIds = [];
        $segmentIdsToRead    = $this->reduceToSegmentIds($filters);

        while ([] !== $segmentIdsToRead) {
            $segmentId = (int) array_pop($segmentIdsToRead);

            if (in_array($segmentId, $dependentSegmentIds, true)) {
                continue;
            }

            $dependentSegmentIds[] = $segmentId;
            $segmentFilters        = $this->model->getEntity($segmentId)?->getFilters() ?? [];
            $segmentIdsToRead      = array_merge($segmentIdsToRead, $this->reduceToSegmentIds($segmentFilters));
        }

        return $dependentSegmentIds;
    }
}
