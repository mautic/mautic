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
        $storedValues  = $this->entityManager->getUnitOfWork()->getOriginalEntityData($entity);
        $changedValues = [];
        foreach ($metadata->getFieldNames() as $fieldName) {
            $value = $metadata->getFieldValue($entity, $fieldName);
            if (is_scalar($value) && $value !== ($storedValues[$fieldName] ?? null)) {
                $changedValues[$fieldName] = $value;
            }
        }

        $maxLengths = $this->getMaxLengths($metadata, $changedValues);
        $context    = $this->validator->startContext();
        foreach ($changedValues as $fieldName => $value) {
            $constraint = match ($metadata->getTypeOfField($fieldName)) {
                Types::STRING  => new Length(max: $maxLengths[$fieldName]),
                Types::GUID    => new Length(max: self::GUID_LENGTH),
                Types::INTEGER => new Range(min: self::MIN_INTEGER, max: self::MAX_INTEGER),
                default        => null,
            };
            if ($constraint instanceof Constraint) {
                $context->atPath($fieldName)->validate($value, $constraint);
            }
        }

        return $context->getViolations();
    }

    /**
     * Returns how many characters fit in the column of each text. Reads the columns of the table only if a text is longer than
     * its mapping allows, because the columns of a site that was upgraded from an old version can be longer than the mapping says.
     *
     * @param ClassMetadata<object>                $metadata
     * @param array<string, bool|float|int|string> $values
     *
     * @return array<string, int>
     */
    private function getMaxLengths(ClassMetadata $metadata, array $values): array
    {
        $maxLengths    = [];
        $tooLongFields = [];
        foreach ($values as $fieldName => $value) {
            if (Types::STRING !== $metadata->getTypeOfField($fieldName)) {
                continue;
            }

            $maxLengths[$fieldName] = $metadata->getFieldMapping($fieldName)['length'] ?? self::DEFAULT_TEXT_LENGTH;
            if (mb_strlen((string) $value) > $maxLengths[$fieldName]) {
                $tooLongFields[$metadata->getColumnName($fieldName)] = $fieldName;
            }
        }

        if ([] === $tooLongFields) {
            return $maxLengths;
        }

        foreach ($this->entityManager->getConnection()->createSchemaManager()->listTableColumns($metadata->getTableName()) as $column) {
            if (isset($tooLongFields[$column->getName()])) {
                $maxLengths[$tooLongFields[$column->getName()]] = $column->getLength() ?? \PHP_INT_MAX;
            }
        }

        return $maxLengths;
    }
}
