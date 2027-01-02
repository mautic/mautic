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
     * Returns no violations for a property that has no column.
     */
    public function getViolations(object $object, string $property): ConstraintViolationListInterface
    {
        $class = DefaultProxyClassNameResolver::getClass($object);
        if ($this->entityManager->getMetadataFactory()->isTransient($class)) {
            return new ConstraintViolationList();
        }

        $metadata = $this->entityManager->getClassMetadata($class);
        if (!$metadata->hasField($property)) {
            return new ConstraintViolationList();
        }

        $value      = $metadata->getFieldValue($object, $property);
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
            Types::INTEGER === $type && is_numeric($value) => new Range(min: IntHelper::MIN_INTEGER_VALUE, max: IntHelper::MAX_INTEGER_VALUE),
            default                                        => null,
        };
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

        $table = $this->entityManager->getConnection()->createSchemaManager()->introspectTable($metadata->getTableName());

        return $table->getColumn($metadata->getColumnName($property))->getLength() ?? $textLength;
    }
}
