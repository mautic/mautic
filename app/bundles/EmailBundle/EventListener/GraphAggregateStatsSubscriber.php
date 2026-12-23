<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\EventListener;

use Mautic\EmailBundle\Helper\StatsCollectionHelper;
use Mautic\EmailBundle\Stats\FetchOptions\EmailStatOptions;
use Mautic\StatsBundle\Event\AggregateStatRequestEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class GraphAggregateStatsSubscriber
{
    public function __construct(
        private StatsCollectionHelper $statsCollectionHelper,
    ) {
    }

    #[AsEventListener(
        event: AggregateStatRequestEvent::class,
    )]
    public function onStatRequest(AggregateStatRequestEvent $event): void
    {
        if (!$event->checkContextPrefix(StatsCollectionHelper::GENERAL_STAT_PREFIX.'-')) {
            return;
        }

        $options = $event->getOptions();
        if (!$options instanceof EmailStatOptions) {
            return;
        }

        $this->statsCollectionHelper->generateStats(
            $event->getStatName(),
            $event->getFromDateTime(),
            $event->getToDateTime(),
            $options,
            $event->getStatCollection()
        );

        $event->statsCollected();
    }
}
