<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Put;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Model\RoleModel;
use Mautic\WebhookBundle\Entity\Event;
use Mautic\WebhookBundle\Entity\Webhook;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\PropertyAccess\Exception\InvalidTypeException;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;

/**
 * Custom processor for PUT operations to ensure entities are replaced instead of created.
 *
 * This processor decorates the default persist processor and intercepts PUT operations
 * to load existing entities from the database and replace what the API can write with the incoming data,
 * following proper HTTP PUT semantics. It applies globally to all API Platform entities.
 */
final readonly class PutProcessor implements ProcessorInterface
{
    /**
     * Fields that keep their stored values when the request leaves them out. Mautic fills them itself, except the permissions
     * of a role, whose raw permissions stay too.
     */
    private const FIELDS_KEPT_WHEN_LEFT_OUT = [
        'dateAdded',
        'dateLinked',
        'dateModified',
        'deleted',
        'downloadCount',
        'hits',
        'isFixed',
        'permissions',
        'revision',
        'score',
        'secret',
        'socialCache',
        'uniqueDownloadCount',
        'uniqueHits',
        'uuid',
        'variantHits',
        'variantStartDate',
    ];

    private const JSON_API_FORMAT = 'jsonapi';

    public function __construct(
        private ProcessorInterface $persistProcessor,
        private EntityManagerInterface $entityManager,
        private PropertyMetadataFactoryInterface $propertyMetadataFactory,
        private PropertyAccessorInterface $propertyAccessor,
        private RoleModel $roleModel,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        // Only handle PUT operations with an ID in the URI and valid entity data
        if (!$operation instanceof Put || !isset($uriVariables['id']) || !is_object($data)) {
            return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        }

        // Load the existing entity from the database
        $existingEntity = $this->entityManager->find($data::class, $uriVariables['id']);

        if (null === $existingEntity) {
            // Entity doesn't exist, let the default processor create it
            return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
        }

        // For PUT operations, we want to replace the existing entity completely
        // The incoming $data contains the new state that should replace the existing entity
        // Following HTTP PUT semantics: completely replace the resource

        $sentFields = $this->getSentFields($context);
        $this->replaceEntityData($data, $existingEntity, $operation, $sentFields);

        if ($existingEntity instanceof Role && [] !== array_intersect(['permissions', 'rawPermissions'], $sentFields)) {
            $this->roleModel->updateRawPermissions($existingEntity);
        }

        // Persist the changes
        $this->entityManager->persist($existingEntity);
        $this->entityManager->flush();

        return $existingEntity;
    }

    /**
     * Replace the data of the existing entity with the data of the incoming entity.
     *
     * @param string[] $sentFields
     */
    private function replaceEntityData(object $sourceEntity, object $targetEntity, Operation $operation, array $sentFields): void
    {
        $metadata = $this->entityManager->getClassMetadata($sourceEntity::class);

        foreach ([...$metadata->getFieldNames(), ...$metadata->getAssociationNames()] as $fieldName) {
            if ($this->isLinkedByItems($metadata, $fieldName)) {
                $this->restoreItems($metadata->getFieldValue($sourceEntity, $fieldName) ?? [], $targetEntity);
            } elseif (!$metadata->isIdentifier($fieldName)
                && $this->propertyAccessor->isWritable($targetEntity, $fieldName)
                && $this->isReplaced($metadata, $sourceEntity, $fieldName, $operation, $sentFields)
            ) {
                $this->replaceValue($metadata, $targetEntity, $fieldName, $metadata->getFieldValue($sourceEntity, $fieldName));
            }
        }
    }

    /**
     * Check whether the incoming value of a field replaces the stored one.
     *
     * A field that the API can write goes back to its default when the request leaves it out,
     * unless it is in the list of fields to keep. Any other field is replaced only when another processor gave it a value.
     *
     * @param ClassMetadata<object> $metadata
     * @param string[]              $sentFields
     */
    private function isReplaced(ClassMetadata $metadata, object $sourceEntity, string $fieldName, Operation $operation, array $sentFields): bool
    {
        $isWritableInApi = $this->isWritableInApi($metadata->getName(), $fieldName, $operation);

        if (in_array($fieldName, self::FIELDS_KEPT_WHEN_LEFT_OUT, true)) {
            return $isWritableInApi && in_array($fieldName, $sentFields, true);
        }

        if ($isWritableInApi) {
            return true;
        }

        $value = $metadata->getFieldValue($sourceEntity, $fieldName);

        return $value instanceof Collection
            ? !$value->isEmpty()
            : $value !== $metadata->getFieldValue($metadata->newInstance(), $fieldName);
    }

    /**
     * Check whether a field holds records of their own that name this one as their parent, such as the translations of a page.
     *
     * Their link is saved only with them, so a PUT leaves them as they are. The items of the other collections belong to the
     * record and are deleted when they leave it.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function isLinkedByItems(ClassMetadata $metadata, string $fieldName): bool
    {
        return $metadata->isCollectionValuedAssociation($fieldName)
            && $metadata->isAssociationInverseSide($fieldName)
            && !$metadata->getAssociationMapping($fieldName)['orphanRemoval'];
    }

    /**
     * Load the stored values of the items again, because the request may hold other values, which the response would show.
     *
     * @param iterable<object> $items
     */
    private function restoreItems(iterable $items, object $targetEntity): void
    {
        foreach ($items as $item) {
            if ($item !== $targetEntity && $this->entityManager->contains($item)) {
                $this->entityManager->refresh($item);
            }
        }
    }

    /**
     * Check whether a request can set a field in this operation.
     *
     * @param class-string $entityClass
     */
    private function isWritableInApi(string $entityClass, string $fieldName, Operation $operation): bool
    {
        return true === $this->propertyMetadataFactory->create($entityClass, $fieldName, [
            'normalization_groups'   => $operation->getNormalizationContext()['groups'] ?? null,
            'denormalization_groups' => $operation->getDenormalizationContext()['groups'] ?? null,
            'operation_name'         => $operation->getName(),
        ])->isWritable();
    }

    /**
     * Replace a single field or association of the existing entity.
     *
     * The stored value stays when the new one is null and the setter doesn't take null.
     *
     * @param ClassMetadata<object> $metadata
     */
    private function replaceValue(ClassMetadata $metadata, object $targetEntity, string $fieldName, mixed $value): void
    {
        if ($value instanceof Collection && $metadata->isAssociationInverseSide($fieldName)) {
            if ($targetEntity instanceof Webhook && 'events' === $fieldName) {
                $value = $this->keepStoredTriggers($value, $targetEntity);
            }

            $this->linkToEntity($value, $metadata->getAssociationMappedByTargetField($fieldName), $targetEntity);
        }

        if ($value === $metadata->getFieldValue($targetEntity, $fieldName)) {
            return;
        }

        try {
            $this->propertyAccessor->setValue($targetEntity, $fieldName, $value);
        } catch (InvalidTypeException $exception) {
            if (null !== $value) {
                throw $exception;
            }
        }
    }

    /**
     * Use the stored triggers for the types that the request sends again, because deleting a trigger also deletes its queued deliveries.
     *
     * @param Collection<array-key, Event> $events
     *
     * @return Collection<array-key, Event>
     */
    private function keepStoredTriggers(Collection $events, Webhook $webhook): Collection
    {
        $storedEvents = [];
        foreach ($webhook->getEvents() as $storedEvent) {
            $storedEvents[$storedEvent->getEventType()] = $storedEvent;
        }

        return $events->map(static fn (Event $event): Event => $storedEvents[$event->getEventType()] ?? $event);
    }

    /**
     * Link the items of a collection to the existing entity, because they belong to the incoming one.
     *
     * An item that is stored with another entity is rejected.
     *
     * @param Collection<array-key, object> $items
     */
    private function linkToEntity(Collection $items, string $ownerField, object $targetEntity): void
    {
        foreach ($items as $item) {
            $storedOwner = $this->entityManager->getUnitOfWork()->getOriginalEntityData($item)[$ownerField] ?? null;

            if (null !== $storedOwner && $storedOwner !== $targetEntity) {
                throw new BadRequestHttpException('The request holds an item that belongs to another record.');
            }

            $this->entityManager->getClassMetadata($item::class)->setFieldValue($item, $ownerField, $targetEntity);
        }
    }

    /**
     * Get the names of the fields in the request, because the entity can't tell a sent value from its default.
     *
     * JSON:API sends the fields under data.attributes and the linked records under data.relationships, JSON and JSON-LD at the top.
     *
     * @param array<string, mixed> $context
     *
     * @return string[]
     */
    private function getSentFields(array $context): array
    {
        $request = $context['request'] ?? null;

        if (!$request instanceof Request) {
            return [];
        }

        try {
            $payload = $request->toArray();
        } catch (JsonException) {
            return [];
        }

        if (self::JSON_API_FORMAT === $request->getContentTypeFormat()) {
            $payload = (array) ($payload['data']['attributes'] ?? []) + (array) ($payload['data']['relationships'] ?? []);
        }

        return array_keys($payload);
    }
}
