<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Validator;

use ApiPlatform\Validator\ValidatorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Gives the object of a PUT request the ID of the stored entity while it is validated.
 *
 * API Platform builds a new object without an ID from a PUT request. Checks that leave out the entity itself,
 * for example for a unique alias, would find the stored entity and take it for another one.
 */
final readonly class PutValidator implements ValidatorInterface
{
    public function __construct(
        private ValidatorInterface $validator,
        private EntityManagerInterface $entityManager,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * The ID is removed again after the validation, because Doctrine takes an unknown object with an ID for a detached entity.
     */
    public function validate(object $data, array $context = []): void
    {
        $storedEntity = $this->findStoredEntity($data);

        if (null === $storedEntity) {
            $this->validator->validate($data, $context);

            return;
        }

        $metadata = $this->entityManager->getClassMetadata($data::class);
        $metadata->setFieldValue($data, 'id', $metadata->getFieldValue($storedEntity, 'id'));

        try {
            $this->validator->validate($data, $context);
        } finally {
            $metadata->setFieldValue($data, 'id', null);
        }
    }

    /**
     * Finds the entity that a PUT request replaces, or null when there is none or when the object has an ID already.
     */
    private function findStoredEntity(object $data): ?object
    {
        $request = $this->requestStack->getCurrentRequest();

        if (!$request?->isMethod(Request::METHOD_PUT) || !$request->attributes->has('id')) {
            return null;
        }

        if ($this->entityManager->getMetadataFactory()->isTransient($data::class)) {
            return null;
        }

        $metadata = $this->entityManager->getClassMetadata($data::class);

        if (['id'] !== $metadata->getIdentifierFieldNames() || [] !== $metadata->getIdentifierValues($data)) {
            return null;
        }

        return $this->entityManager->find($data::class, $request->attributes->get('id'));
    }
}
