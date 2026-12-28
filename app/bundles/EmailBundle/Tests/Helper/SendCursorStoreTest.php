<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Helper;

use Mautic\CacheBundle\Cache\CacheProviderInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\DTO\SendCursor;
use Mautic\EmailBundle\Helper\SendCursorStore;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class SendCursorStoreTest extends TestCase
{
    private const int INTERVAL = 300;

    private ArrayAdapter $cache;

    private SendCursorStore $store;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();

        $cacheProvider = $this->createStub(CacheProviderInterface::class);
        $cacheProvider->method('getItem')->willReturnCallback(fn (string $key): CacheItemInterface => $this->cache->getItem($key));
        $cacheProvider->method('save')->willReturnCallback(fn (CacheItemInterface $item): bool => $this->cache->save($item));

        $coreParametersHelper = $this->createStub(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->willReturnCallback(
            static fn (string $name, mixed $default = null): mixed => 'email_broadcast_cursor_rescan_interval' === $name ? self::INTERVAL : $default
        );

        $this->store = new SendCursorStore($cacheProvider, $coreParametersHelper);
    }

    /**
     * Checks that one key is built per email, segment, thread count and thread.
     */
    public function testBuildsOneKeyPerThreadOfASegment(): void
    {
        $this->assertSame('mautic.email.send_cursor.1.2.10.3', $this->store->getKey(1, 2, 10, 3));
        $this->assertSame('mautic.email.send_cursor.1.2.0.0', $this->store->getKey(1, 2, null, null));
    }

    /**
     * Checks that a key with nothing stored loads as a new cursor.
     */
    public function testLoadsANewCursorWhenNothingIsStored(): void
    {
        $cursor = $this->store->load('mautic.email.send_cursor.1.2.0.0');

        $this->assertSame(0, $cursor->getContactId());
        $this->assertSame(-1, $cursor->getRescanSlot());
    }

    /**
     * Checks that a saved cursor loads back with its contact id and rescan slot.
     */
    public function testSavesAndLoadsACursor(): void
    {
        $this->store->save('mautic.email.send_cursor.1.2.0.0', new SendCursor(42, 7));

        $cursor = $this->store->load('mautic.email.send_cursor.1.2.0.0');

        $this->assertSame(42, $cursor->getContactId());
        $this->assertSame(7, $cursor->getRescanSlot());
    }

    /**
     * Checks that the exhausted mark is stored, and that a value stored without it loads as not exhausted.
     */
    public function testStoresTheExhaustedMark(): void
    {
        $this->store->save('mautic.email.send_cursor.1.2.0.0', new SendCursor(42, 7)->withExhausted());

        $item = $this->cache->getItem('mautic.email.send_cursor.1.3.0.0');
        $item->set(['contact_id' => 42, 'rescan_slot' => 7]);
        $this->cache->save($item);

        $this->assertTrue($this->store->load('mautic.email.send_cursor.1.2.0.0')->isExhausted());
        $this->assertFalse($this->store->load('mautic.email.send_cursor.1.3.0.0')->isExhausted());
    }

    /**
     * Checks that the finished mark is stored, and that a finished cursor waits for the next slot.
     */
    public function testFinishedCursorWaitsForTheNextSlot(): void
    {
        $key = 'mautic.email.send_cursor.1.2.0.0';
        $now = 1_800_000_000;
        $this->store->save($key, new SendCursor(42, $this->store->getRescanSlot($key, $now))->withFinished());

        $cursor = $this->store->load($key);

        $this->assertTrue($cursor->isFinished());
        $this->assertFalse($this->store->isRescanDue($cursor, $key, $now, null));
        $this->assertTrue($this->store->isRescanDue($cursor, $key, $now + self::INTERVAL, null));
    }

    /**
     * Checks that an exhausted cursor makes a rescan due within its own slot.
     */
    public function testRescanIsDueForAnExhaustedCursor(): void
    {
        $key    = 'mautic.email.send_cursor.1.2.0.0';
        $now    = 1_800_000_000;
        $cursor = new SendCursor(42, $this->store->getRescanSlot($key, $now));

        $this->assertFalse($this->store->isRescanDue($cursor, $key, $now, null));
        $this->assertTrue($this->store->isRescanDue($cursor->withExhausted(), $key, $now, null));
    }

    /**
     * Checks that a stored value that is not a cursor loads as a new cursor.
     */
    public function testLoadsANewCursorFromAMalformedValue(): void
    {
        $item = $this->cache->getItem('mautic.email.send_cursor.1.2.0.0');
        $item->set(['contact_id' => '42']);
        $this->cache->save($item);

        $cursor = $this->store->load('mautic.email.send_cursor.1.2.0.0');

        $this->assertSame(0, $cursor->getContactId());
        $this->assertSame(-1, $cursor->getRescanSlot());
    }

    /**
     * Checks that a rescan is due once the slot of the key changes, and not before.
     */
    public function testRescanIsDueWhenTheSlotChanges(): void
    {
        $key    = 'mautic.email.send_cursor.1.2.0.0';
        $now    = 1_800_000_000;
        $cursor = new SendCursor(42, $this->store->getRescanSlot($key, $now));

        $this->assertFalse($this->store->isRescanDue($cursor, $key, $now, null));
        $this->assertTrue($this->store->isRescanDue($cursor, $key, $now + self::INTERVAL, null));
    }

    /**
     * Checks that a new cursor, and a cursor from a later slot after the clock went back, both make a rescan due.
     */
    public function testRescanIsDueForANewCursorOrAClockMovedBack(): void
    {
        $key = 'mautic.email.send_cursor.1.2.0.0';
        $now = 1_800_000_000;

        $this->assertTrue($this->store->isRescanDue(new SendCursor(), $key, $now, null));
        $this->assertTrue($this->store->isRescanDue(new SendCursor(42, $this->store->getRescanSlot($key, $now) + 1), $key, $now, null));
    }

    /**
     * Checks that every run rescans within one interval of the end of the send, so no contact below the cursor is left behind.
     */
    public function testRescanIsDueNearTheEndOfTheSend(): void
    {
        $key    = 'mautic.email.send_cursor.1.2.0.0';
        $now    = 1_800_000_000;
        $cursor = new SendCursor(42, $this->store->getRescanSlot($key, $now));

        $this->assertTrue($this->store->isRescanDue($cursor, $key, $now, new \DateTimeImmutable()->setTimestamp($now + self::INTERVAL - 1)));
        $this->assertFalse($this->store->isRescanDue($cursor, $key, $now, new \DateTimeImmutable()->setTimestamp($now + self::INTERVAL + 1)));
    }

    /**
     * Checks that two threads of the same send change slot at different moments, so they do not rescan together.
     */
    public function testThreadsRescanAtDifferentMoments(): void
    {
        $first  = $this->store->getKey(1, 1, 2, 1);
        $second = $this->store->getKey(1, 1, 2, 2);
        $start  = 1_800_000_000;

        $changes = static function (SendCursorStore $store, string $key, int $start): array {
            $moments = [];
            for ($now = $start; $now < $start + self::INTERVAL; ++$now) {
                if ($store->getRescanSlot($key, $now) !== $store->getRescanSlot($key, $now + 1)) {
                    $moments[] = $now;
                }
            }

            return $moments;
        };

        $firstChanges  = $changes($this->store, $first, $start);
        $secondChanges = $changes($this->store, $second, $start);

        $this->assertCount(1, $firstChanges);
        $this->assertCount(1, $secondChanges);
        $this->assertNotSame($firstChanges, $secondChanges);
    }
}
