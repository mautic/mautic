<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Validator\Constraints;

use Symfony\Component\Validator\Constraint;

/**
 * Rejects a new or shorter rebuild interval of a segment whose last rebuild took more than a tenth of it.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class RebuildIntervalFitsBuildTime extends Constraint
{
    public string $message = 'mautic.lead.list.rebuild_interval.too_short';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
