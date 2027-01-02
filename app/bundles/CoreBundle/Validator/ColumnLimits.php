<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Makes sure that every text and whole number of an entity fits in its database column. Only for entities that are saved
 * without a form, because the forms check their fields themselves.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ColumnLimits extends Constraint
{
    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
