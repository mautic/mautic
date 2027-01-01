<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\ApiPlatform;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use ApiPlatform\Validator\Exception\ValidationException;
use Mautic\CoreBundle\Exception\SchemaException;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Field\Exception\AbortColumnCreateException;
use Mautic\LeadBundle\Model\FieldModel;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Saves a contact or company field together with its column in the database.
 *
 * @implements ProcessorInterface<LeadField, LeadField>
 */
final readonly class LeadFieldProcessor implements ProcessorInterface
{
    public function __construct(
        private ProcessorInterface $persistProcessor,
        private FieldModel $fieldModel,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$data->supportsLength()) {
            $data->setCharLengthLimit(null);
        }

        if ($operation instanceof Post) {
            $this->createField($data);

            return $data;
        }

        $storedField = $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        $this->fieldModel->saveEntity($storedField);

        return $storedField;
    }

    /**
     * The model saves the field without its column when a background job creates the columns. The answer then says that
     * the column is not created.
     */
    private function createField(LeadField $field): void
    {
        try {
            $this->fieldModel->saveEntity($field);
        } catch (AbortColumnCreateException) {
        } catch (SchemaException $exception) {
            throw new ValidationException(new ConstraintViolationList([new ConstraintViolation($exception->getMessage(), null, [], $field, 'alias', $field->getAlias())]), previous: $exception);
        }
    }
}
