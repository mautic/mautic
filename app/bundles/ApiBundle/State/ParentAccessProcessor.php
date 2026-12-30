<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\PersistentCollection;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Checks that the user may edit every parent whose children a request changes.
 *
 * The security of an operation checks only the record in the address of the request. The body can name a different parent
 * for that record, or other records that belong to another parent. It decorates PutProcessor, so it runs for POST, PUT and PATCH.
 *
 * The parent of a record is the association marked with isOwnershipParent() in its mapping.
 */
final readonly class ParentAccessProcessor implements ProcessorInterface
{
    public function __construct(
        private ProcessorInterface $persistProcessor,
        private EntityManagerInterface $entityManager,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        $editPermission = $this->getEditPermission($operation);

        if (null !== $editPermission && is_object($data) && !$this->entityManager->getMetadataFactory()->isTransient($data::class)) {
            $storedRecord = isset($uriVariables['id']) ? $this->entityManager->find($data::class, $uriVariables['id']) : null;

            foreach ($this->getRecordsToCheck($data, $storedRecord) as $record) {
                $this->checkParents($record, $editPermission);
            }
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    /**
     * Get the permission to edit from the security of the operation, for example channel:messages:editother.
     */
    private function getEditPermission(Operation $operation): ?string
    {
        return preg_match("/is_granted\('([^']+):\w+'/", (string) $operation->getSecurity(), $matches) ? $matches[1].':editother' : null;
    }

    /**
     * Get the record and those of its linked records that the request changes or links anew, also when other records are in between.
     *
     * A stored link to a record that stays the same needs no rights, so the record can still be changed.
     *
     * @param object|null $storedRecord the stored version of the record. It is another object when a PUT builds a new one
     *
     * @return array<int, object>
     */
    private function getRecordsToCheck(object $record, ?object $storedRecord): array
    {
        $recordsToCheck = [spl_object_id($record) => $record];
        $visitedRecords = $recordsToCheck;
        $recordsToVisit = [$record];

        while ([] !== $recordsToVisit) {
            $visitedRecord = array_pop($recordsToVisit);
            $storedValues  = $this->getStoredValues($visitedRecord === $record ? $storedRecord : $visitedRecord);

            foreach ($this->getLinkedRecords($visitedRecord) as $associationName => $linkedRecords) {
                foreach ($linkedRecords as $linkedRecord) {
                    $linkedRecordId = spl_object_id($linkedRecord);

                    if ($linkedRecord !== ($storedValues[$associationName] ?? null) || $this->isChanged($linkedRecord)) {
                        $recordsToCheck[$linkedRecordId] = $linkedRecord;
                    }

                    if (!isset($visitedRecords[$linkedRecordId])) {
                        $visitedRecords[$linkedRecordId] = $linkedRecord;
                        $recordsToVisit[]                = $linkedRecord;
                    }
                }
            }
        }

        return $recordsToCheck;
    }

    /**
     * Get the items of the changed collections of a record and the records that it links to, such as the parent event of a
     * campaign event. The other collections are not loaded.
     *
     * @return array<string, object[]> the linked records of each association
     */
    private function getLinkedRecords(object $record): array
    {
        $metadata      = $this->entityManager->getClassMetadata($record::class);
        $linkedRecords = [];

        foreach ($metadata->getAssociationNames() as $associationName) {
            $value = $metadata->getFieldValue($record, $associationName);

            if ($value instanceof Collection) {
                if (!$value instanceof PersistentCollection || $value->isDirty()) {
                    $linkedRecords[$associationName] = $value->getValues();
                }
            } elseif (is_object($value)) {
                $linkedRecords[$associationName] = [$value];
            }
        }

        return $linkedRecords;
    }

    /**
     * Check whether a record is new or has other values than the stored ones.
     */
    private function isChanged(object $record): bool
    {
        $metadata     = $this->entityManager->getClassMetadata($record::class);
        $storedValues =$this->getStoredValues($record);

        foreach ([...$metadata->getFieldNames(), ...$metadata->getAssociationNames()] as $fieldName) {
            if ($metadata->getFieldValue($record, $fieldName) !== ($storedValues[$fieldName] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the values of a record as they were loaded from the database, none for a record that is not stored.
     *
     * @return array<string, mixed>
     */
    private function getStoredValues(?object $record): array
    {
        return null === $record ? [] : $this->entityManager->getUnitOfWork()->getOriginalEntityData($record);
    }

    /**
     * Check the stored parent of a record and the one that the request gives it. A parent that is not stored yet has no rights to check.
     */
    private function checkParents(object $record, string $editPermission): void
    {
        $metadata    = $this->entityManager->getClassMetadata($record::class);
        $parentField = $this->getParentField($metadata);

        if (null === $parentField) {
            return;
        }

        $storedParent = $this->getStoredValues($record)[$parentField] ?? null;

        foreach ([$storedParent, $metadata->getFieldValue($record, $parentField)] as $parent) {
            if (is_object($parent) && $this->entityManager->contains($parent) && !$this->authorizationChecker->isGranted($editPermission, $parent)) {
                throw new AccessDeniedException();
            }
        }
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function getParentField(ClassMetadata $metadata): ?string
    {
        foreach ($metadata->getAssociationNames() as $associationName) {
            if ($metadata->getAssociationMapping($associationName)['isOwnershipParent'] ?? false) {
                return $associationName;
            }
        }

        return null;
    }
}
