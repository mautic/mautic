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
            $storedEmail = isset($uriVariables['id']) ? $this->entityManager->find(Email::class, $uriVariables['id']) : null;

            foreach ($this->getAddedOrChangedVariants($data, $storedEmail) as $variant) {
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
     * @param Email      $email       the email with the values of the request
     * @param Email|null $storedEmail the stored email that a PUT replaces, the same object for a PATCH, null for a POST
     *
     * @return Email[]
     */
    private function getAddedOrChangedVariants(Email $email, ?Email $storedEmail): array
    {
        $emails          = [$email];
        $changedVariants = [];

        for ($position = 0; isset($emails[$position]); ++$position) {
            $parent         = $emails[$position];
            $storedVariants = $this->getStoredVariants($parent === $email ? $storedEmail : $parent);

            foreach ($parent->getVariantChildren() as $variant) {
                if (!in_array($variant, $storedVariants, true) || $this->isChanged($variant)) {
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
     * Get the variants that an email has in the database, without the ones that the request adds. A new email has none.
     *
     * @return Email[]
     */
    private function getStoredVariants(?Email $email): array
    {
        $variants = $email?->getVariantChildren();

        if (!$variants instanceof PersistentCollection) {
            return [];
        }

        $variants->initialize();

        return $variants->getSnapshot();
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
