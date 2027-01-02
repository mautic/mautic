<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Event\EntityExportEvent;
use Mautic\CoreBundle\Event\EntityImportAnalyzeEvent;
use Mautic\CoreBundle\Event\EntityImportEvent;
use Mautic\CoreBundle\Event\EntityImportUndoEvent;
use Mautic\CoreBundle\EventListener\ImportExportTrait;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Model\AuditLogModel;
use Mautic\CoreBundle\Serializer\ImportEntityDenormalizer;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadFieldRepository;
use Mautic\LeadBundle\Model\FieldModel;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class CustomFieldImportExportSubscriber implements EventSubscriberInterface
{
    use ImportExportTrait;

    public function __construct(
        private FieldModel $fieldModel,
        private EntityManagerInterface $entityManager,
        private LeadFieldRepository $leadFieldRepository,
        private AuditLogModel $auditLogModel,
        private IpLookupHelper $ipLookupHelper,
        private ImportEntityDenormalizer $serializer,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            EntityExportEvent::class        => ['onLeadFieldExport', 0],
            EntityImportEvent::class        => ['onLeadFieldImport', 0],
            EntityImportUndoEvent::class    => ['onUndoImport', 0],
            EntityImportAnalyzeEvent::class => ['onDuplicationCheck', 0],
        ];
    }

    public function onLeadFieldExport(EntityExportEvent $event): void
    {
        if (LeadField::ENTITY_NAME !== $event->getEntityName()) {
            return;
        }

        $leadFieldId = $event->getEntityId();
        $leadField   = $this->fieldModel->getEntity($leadFieldId);

        if (!$leadField) {
            return;
        }

        $leadFieldData = [
            'id'                          => $leadField->getId(),
            'is_published'                => $leadField->getIsPublished(),
            'label'                       => $leadField->getLabel(),
            'alias'                       => $leadField->getAlias(),
            'type'                        => $leadField->getType(),
            'field_group'                 => $leadField->getGroup(),
            'default_value'               => $leadField->getDefaultValue(),
            'is_required'                 => $leadField->getIsRequired(),
            'is_fixed'                    => $leadField->getIsFixed(),
            'is_visible'                  => $leadField->getIsVisible(),
            'is_short_visible'            => $leadField->getIsShortVisible(),
            'is_listable'                 => $leadField->getIsListable(),
            'is_publicly_updatable'       => $leadField->getIsPubliclyUpdatable(),
            'is_unique_identifier'        => $leadField->getIsUniqueIdentifier(),
            'char_length_limit'           => $leadField->getCharLengthLimit(),
            'field_order'                 => $leadField->getOrder(),
            'object'                      => $leadField->getObject(),
            'properties'                  => $leadField->getProperties(),
            'column_is_not_created'       => $leadField->getColumnIsNotCreated(),
            'original_is_published_value' => $leadField->getOriginalIsPublishedValue(),
            'uuid'                        => $leadField->getUuid(),
        ];

        $event->addEntity(LeadField::ENTITY_NAME, $leadFieldData);
        $this->logAction('export', $leadField->getId(), $leadFieldData);
    }

    public function onLeadFieldImport(EntityImportEvent $event): void
    {
        if (LeadField::ENTITY_NAME !== $event->getEntityName() || !$event->getEntityData()) {
            return;
        }

        $stats = [
            EntityImportEvent::NEW    => ['names' => [], 'ids' => [], 'count' => 0],
            EntityImportEvent::UPDATE => ['names' => [], 'ids' => [], 'count' => 0],
        ];

        foreach ($event->getEntityData() as $element) {
            $field = $this->leadFieldRepository->findOneBy(['uuid' => $element['uuid']]);
            $isNew = !$field;

            $field ??= new LeadField();
            $this->serializer->denormalize(
                $this->getFieldData($element, $field),
                LeadField::class,
                null,
                ['object_to_populate' => $field]
            );

            $this->fieldModel->saveEntity($field);
            $event->addEntityIdMap((int) $element['id'], $field->getId());

            $status                    = $isNew ? EntityImportEvent::NEW : EntityImportEvent::UPDATE;
            $stats[$status]['names'][] = $field->getLabel();
            $stats[$status]['ids'][]   = $field->getId();
            ++$stats[$status]['count'];

            $this->logAction('import', $field->getId(), $element);
        }

        foreach ($stats as $status => $info) {
            if ($info['count'] > 0) {
                $event->setStatus($status, [LeadField::ENTITY_NAME => $info]);
            }
        }
    }

    public function onUndoImport(EntityImportUndoEvent $event): void
    {
        if (LeadField::ENTITY_NAME !== $event->getEntityName()) {
            return;
        }

        $summary  = $event->getSummary();

        if (!isset($summary['ids']) || empty($summary['ids'])) {
            return;
        }
        foreach ($summary['ids'] as $id) {
            $entity = $this->leadFieldRepository->find($id);

            if ($entity) {
                $this->entityManager->remove($entity);
                $this->logAction('undo_import', $id, ['deletedEntity' => LeadField::class]);
            }
        }

        $this->entityManager->flush();
    }

    public function onDuplicationCheck(EntityImportAnalyzeEvent $event): void
    {
        $this->performDuplicationCheck(
            $event,
            LeadField::ENTITY_NAME,
            LeadField::class,
            'label',
            $this->entityManager
        );
    }

    /**
     * Returns the data of an imported field with the alias and the label that it gets here.
     *
     * A new field gets another alias when its own is taken. A saved field keeps its alias, because its column has that name.
     *
     * @param array<string, mixed> $element the imported field
     * @param LeadField            $field   the saved field, or a new one
     *
     * @return array<string, mixed>
     */
    private function getFieldData(array $element, LeadField $field): array
    {
        $importedAlias = $element['alias'] ?? $field->getAlias() ?? '';
        $alias         = $field->getId() ? $field->getAlias() : $this->fieldModel->generateUniqueFieldAlias($importedAlias);
        $label         = $element['label'] ?? $field->getLabel();

        $fieldData          = $element;
        $fieldData['alias'] = $alias;
        unset($fieldData['id']);

        if ($alias !== $importedAlias && $this->isLabelTaken($label, $element['object'] ?? $field->getObject(), $field)) {
            $fieldData['label'] = sprintf('%s (%s)', $label, $alias);
        }

        return $fieldData;
    }

    /**
     * Checks if another field has the label. Field lists are keyed by label, so one of the two could not be selected.
     *
     * @param string|null $label  the label
     * @param string|null $object the object of the field
     * @param LeadField   $field  the field that may have the label itself
     */
    private function isLabelTaken(?string $label, ?string $object, LeadField $field): bool
    {
        foreach ($this->leadFieldRepository->findBy(['label' => $label, 'object' => $object]) as $fieldWithLabel) {
            if ($fieldWithLabel !== $field) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $details
     */
    private function logAction(string $action, int $objectId, array $details): void
    {
        $this->auditLogModel->writeToLog([
            'bundle'    => 'lead',
            'object'    => 'leadField',
            'objectId'  => $objectId,
            'action'    => $action,
            'details'   => $details,
            'ipAddress' => $this->ipLookupHelper->getIpAddressFromRequest(),
        ]);
    }
}
