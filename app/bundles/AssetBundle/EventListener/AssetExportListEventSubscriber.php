<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\EventListener;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Event\AssetExportListEvent;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class AssetExportListEventSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private CoreParametersHelper $coreParametersHelper,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            AssetExportListEvent::class        => ['onExportList', 0],
        ];
    }

    public function onExportList(AssetExportListEvent $event): void
    {
        $data = $event->getEntityData();

        if ([] === $data) {
            return;
        }

        $uploadDir = rtrim((string) $this->coreParametersHelper->get('upload_dir'), '/');

        foreach ($event->getEntityData() as $section) {
            if (!is_array($section)) {
                continue;
            }

            if (!isset($section[Asset::ENTITY_NAME]) || !is_array($section[Asset::ENTITY_NAME])) {
                continue;
            }

            foreach ($section[Asset::ENTITY_NAME] as $asset) {
                $location = $asset['storage_location'] ?? null;
                $path     = $asset['path'] ?? null;

                if ('local' === $location && !empty($path)) {
                    $event->setList($uploadDir.'/'.$path);
                }
            }
        }
    }
}
