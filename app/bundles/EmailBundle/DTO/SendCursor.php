<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\DTO;

/**
 * Where one thread of a segment email send stands in one segment: the highest contact id it has handled.
 */
final readonly class SendCursor
{
    /**
     * @param int  $contactId  the highest contact id handled, 0 before the first batch
     * @param int  $rescanSlot the rescan slot in which the segment was last read from its lowest contact, -1 before the first read
     * @param bool $exhausted  whether a run reading from the cursor up found nothing left, so the next run has to rescan
     * @param bool $finished   whether the last read from the lowest contact sent nothing, and nothing was sent since
     */
    public function __construct(
        private int $contactId = 0,
        private int $rescanSlot = -1,
        private bool $exhausted = false,
        private bool $finished = false,
    ) {
    }

    /**
     * Returns the highest contact id handled.
     *
     * @return int the contact id, 0 before the first batch
     */
    public function getContactId(): int
    {
        return $this->contactId;
    }

    /**
     * Returns the rescan slot in which the segment was last read from its lowest contact.
     *
     * @return int the slot, -1 before the first read
     */
    public function getRescanSlot(): int
    {
        return $this->rescanSlot;
    }

    /**
     * Tells whether a run reading from the cursor up found nothing left in the segment.
     *
     * @return bool true when the next run has to read the segment from its lowest contact
     */
    public function isExhausted(): bool
    {
        return $this->exhausted;
    }

    /**
     * Tells whether the last read from the lowest contact sent nothing, and nothing was sent since.
     *
     * @return bool true when the segment is not read from its lowest contact again before the next rescan slot
     */
    public function isFinished(): bool
    {
        return $this->finished;
    }

    /**
     * Returns the lowest contact id the next batch is fetched from.
     *
     * @return int|null the contact id right above the cursor, or null before the first batch
     */
    public function getNextMinContactId(): ?int
    {
        return $this->contactId > 0 ? $this->contactId + 1 : null;
    }

    /**
     * Moves the cursor past a sent batch, to the highest contact id of the batch that did not fail.
     *
     * @param array<int|string> $contactIds       the contact ids of the batch
     * @param array<int|string> $failedContactIds the contact ids of the batch that failed
     *
     * @return self the cursor after the batch, unchanged when every contact failed or the batch was empty
     */
    public function withSentBatch(array $contactIds, array $failedContactIds): self
    {
        $sent = array_diff(array_map(intval(...), $contactIds), array_map(intval(...), $failedContactIds));

        return [] === $sent ? $this : new self(max($sent), $this->rescanSlot);
    }

    /**
     * Moves the cursor up to a contact id, never down.
     *
     * @param int $contactId the contact id the cursor has to reach
     *
     * @return self the cursor at the higher of its contact id and the given one
     */
    public function withContactIdAtLeast(int $contactId): self
    {
        return $contactId > $this->contactId ? new self($contactId, $this->rescanSlot, $this->exhausted, $this->finished) : $this;
    }

    /**
     * Marks that nothing was left above the cursor, so the next run reads the segment from its lowest contact.
     *
     * @return self the exhausted cursor
     */
    public function withExhausted(): self
    {
        return new self($this->contactId, $this->rescanSlot, true);
    }

    /**
     * Marks that a read from the lowest contact sent nothing, so the next runs only read above the cursor until the next rescan slot.
     *
     * @return self the finished cursor
     */
    public function withFinished(): self
    {
        return new self($this->contactId, $this->rescanSlot, false, true);
    }
}
