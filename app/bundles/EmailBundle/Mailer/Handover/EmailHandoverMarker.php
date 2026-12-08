<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Mailer\Handover;

use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Symfony\Component\Mime\RawMessage;

final class EmailHandoverMarker
{
    public function __construct(
        private readonly StatRepository $statRepository,
    ) {
    }

    public function markHandedOverFromMessage(RawMessage $message, ?\DateTimeInterface $when = null): void
    {
        if (!$message instanceof MauticMessage) {
            return;
        }

        $hashes = $this->collectTrackingHashes($message);
        if ([] === $hashes) {
            return;
        }

        $this->statRepository->markHandedOver($hashes, $when ?? new \DateTime());
    }

    /**
     * @return list<string>
     */
    public function collectTrackingHashes(MauticMessage $message): array
    {
        $hashes   = [];
        $excluded = [];

        foreach ($message->getMetadata() as $metadata) {
            $hash = $metadata['hashId'] ?? null;
            if (!is_string($hash) || '' === $hash) {
                continue;
            }

            if (false === ($metadata['hashIdState'] ?? null)) {
                $excluded[$hash] = true;
                continue;
            }

            $hashes[$hash] = true;
        }

        $leadHash = $message->getLeadIdHash();
        if (is_string($leadHash) && '' !== $leadHash && !isset($excluded[$leadHash])) {
            $hashes[$leadHash] = true;
        }

        return array_keys($hashes);
    }
}
