<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\EventListener;

use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Entity\AssetRepository;
use Mautic\AssetBundle\Model\AssetModel;
use Mautic\CoreBundle\Event\EntityExportEvent;
use Mautic\CoreBundle\Event\EntityImportAnalyzeEvent;
use Mautic\CoreBundle\Event\EntityImportEvent;
use Mautic\CoreBundle\Event\EntityImportUndoEvent;
use Mautic\CoreBundle\EventListener\ImportExportTrait;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Model\AuditLogModel;
use Mautic\CoreBundle\Serializer\ImportEntityDenormalizer;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class AssetImportExportSubscriber
{
    use ImportExportTrait;

    public function __construct(
        private AssetModel $assetModel,
        private EntityManagerInterface $entityManager,
        private AssetRepository $assetRepository,
        private AuditLogModel $auditLogModel,
        private IpLookupHelper $ipLookupHelper,
        private ImportEntityDenormalizer $serializer,
    ) {
    }

    #[AsEventListener(
        event: EntityExportEvent::class,
    )]
    public function onAssetExport(EntityExportEvent $event): void
    {
        if (Asset::ENTITY_NAME !== $event->getEntityName()) {
            return;
        }

        $assetId = $event->getEntityId();
        $asset   = $this->assetModel->getEntity($assetId);
        if (!$asset instanceof Asset) {
            return;
        }

        $assetData = [
            'id'                     => $asset->getId(),
            'is_published'           => $asset->isPublished(),
            'title'                  => $asset->getTitle(),
            'description'            => $asset->getDescription(),
            'alias'                  => $asset->getAlias(),
            'storage_location'       => $asset->getStorageLocation(),
            'path'                   => $asset->getPath(),
            'remote_path'            => $asset->getRemotePath(),
            'original_file_name'     => $asset->getOriginalFileName(),
            'lang'                   => $asset->getLanguage(),
            'publish_up'             => $asset->getPublishUp() instanceof DateTimeInterface ? $asset->getPublishUp()->format(DATE_ATOM) : null,
            'publish_down'           => $asset->getPublishDown() instanceof DateTimeInterface ? $asset->getPublishDown()->format(DATE_ATOM) : null,
            'extension'              => $asset->getExtension(),
            'mime'                   => $asset->getMime(),
            'size'                   => (int) $asset->getSize(),
            'disallow'               => (bool) $asset->getDisallow(),
            'uuid'                   => $asset->getUuid(),
        ];

        $event->addEntity(Asset::ENTITY_NAME, $assetData);
        $log = [
            'bundle'    => 'asset',
            'object'    => 'asset',
            'objectId'  => $asset->getId(),
            'action'    => 'export',
            'details'   => $assetData,
            'ipAddress' => $this->ipLookupHelper->getIpAddressFromRequest(),
        ];
        $this->auditLogModel->writeToLog($log);
    }

    #[AsEventListener(
        event: EntityImportEvent::class,
    )]
    public function onAssetImport(EntityImportEvent $event): void
    {
        if (Asset::ENTITY_NAME !== $event->getEntityName() || !$event->getEntityData()) {
            return;
        }

        $stats = [
            EntityImportEvent::NEW    => ['names' => [], 'ids' => [], 'count' => 0],
            EntityImportEvent::UPDATE => ['names' => [], 'ids' => [], 'count' => 0],
        ];

        foreach ($event->getEntityData() as $element) {
            $object = $this->assetRepository->findOneBy(['uuid' => $element['uuid']]);
            $isNew  = !$object;

            // A new asset starts from this instance's download tracking setting, which exports don't carry
            $object ??= $this->assetModel->getEntity();
            if (isset($element['size'])) {
                $element['size'] = (int) $element['size'];
            }
            $this->serializer->denormalize(
                $element,
                Asset::class,
                null,
                ['object_to_populate' => $object]
            );
            $this->assetModel->saveEntity($object);

            $event->addEntityIdMap((int) $element['id'], $object->getId());

            $status                    = $isNew ? EntityImportEvent::NEW : EntityImportEvent::UPDATE;
            $stats[$status]['names'][] = $object->getTitle();
            $stats[$status]['ids'][]   = $object->getId();
            ++$stats[$status]['count'];

            $this->logAction('import', $object->getId(), $element);
        }
        foreach ($stats as $status => $info) {
            if ($info['count'] > 0) {
                $event->setStatus($status, [Asset::ENTITY_NAME => $info]);
            }
        }
    }

    #[AsEventListener(
        event: EntityImportUndoEvent::class,
    )]
    public function onUndoImport(EntityImportUndoEvent $event): void
    {
        if (Asset::ENTITY_NAME !== $event->getEntityName()) {
            return;
        }

        $summary  = $event->getSummary();

        if (!isset($summary['ids']) || empty($summary['ids'])) {
            return;
        }
        foreach ($summary['ids'] as $id) {
            $entity = $this->assetRepository->find($id);

            if ($entity instanceof Asset) {
                $this->entityManager->remove($entity);
                $this->logAction('undo_import', $id, ['deletedEntity' => Asset::class]);
            }
        }

        $this->entityManager->flush();
    }

    #[AsEventListener(
        event: EntityImportAnalyzeEvent::class,
    )]
    public function onDuplicationCheck(EntityImportAnalyzeEvent $event): void
    {
        $this->performDuplicationCheck(
            $event,
            Asset::ENTITY_NAME,
            Asset::class,
            'title',
            $this->entityManager
        );
    }

    /**
     * @param array<string, mixed> $details
     */
    private function logAction(string $action, int $objectId, array $details): void
    {
        $this->auditLogModel->writeToLog([
            'bundle'    => 'asset',
            'object'    => 'asset',
            'objectId'  => $objectId,
            'action'    => $action,
            'details'   => $details,
            'ipAddress' => $this->ipLookupHelper->getIpAddressFromRequest(),
        ]);
    }
}
