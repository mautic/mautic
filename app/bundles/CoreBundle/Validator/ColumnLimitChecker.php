<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Validator;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Proxy\DefaultProxyClassNameResolver;
use Mautic\CoreBundle\Helper\IntHelper;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Checks if a text or a whole number of an entity fits in its database column.
 */
final readonly class ColumnLimitChecker
{
    private const DEFAULT_TEXT_LENGTH = 255;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ValidatorInterface $validator,
    ) {
    }

    /**
     * Returns no violations for an object that is no entity and for a property that has no column.
     */
    public function getEntityViolations(object $object, string $property): ConstraintViolationListInterface
    {
        $metadata = $this->getMetadata(DefaultProxyClassNameResolver::getClass($object), $property);

        return $metadata instanceof ClassMetadata ? $this->getViolations($metadata, $property, $metadata->getFieldValue($object, $property)) : new ConstraintViolationList();
    }

    /**
     * Checks a value that is not in its entity yet. Returns no violations for a property that has no column.
     *
     * @param class-string $entityClass
     */
    public function getValueViolations(string $entityClass, string $property, mixed $value): ConstraintViolationListInterface
    {
        $metadata = $this->getMetadata($entityClass, $property);

        return $metadata instanceof ClassMetadata ? $this->getViolations($metadata, $property, $value) : new ConstraintViolationList();
    }

    /**
     * Returns null for a class that is no entity and for a property that has no column.
     *
     * @param class-string $class
     *
     * @return ClassMetadata<object>|null
     */
    private function getMetadata(string $class, string $property): ?ClassMetadata
    {
        if ($this->entityManager->getMetadataFactory()->isTransient($class)) {
            return null;
        }

        $metadata = $this->entityManager->getClassMetadata($class);

        return $metadata->hasField($property) ? $metadata : null;
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function getViolations(ClassMetadata $metadata, string $property, mixed $value): ConstraintViolationListInterface
    {
        $constraint = $this->getConstraint($metadata, $property, $value);

        return $constraint instanceof Constraint ? $this->validator->validate($value, $constraint) : new ConstraintViolationList();
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function getConstraint(ClassMetadata $metadata, string $property, mixed $value): ?Constraint
    {
        $type = $metadata->getTypeOfField($property);

        return match (true) {
            Types::STRING === $type && is_string($value)   => new Length(max: $this->getMaxLength($metadata, $property, mb_strlen($value))),
            Types::INTEGER === $type && is_numeric($value) => $this->getIntegerRange($metadata, $property),
            default                                        => null,
        };
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function getIntegerRange(ClassMetadata $metadata, string $property): Range
    {
        $isUnsigned = $metadata->getFieldMapping($property)['options']['unsigned'] ?? false;

        return $isUnsigned
            ? new Range(min: 0, max: IntHelper::MAX_UNSIGNED_INTEGER_VALUE)
            : new Range(min: IntHelper::MIN_INTEGER_VALUE, max: IntHelper::MAX_INTEGER_VALUE);
    }

    /**
     * Reads the column itself only for a text that is longer than the mapping allows, because the columns of a site that was
     * upgraded from an old version can be longer than the mapping says.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function getMaxLength(ClassMetadata $metadata, string $property, int $textLength): int
    {
        $mappedLength = $metadata->getFieldMapping($property)['length'] ?? self::DEFAULT_TEXT_LENGTH;
        if ($textLength <= $mappedLength) {
            return $mappedLength;
        }

        foreach ($this->entityManager->getConnection()->createSchemaManager()->listTableColumns($metadata->getTableName()) as $column) {
            if ($column->getName() === $metadata->getColumnName($property)) {
                return $column->getLength() ?? $textLength;
            }
        }

        return $mappedLength;
    }
}
