<?php

namespace Mautic\LeadBundle\Deduplicate;

use Mautic\LeadBundle\Field\FieldList;
use Mautic\LeadBundle\Field\FieldsWithUniqueIdentifier;

trait DeduperTrait
{
    private string $object = 'lead';

    private FieldList $fieldList;

    private FieldsWithUniqueIdentifier $fieldsWithUniqueIdentifier;

    /**
     * @var array<mixed>|null
     */
    private ?array $availableFields = null;

    public function getUniqueData(array $queryFields): array
    {
        $uniqueLeadFields    = $this->fieldsWithUniqueIdentifier->getFieldsWithUniqueIdentifier(['object' => $this->object]);
        $uniqueLeadFieldData = [];
        $inQuery             = array_intersect_key($queryFields, $this->getAvailableFields());
        foreach ($inQuery as $k => $v) {
            // Don't use empty values when checking for duplicates
            if (empty($v)) {
                continue;
            }

            if (array_key_exists($k, $uniqueLeadFields)) {
                $uniqueLeadFieldData[$k] = $v;
            }
        }

        return $uniqueLeadFieldData;
    }

    private function getAvailableFields(): array
    {
        $this->availableFields ??= $this->fieldList->getFieldList(
            false,
            false,
            [
                'isPublished' => true,
                'object'      => $this->object,
            ]
        );

        return $this->availableFields;
    }
}
