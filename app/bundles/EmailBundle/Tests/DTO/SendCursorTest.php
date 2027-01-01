<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\DTO;

use Mautic\EmailBundle\DTO\SendCursor;
use PHPUnit\Framework\TestCase;

final class SendCursorTest extends TestCase
{
    /**
     * Checks that a new cursor sits before the first contact and puts no lower bound on the first batch.
     */
    public function testStartsBeforeTheFirstContact(): void
    {
        $cursor = new SendCursor();

        $this->assertSame(0, $cursor->getContactId());
        $this->assertNull($cursor->getNextMinContactId());
    }

    /**
     * Checks that the cursor moves to the highest contact of a sent batch, whatever the order of the batch.
     */
    public function testMovesToTheHighestSentContact(): void
    {
        $cursor = new SendCursor()->withSentBatch([3, 7, 5], []);

        $this->assertSame(7, $cursor->getContactId());
        $this->assertSame(8, $cursor->getNextMinContactId());
    }

    /**
     * Checks that a failed contact at the top of a batch keeps the cursor below it, so the next batch fetches it again.
     */
    public function testStaysBelowAFailedTopContact(): void
    {
        $cursor = new SendCursor()->withSentBatch([3, 5, 7], [7]);

        $this->assertSame(5, $cursor->getContactId());
    }

    /**
     * Checks that a failed contact in the middle of a batch does not hold the cursor back.
     */
    public function testPassesAFailedMiddleContact(): void
    {
        $cursor = new SendCursor()->withSentBatch([3, 5, 7], [5]);

        $this->assertSame(7, $cursor->getContactId());
    }

    /**
     * Checks that the cursor keeps its place after an empty batch or a batch where every contact failed.
     */
    public function testKeepsItsPlaceWhenNothingWasSent(): void
    {
        $cursor = new SendCursor(4);

        $this->assertSame($cursor, $cursor->withSentBatch([], []));
        $this->assertSame($cursor, $cursor->withSentBatch([5, 6], [5, 6]));
    }

    /**
     * Checks that a new cursor has not read the segment from its lowest contact yet.
     */
    public function testStartsWithNoRescanSlot(): void
    {
        $this->assertSame(-1, new SendCursor()->getRescanSlot());
    }

    /**
     * Checks that moving past a batch keeps the rescan slot of the cursor.
     */
    public function testKeepsTheRescanSlotAfterABatch(): void
    {
        $cursor = new SendCursor(4, 9)->withSentBatch([5, 6], []);

        $this->assertSame(6, $cursor->getContactId());
        $this->assertSame(9, $cursor->getRescanSlot());
    }

    /**
     * Checks that the cursor moves up to a higher contact id and keeps its rescan slot.
     */
    public function testMovesUpToAHigherContactId(): void
    {
        $cursor = new SendCursor(4, 9)->withContactIdAtLeast(20);

        $this->assertSame(20, $cursor->getContactId());
        $this->assertSame(9, $cursor->getRescanSlot());
    }

    /**
     * Checks that the cursor is never moved down to a lower contact id.
     */
    public function testNeverMovesDownToALowerContactId(): void
    {
        $cursor = new SendCursor(20, 9);

        $this->assertSame($cursor, $cursor->withContactIdAtLeast(4));
        $this->assertSame($cursor, $cursor->withContactIdAtLeast(20));
    }

    /**
     * Checks that a cursor is not exhausted until it is marked so, and keeps its place and slot when marked.
     */
    public function testIsExhaustedOnlyWhenMarked(): void
    {
        $cursor    = new SendCursor(20, 9);
        $exhausted = $cursor->withExhausted();

        $this->assertFalse($cursor->isExhausted());
        $this->assertTrue($exhausted->isExhausted());
        $this->assertSame(20, $exhausted->getContactId());
        $this->assertSame(9, $exhausted->getRescanSlot());
    }

    /**
     * Checks that moving up to the segment top keeps the exhausted mark, and a sent batch clears it.
     */
    public function testSentBatchClearsTheExhaustedMark(): void
    {
        $exhausted = new SendCursor(20, 9)->withExhausted();

        $this->assertTrue($exhausted->withContactIdAtLeast(30)->isExhausted());
        $this->assertFalse($exhausted->withSentBatch([21], [])->isExhausted());
    }

    /**
     * Checks that a cursor is not finished until it is marked so, and that the mark replaces the exhausted one.
     */
    public function testIsFinishedOnlyWhenMarked(): void
    {
        $exhausted = new SendCursor(20, 9)->withExhausted();
        $finished  = $exhausted->withFinished();

        $this->assertFalse($exhausted->isFinished());
        $this->assertTrue($finished->isFinished());
        $this->assertFalse($finished->isExhausted());
        $this->assertSame(20, $finished->getContactId());
        $this->assertSame(9, $finished->getRescanSlot());
    }

    /**
     * Checks that moving up to the segment top keeps the finished mark, and a sent batch clears it.
     */
    public function testSentBatchClearsTheFinishedMark(): void
    {
        $finished = new SendCursor(20, 9)->withFinished();

        $this->assertTrue($finished->withContactIdAtLeast(30)->isFinished());
        $this->assertFalse($finished->withSentBatch([21], [])->isFinished());
    }

    /**
     * Checks that contact ids read from the database as strings move the cursor as numbers.
     */
    public function testAcceptsContactIdsAsStrings(): void
    {
        $cursor = new SendCursor()->withSentBatch(['3', '12'], ['12']);

        $this->assertSame(3, $cursor->getContactId());
    }
}
