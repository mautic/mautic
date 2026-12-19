<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Mailer\Handover;

use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Symfony\Component\Mime\Header\UnstructuredHeader;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\Service\ResetInterface;

final class EmailHandoverMarker implements ResetInterface
{
    public const HASH_HEADER = 'X-Mautic-Handover-Hash';

    /**
     * Hashes that have no stat row yet. A stat inserted later in this process picks the time up.
     * A hash that already has date_handover is left out.
     *
     * @var array<string, \DateTimeInterface>
     */
    private array $pending = [];

    public function __construct(
        private readonly StatRepository $statRepository,
        private readonly EmailHandoverClock $clock = new EmailHandoverClock(),
    ) {
    }

    public function attachTrackingHashes(MauticMessage $source, ?Message $target = null): void
    {
        $headers = ($target ?? $source)->getHeaders();
        $headers->remove(self::HASH_HEADER);

        $hashes = $this->collectTrackingHashes($source);
        if ([] === $hashes) {
            return;
        }

        $headers->addTextHeader(self::HASH_HEADER, implode(' ', $hashes));
    }

    public function markHandedOverFromMessage(RawMessage $message, ?\DateTimeInterface $when = null): void
    {
        $hashes = $this->trackingHashesFrom($message);
        if ([] === $hashes) {
            return;
        }

        $when ??= $this->clock->now();
        $updated = $this->statRepository->markHandedOver($hashes, $when);
        if ($updated >= count($hashes)) {
            return;
        }

        $stamped = array_flip($this->statRepository->findStampedTrackingHashes($hashes));
        foreach ($hashes as $hash) {
            if (isset($stamped[$hash])) {
                continue;
            }

            $this->pending[$hash] ??= $when;
        }
    }

    public function reset(): void
    {
        $this->pending = [];
    }

    public function applyToStat(Stat $stat): void
    {
        $hash = $stat->getTrackingHash();
        if (!is_string($hash) || '' === $hash || null !== $stat->getDateHandover() || !isset($this->pending[$hash])) {
            return;
        }

        $stat->setDateHandover($this->pending[$hash]);
        unset($this->pending[$hash]);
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

        // Metadata lists who this message was actually sent to. leadIdHash is a single
        // field and, once a tokenized batch is full, already points at the next contact.
        $leadHash = $message->getLeadIdHash();
        if ([] === $hashes && is_string($leadHash) && '' !== $leadHash && !isset($excluded[$leadHash])) {
            $hashes[$leadHash] = true;
        }

        return array_keys($hashes);
    }

    /**
     * @return list<string>
     */
    private function trackingHashesFrom(RawMessage $message): array
    {
        if ($message instanceof Message) {
            $header = $message->getHeaders()->get(self::HASH_HEADER);
            if ($header instanceof UnstructuredHeader) {
                $hashes = [];
                foreach (preg_split('/\s+/', trim($header->getBody())) ?: [] as $hash) {
                    if ('' !== $hash) {
                        $hashes[$hash] = true;
                    }
                }

                if ([] !== $hashes) {
                    return array_keys($hashes);
                }
            }
        }

        if ($message instanceof MauticMessage) {
            return $this->collectTrackingHashes($message);
        }

        return [];
    }
}
