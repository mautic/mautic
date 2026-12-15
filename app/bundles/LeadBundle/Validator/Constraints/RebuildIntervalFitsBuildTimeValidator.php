<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Validator\Constraints;

use Mautic\LeadBundle\Entity\LeadList;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

final class RebuildIntervalFitsBuildTimeValidator extends ConstraintValidator
{
    private const int INTERVAL_TO_BUILD_TIME_RATIO = 10;

    /**
     * Checks only an interval that is new or shorter than the stored one, so a segment that became slow can still be
     * saved. The longest interval is always allowed.
     */
    public function validate(mixed $segment, Constraint $constraint): void
    {
        if (!$constraint instanceof RebuildIntervalFitsBuildTime) {
            throw new UnexpectedTypeException($constraint, RebuildIntervalFitsBuildTime::class);
        }

        if (!$segment instanceof LeadList) {
            throw new UnexpectedValueException($segment, LeadList::class);
        }

        [$storedMinutes, $newMinutes] = $segment->getChanges()['rebuildIntervalMinutes'] ?? [null, null];
        $buildSeconds                 = $segment->getLastBuiltTime();

        if (null === $newMinutes || null === $buildSeconds || (null !== $storedMinutes && $newMinutes > $storedMinutes)) {
            return;
        }

        $shortestMinutes = min(LeadList::MAX_REBUILD_INTERVAL_MINUTES, (int) ceil($buildSeconds * self::INTERVAL_TO_BUILD_TIME_RATIO / 60));

        if ($newMinutes >= $shortestMinutes) {
            return;
        }

        $this->context->buildViolation($constraint->message)
            ->setParameter('%seconds%', (string) round($buildSeconds))
            ->setParameter('%minutes%', (string) $shortestMinutes)
            ->atPath('rebuildIntervalMinutes')
            ->setCode((string) Response::HTTP_UNPROCESSABLE_ENTITY)
            ->addViolation();
    }
}
