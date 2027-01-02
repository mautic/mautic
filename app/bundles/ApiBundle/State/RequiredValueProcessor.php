<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Put;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Proxy\DefaultProxyClassNameResolver;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Handles a v2 API request that leaves out a value whose database column cannot be empty.
 *
 * A PUT keeps the stored value. Any other request is rejected with the names of the missing values. The database rejects
 * them too, but then the answer is error 500.
 */
#[AsDecorator(
    decorates: 'api_platform.doctrine.orm.state.persist_processor',
    priority: self::BEFORE_PUT_PROCESSOR
)]
final readonly class RequiredValueProcessor implements ProcessorInterface
{
    private const BEFORE_PUT_PROCESSOR = -5;

    public function __construct(
        private ProcessorInterface $persistProcessor,
        private EntityManagerInterface $entityManager,
        private ValidatorInterface $validator,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (is_object($data) && !$this->entityManager->getMetadataFactory()->isTransient(DefaultProxyClassNameResolver::getClass($data))) {
            $metadata      = $this->entityManager->getClassMetadata(DefaultProxyClassNameResolver::getClass($data));
            $missingFields = $this->findMissingFields($data, $metadata);

            if ($operation instanceof Put && isset($uriVariables['id'])) {
                $missingFields = $this->restoreStoredValues($missingFields, $data, $metadata, $uriVariables['id']);
            }

            $this->rejectMissingFields($missingFields);
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    /**
     * Finds the fields and links that are null in the entity, but must not be null in the database.
     *
     * @param ClassMetadata<object> $metadata
     *
     * @return string[]
     */
    private function findMissingFields(object $entity, ClassMetadata $metadata): array
    {
        return array_filter(
            [...$metadata->getFieldNames(), ...$metadata->getAssociationNames()],
            fn (string $fieldName): bool => !$metadata->isIdentifier($fieldName)
                && null === $metadata->getFieldValue($entity, $fieldName)
                && ($metadata->hasField($fieldName) ? $this->isColumnRequired($metadata, $fieldName) : $this->isLinkRequired($metadata, $fieldName))
        );
    }

    /**
     * Some types store null as a text, for example an array, so their columns take it.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function isColumnRequired(ClassMetadata $metadata, string $fieldName): bool
    {
        $platform = $this->entityManager->getConnection()->getDatabasePlatform();

        return !$metadata->isNullable($fieldName)
            && null === Type::getType((string) $metadata->getTypeOfField($fieldName))->convertToDatabaseValue(null, $platform);
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function isLinkRequired(ClassMetadata $metadata, string $fieldName): bool
    {
        return $metadata->isAssociationWithSingleJoinColumn($fieldName)
            && !($metadata->getAssociationMapping($fieldName)['joinColumns'][0]['nullable'] ?? true);
    }

    /**
     * Gives the missing fields of the incoming entity their stored values. Returns the fields that have no stored value.
     *
     * @param string[]              $missingFields
     * @param ClassMetadata<object> $metadata
     *
     * @return string[]
     */
    private function restoreStoredValues(array $missingFields, object $incomingEntity, ClassMetadata $metadata, mixed $id): array
    {
        $storedEntity = $this->entityManager->find($metadata->getName(), $id);
        if (null === $storedEntity) {
            return $missingFields;
        }

        foreach ($missingFields as $fieldName) {
            $metadata->setFieldValue($incomingEntity, $fieldName, $metadata->getFieldValue($storedEntity, $fieldName));
        }

        return [];
    }

    /**
     * @param string[] $missingFields
     */
    private function rejectMissingFields(array $missingFields): void
    {
        $context = $this->validator->startContext();
        foreach ($missingFields as $fieldName) {
            $context->atPath($fieldName)->validate(null, new NotNull(message: 'mautic.core.value.required'));
        }

        if (0 !== $context->getViolations()->count()) {
            throw new ValidationException($context->getViolations());
        }
    }
}
