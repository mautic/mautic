<?php

namespace Mautic\AssetBundle\EventListener;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Entity\DownloadRepository;
use Mautic\AssetBundle\Model\AssetModel;
use Mautic\LeadBundle\Event\LeadChangeEvent;
use Mautic\LeadBundle\Event\LeadMergeEvent;
use Mautic\LeadBundle\Event\LeadPostMergeEvent;
use Mautic\LeadBundle\Event\LeadTimelineEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class LeadSubscriber
{
    public function __construct(
        private AssetModel $assetModel,
        private TranslatorInterface $translator,
        private RouterInterface $router,
        private DownloadRepository $downloadRepository,
    ) {
    }

    /**
     * Compile events for the lead timeline.
     */
    #[AsEventListener(
        event: LeadTimelineEvent::class,
    )]
    public function onTimelineGenerate(LeadTimelineEvent $event): void
    {
        // Set available event types
        $eventTypeKey  = 'asset.download';
        $eventTypeName = $this->translator->trans('mautic.asset.event.download');
        $event->addEventType($eventTypeKey, $eventTypeName);
        $event->addSerializerGroup('assetList');

        // Decide if those events are filtered
        if (!$event->isApplicable($eventTypeKey)) {
            return;
        }

        $downloads = $this->downloadRepository->getLeadDownloads($event->getLeadId(), $event->getQueryOptions());

        // Add total number to counter
        $event->addToCounter($eventTypeKey, $downloads);

        if (!$event->isEngagementCount()) {
            // Add the downloads to the event array
            foreach ($downloads['results'] as $download) {
                $asset    = $download['asset_id'] ? $this->assetModel->getEntity($download['asset_id']) : null;
                $hasAsset = $asset instanceof Asset && $asset->getId();

                $eventLabel = $hasAsset
                    ? [
                        'label' => $download['title'],
                        'href'  => $this->router->generate('mautic_asset_action', ['objectAction' => 'view', 'objectId' => $download['asset_id']]),
                    ]
                    : (string) ($download['title'] ?? $this->translator->trans('mautic.asset.asset.deleted'));

                $event->addEvent(
                    [
                        'event'      => $eventTypeKey,
                        'eventId'    => $eventTypeKey.$download['download_id'],
                        'eventLabel' => $eventLabel,
                        'extra'      => [
                            'asset'            => $hasAsset ? $asset : null,
                            'assetDownloadUrl' => $hasAsset ? $this->assetModel->generateUrl($asset) : null,
                        ],
                        'eventType'       => $eventTypeName,
                        'timestamp'       => $download['dateDownload'],
                        'icon'            => 'ri-download-line',
                        'contentTemplate' => '@MauticAsset/SubscribedEvents/Timeline/index.html.twig',
                        'contactId'       => $download['lead_id'],
                    ]
                );
            }
        }
    }

    #[AsEventListener(
        event: LeadChangeEvent::class,
    )]
    public function onLeadChange(LeadChangeEvent $event): void
    {
        // A contact without a tracking ID, like one who turned tracking off, doesn't take over the earlier visitor's downloads
        if (null === $event->getNewTrackingId()) {
            return;
        }

        $this->downloadRepository->updateLeadByTrackingId(
            $event->getNewLead()->getId(),
            $event->getNewTrackingId(),
            $event->getOldTrackingId()
        );
    }

    #[AsEventListener(
        event: LeadPostMergeEvent::class,
    )]
    public function onLeadMerge(LeadMergeEvent $event): void
    {
        $this->downloadRepository->updateLead($event->getLoser()->getId(), $event->getVictor()->getId());
    }
}
