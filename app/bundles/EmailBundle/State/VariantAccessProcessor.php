<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Mautic\EmailBundle\Entity\Email;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Checks that the user may create or edit every variant that a request adds to an email or changes.
 *
 * The security of an operation checks only the email in the address of the request, but the variants in the body are saved with it.
 */
final readonly class VariantAccessProcessor implements ProcessorInterface
{
    public function __construct(
        private ProcessorInterface $persistProcessor,
        private EntityManagerInterface $entityManager,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * Save an email after a check of the variants in the request.
     *
     * @throws AccessDeniedException when the user may not create or edit one of them
     */
    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof Email) {
            foreach ($this->getAddedOrChangedVariants($data) as $variant) {
                if (!$this->isAllowed($variant)) {
                    throw new AccessDeniedException();
                }
            }
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    /**
     * Get the variants that the request adds or changes, also those below another variant.
     *
     * @return Email[]
     */
    private function getAddedOrChangedVariants(Email $email): array
    {
        $emails          = [$email];
        $changedVariants = [];

        for ($position = 0; isset($emails[$position]); ++$position) {
            $variants      = $emails[$position]->getVariantChildren();
            $addedVariants = $variants instanceof PersistentCollection ? $variants->getInsertDiff() : $variants->getValues();

            foreach ($variants as $variant) {
                if (in_array($variant, $addedVariants, true) || $this->isChanged($variant)) {
                    $changedVariants[] = $variant;
                }

                if (!in_array($variant, $emails, true)) {
                    $emails[] = $variant;
                }
            }
        }

        return $changedVariants;
    }

    /**
     * Check whether an email differs from the stored one.
     */
    private function isChanged(Email $email): bool
    {
        $metadata = $this->entityManager->getClassMetadata(Email::class);

        foreach ($this->entityManager->getUnitOfWork()->getOriginalEntityData($email) as $fieldName => $storedValue) {
            if (!$metadata->hasField($fieldName) && !$metadata->hasAssociation($fieldName)) {
                continue;
            }

            $value = $metadata->getFieldValue($email, $fieldName);

            if ($value !== $storedValue || ($value instanceof PersistentCollection && $value->isDirty())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether the user may edit a stored variant, or create a new one.
     */
    private function isAllowed(Email $variant): bool
    {
        return $this->entityManager->contains($variant)
            ? $this->authorizationChecker->isGranted('email:emails:editother', $variant)
            : $this->authorizationChecker->isGranted('email:emails:create');
    }
}
