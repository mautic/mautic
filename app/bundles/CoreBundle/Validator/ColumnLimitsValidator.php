<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Validator;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Proxy\DefaultProxyClassNameResolver;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class ColumnLimitsValidator extends ConstraintValidator
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ColumnLimitChecker $columnLimitChecker,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!is_object($value)) {
            throw new UnexpectedTypeException($value, 'object');
        }

        if (!$constraint instanceof ColumnLimits) {
            throw new UnexpectedTypeException($constraint, ColumnLimits::class);
        }

        foreach ($this->entityManager->getClassMetadata(DefaultProxyClassNameResolver::getClass($value))->getFieldNames() as $property) {
            foreach ($this->columnLimitChecker->getEntityViolations($value, $property) as $violation) {
                $this->context->buildViolation((string) $violation->getMessage())
                    ->atPath($property)
                    ->setCode($violation->getCode())
                    ->addViolation();
            }
        }
    }
}
