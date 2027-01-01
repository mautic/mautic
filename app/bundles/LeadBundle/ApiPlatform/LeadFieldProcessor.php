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
use Symfony\Component\Validator\Constraints\EqualTo;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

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
        private ValidatorInterface $validator,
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

        $this->rejectAnotherObject($data, $context['previous_data']);

        $storedField =$this->persistProcessor->process($data, $operation, $uriVariables, $context);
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

    /**
     * The values of a field stay in the table of its object, so a saved field cannot change its object. Only a field that
     * was saved without an object can get one.
     */
    private function rejectAnotherObject(LeadField $field, LeadField $previousField): void
    {
        $violations = $this->validator->startContext()
            ->atPath('object')
            ->validate($field->getObject(), new EqualTo($previousField->getObject() ?? $field->getObject()))
            ->getViolations();

        if (0 !== $violations->count()) {
            throw new ValidationException($violations);
        }
    }
}
