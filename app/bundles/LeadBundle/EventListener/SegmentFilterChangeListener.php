<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Mautic\LeadBundle\Entity\LeadList;

#[AsDoctrineListener(event: Events::preUpdate)]
final readonly class SegmentFilterChangeListener
{
    /**
     * Clears when the last rebuild of the segment started, together with the change of its filters. Doctrine leaves the
     * date out when it was already empty on load, and a rebuild with the old filters can have stored one since then.
     */
    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $segment = $args->getObject();

        if (!$segment instanceof LeadList || !$args->hasChangedField('filters')) {
            return;
        }

        $args->getObjectManager()->getConnection()->update(
            MAUTIC_TABLE_PREFIX.LeadList::TABLE_NAME,
            ['last_rebuild_start_date' => null],
            ['id' => $segment->getId()]
        );
    }
}
