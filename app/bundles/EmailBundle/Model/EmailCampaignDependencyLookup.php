<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Model;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\CampaignRepository;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Helper\EventEntityReferences;
use Mautic\EmailBundle\Entity\Email;

/**
 * Identifies campaign references without deciding whether an email may be archived.
 */
final readonly class EmailCampaignDependencyLookup
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CampaignRepository $campaignRepository,
        private EventEntityReferences $eventEntityReferences,
    ) {
    }

    public function hasPublishedCampaignReference(int $emailId): bool
    {
        $campaignIds = $this->campaignRepository->getCampaignIdsWithDependenciesOnEmail($emailId);

        if ([] !== $campaignIds) {
            $indexedReference = $this->entityManager->createQueryBuilder()
                ->select('event.id')
                ->from(Event::class, 'event')
                ->join('event.campaign', 'campaign')
                ->where('campaign.id IN (:campaignIds)')
                ->andWhere('campaign.isPublished = true')
                ->andWhere('campaign.deleted IS NULL')
                ->andWhere('event.deleted IS NULL')
                ->andWhere('event.channel = :channel')
                ->andWhere('event.channelId = :emailId')
                ->setParameter('campaignIds', $campaignIds)
                ->setParameter('channel', Event::CHANNEL_EMAIL)
                ->setParameter('emailId', (string) $emailId)
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();

            if (null !== $indexedReference) {
                return true;
            }
        }

        // email.send.to.user keeps its ID at properties.useremail.email. The
        // campaign channel extractor only reads top-level properties.email.
        // Also cover older email.send events without a populated channel ID.
        $events = $this->entityManager->createQueryBuilder()
            ->select('event')
            ->from(Event::class, 'event')
            ->join('event.campaign', 'campaign')
            ->where('campaign.isPublished = true')
            ->andWhere('campaign.deleted IS NULL')
            ->andWhere('event.deleted IS NULL')
            ->andWhere('(event.type = :toUser OR (event.type = :send AND (event.channel IS NULL OR event.channelId IS NULL)))')
            ->setParameter('toUser', 'email.send.to.user')
            ->setParameter('send', 'email.send')
            ->getQuery()
            ->toIterable();

        foreach ($events as $event) {
            $references = $this->eventEntityReferences->getExportedIds($event->getType(), $event->getProperties());
            if (in_array($emailId, $references[Email::ENTITY_NAME] ?? [], true)) {
                return true;
            }
        }

        return false;
    }
}
