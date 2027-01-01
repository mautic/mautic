<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Validator;

use ApiPlatform\Validator\Exception\ValidationException;
use ApiPlatform\Validator\ValidatorInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Proxy\DefaultProxyClassNameResolver;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface as SymfonyValidatorInterface;

/**
 * Rejects the texts and numbers of a v2 API request that are too big for their database column. The database rejects them
 * too, but then the answer is error 500.
 */
#[AsDecorator(decorates: 'api_platform.validator')]
final readonly class ColumnLimitValidator implements ValidatorInterface
{
    private const DEFAULT_TEXT_LENGTH = 255;

    private const GUID_LENGTH = 36;

    private const MIN_INTEGER = -2147483648;

    private const MAX_INTEGER = 2147483647;

    public function __construct(
        private ValidatorInterface $apiValidator,
        private SymfonyValidatorInterface $validator,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function validate(object $data, array $context = []): void
    {
        $this->apiValidator->validate($data, $context);

        $class = DefaultProxyClassNameResolver::getClass($data);
        if ($this->entityManager->getMetadataFactory()->isTransient($class)) {
            return;
        }

        $violations = $this->getColumnViolations($data, $this->entityManager->getClassMetadata($class));
        if (0 !== $violations->count()) {
            throw new ValidationException($violations);
        }
    }

    /**
     * Checks only the values that differ from the stored ones.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function getColumnViolations(object $entity, ClassMetadata $metadata): ConstraintViolationListInterface
    {
        $storedValues = $this->entityManager->getUnitOfWork()->getOriginalEntityData($entity);
        $context      = $this->validator->startContext();

        foreach ($metadata->getFieldNames() as $fieldName) {
            $value = $metadata->getFieldValue($entity, $fieldName);
            if (!is_scalar($value) || $value === ($storedValues[$fieldName] ?? null)) {
                continue;
            }

            $constraint = $this->getColumnConstraint($metadata, $fieldName, $value);
            if ($constraint instanceof Constraint) {
                $context->atPath($fieldName)->validate($value, $constraint);
            }
        }

        return $context->getViolations();
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function getColumnConstraint(ClassMetadata $metadata, string $fieldName, bool|float|int|string $value): ?Constraint
    {
        return match ($metadata->getTypeOfField($fieldName)) {
            Types::STRING  => new Length(max: $this->getMaxLength($metadata, $fieldName, mb_strlen((string) $value))),
            Types::GUID    => new Length(max: self::GUID_LENGTH),
            Types::INTEGER => new Range(min: self::MIN_INTEGER, max: self::MAX_INTEGER),
            default        => null,
        };
    }

    /**
     * Reads the column itself only for a text that is longer than the mapping allows, because the columns of a site that was
     * upgraded from an old version can be longer than the mapping says.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function getMaxLength(ClassMetadata $metadata, string $fieldName, int $textLength): int
    {
        $mappedLength = $metadata->getFieldMapping($fieldName)['length'] ?? self::DEFAULT_TEXT_LENGTH;
        if ($textLength <= $mappedLength) {
            return $mappedLength;
        }

        $table = $this->entityManager->getConnection()->createSchemaManager()->introspectTable($metadata->getTableName());

        return $table->getColumn($metadata->getColumnName($fieldName))->getLength() ?? $textLength;
    }
}
