<?php

namespace Mautic\LeadBundle\Form\Validator\Constraints;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Helper\FieldAliasHelper;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\LeadBundle\Services\ContactSegmentFilterDictionary;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Throws an exception if the field alias is equal some segment filter keyword.
 * It would cause odd behavior with segment filters otherwise.
 */
final class FieldAliasKeywordValidator extends ConstraintValidator
{
    public const RESTRICTED_ALIASES = [
        'contact_id',
        'company_id',
        'notes',
        'owner',
        'id',
        'ip',
        'tags',
        'dateAdded',
        'dateModified',
        'lastActive',
        'createdByUser',
        'modifiedByUser',
    ];

    public function __construct(
        private readonly ListModel $listModel,
        private readonly FieldAliasHelper $aliasHelper,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly ContactSegmentFilterDictionary $contactSegmentFilterDictionary,
    ) {
    }

    /**
     * @param LeadField $field
     */
    public function validate($field, Constraint $constraint): void
    {
        $storedField = $this->findStoredField($field);
        $oldValue    = $this->em->getUnitOfWork()->getOriginalEntityData($storedField ?? $field);

        if ($storedField) {
            $field->setAlias($oldValue['alias']);
        }

        $this->aliasHelper->makeAliasUnique($field);

        // If empty it's a new object else it's an edit
        if (!$oldValue || (is_array($oldValue) && $oldValue['alias'] != $field->getAlias())) {
            if (in_array($field->getAlias(), self::RESTRICTED_ALIASES)) {
                $this->context->addViolation(
                    $this->translator->trans(
                        'mautic.lead.field.keyword.restricted',
                        ['%alias%' => $field->getAlias()],
                        'validators'
                    )
                );

                return;
            }
            $choices = array_merge($this->listModel->getChoiceFields()[$field->getObject()] ?? [], $this->contactSegmentFilterDictionary->getFilters());

            if (isset($choices[$field->getAlias()])) {
                $this->context->addViolation($constraint->message, ['%keyword%' => $field->getAlias()]);
            }
        }
    }

    /**
     * Finds the stored field for an object that has its ID but is not managed, as in a PUT request of the API.
     */
    private function findStoredField(LeadField $field): ?LeadField
    {
        if (!$field->getId() || $this->em->contains($field)) {
            return null;
        }

        return $this->em->find(LeadField::class, $field->getId());
    }
}
