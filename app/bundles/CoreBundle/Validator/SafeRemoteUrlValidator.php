<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Validator;

use Mautic\CoreBundle\DTO\AllowedRemoteDomains;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class SafeRemoteUrlValidator extends ConstraintValidator
{
    public function __construct(
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof SafeRemoteUrl) {
            throw new UnexpectedTypeException($constraint, SafeRemoteUrl::class);
        }

        if (null === $value || '' === $value) {
            return;
        }

        $allowedDomains = AllowedRemoteDomains::fromConfiguration($this->coreParametersHelper);

        if (null !== $allowedDomains && !$allowedDomains->isAllowed((string) $value)) {
            $this->context->buildViolation($constraint->message)
                ->addViolation();
        }
    }
}
