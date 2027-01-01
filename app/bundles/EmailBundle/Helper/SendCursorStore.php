<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Helper;

use Mautic\CacheBundle\Cache\CacheProviderInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\DTO\SendCursor;

/**
 * Keeps where each thread of a segment email send stands in each segment between runs,
 * and tells when a run has to read the segment from its lowest contact again.
 */
final readonly class SendCursorStore
{
    private const string KEY_PREFIX = 'mautic.email.send_cursor';

    private const int LIFETIME = 604800;

    public function __construct(
        private CacheProviderInterface $cacheProvider,
        private CoreParametersHelper $coreParametersHelper,
    ) {
    }

    /**
     * Builds the cache key of one thread of one email in one segment.
     *
     * @param int      $emailId    the segment email
     * @param int      $listId     the segment
     * @param int|null $maxThreads the number of threads the send is split into
     * @param int|null $threadId   the thread
     *
     * @return string the cache key
     */
    public function getKey(int $emailId, int $listId, ?int $maxThreads, ?int $threadId): string
    {
        return sprintf('%s.%d.%d.%d.%d', self::KEY_PREFIX, $emailId, $listId, (int) $maxThreads, (int) $threadId);
    }

    /**
     * Loads a stored cursor.
     *
     * @param string $key the cache key of the cursor
     *
     * @return SendCursor the stored cursor, or a new cursor when none is stored or the stored value is not a cursor
     */
    public function load(string $key): SendCursor
    {
        $value = $this->cacheProvider->getItem($key)->get();

        if (!is_array($value) || !is_int($value['contact_id'] ?? null) || !is_int($value['rescan_slot'] ?? null)) {
            return new SendCursor();
        }

        return new SendCursor($value['contact_id'], $value['rescan_slot'], true === ($value['exhausted'] ?? false), true === ($value['finished'] ?? false));
    }

    /**
     * Stores a cursor for the next run.
     *
     * @param string     $key    the cache key of the cursor
     * @param SendCursor $cursor the cursor to keep
     */
    public function save(string $key, SendCursor $cursor): void
    {
        $item = $this->cacheProvider->getItem($key);
        $item->set([
            'contact_id'  => $cursor->getContactId(),
            'rescan_slot' => $cursor->getRescanSlot(),
            'exhausted'   => $cursor->isExhausted(),
            'finished'    => $cursor->isFinished(),
        ]);
        $item->expiresAfter(self::LIFETIME);
        $this->cacheProvider->save($item);
    }

    /**
     * Returns the rescan slot a moment falls in for one cursor. Each key gets its own phase, so threads do not rescan together.
     *
     * @param string $key the cache key of the cursor
     * @param int    $now the moment, as a Unix timestamp
     *
     * @return int the slot number
     */
    public function getRescanSlot(string $key, int $now): int
    {
        $interval = $this->getRescanInterval();

        return intdiv($now + crc32($key) % $interval, $interval);
    }

    /**
     * Tells whether a run has to read the segment from its lowest contact again, to reach contacts below the cursor.
     *
     * @param SendCursor              $cursor      the stored cursor
     * @param string                  $key         the cache key of the cursor
     * @param int                     $now         the moment of the run, as a Unix timestamp
     * @param \DateTimeInterface|null $publishDown the end of the email's sending window, if it has one
     *
     * @return bool true when the last run found nothing left above the cursor, the rescan slot changed since the last read,
     *              or the send ends within one rescan interval
     */
    public function isRescanDue(SendCursor $cursor, string $key, int $now, ?\DateTimeInterface $publishDown): bool
    {
        if ($cursor->isExhausted() || $cursor->getRescanSlot() !== $this->getRescanSlot($key, $now)) {
            return true;
        }

        return null !== $publishDown && $publishDown->getTimestamp() - $now <= $this->getRescanInterval();
    }

    /**
     * Reads the rescan interval setting.
     *
     * @return int the interval in seconds, at least 1
     */
    private function getRescanInterval(): int
    {
        return max(1, (int) $this->coreParametersHelper->get('email_broadcast_cursor_rescan_interval', 300));
    }
}
