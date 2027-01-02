<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Mailer\Handover\EmailHandoverMarker;

#[AsDoctrineListener(Events::prePersist)]
final readonly class EmailHandoverStatListener
{
    public function __construct(
        private EmailHandoverMarker $marker,
    ) {
    }

    public function prePersist(LifecycleEventArgs $args): void
    {
        $stat = $args->getObject();
        if (!$stat instanceof Stat) {
            return;
        }

        $this->marker->applyToStat($stat);
    }
}
