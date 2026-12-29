<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\EmailBundle\Helper\MarketingEmailLock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class MarketingEmailLockTest extends \PHPUnit\Framework\TestCase
{
    private string $runDirectory;

    protected function setUp(): void
    {
        $this->runDirectory = sys_get_temp_dir().'/mautic-marketing-email-lock-'.bin2hex(random_bytes(6));
        mkdir($this->runDirectory, 0775, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->runDirectory);
    }

    public function testDifferentContactsCanRunInParallelButTheSameContactCannot(): void
    {
        $first = $this->createLockService();
        $second = $this->createLockService();

        $firstContact = $first->acquire([10], 1);
        $secondContact = $second->acquire([10], 2);
        $sameContact  = $second->acquire([10], 1);
        $this->assertNull($first->acquire([10], 1));

        $this->assertNotNull($firstContact);
        $this->assertNotNull($secondContact);
        $this->assertNull($sameContact);

        $first->release($firstContact);
        $second->release($secondContact);
    }

    public function testMultipleEmailLocksAreAcquiredInStableOrderAndRolledBack(): void
    {
        $first  = $this->createLockService();
        $second = $this->createLockService();

        $firstLocks = $first->acquire([20, 10], 7);
        $this->assertNotNull($firstLocks);
        $this->assertNull($second->acquire([10, 20], 7));

        $first->release($firstLocks);
        $secondLocks = $second->acquire([10, 20], 7);
        $this->assertIsArray($secondLocks);
        $second->release($secondLocks);
    }

    public function testLargeBatchesBoundHandlesAndPersistentFiles(): void
    {
        $service = $this->createLockService();
        $other = $this->createLockService();
        $batch = [];
        for ($contact = 1; $contact <= 2000; ++$contact) {
            $batch[] = $service->acquire([10, 20], $contact);
            $this->assertNotNull($batch[array_key_last($batch)]);
        }
        $this->assertLessThanOrEqual(64, count(glob($this->runDirectory.'/run/*') ?: []));
        $this->assertNull($other->acquire([10], 1));
        foreach ($batch as $locks) {
            $service->release($locks);
        }
        $locks = $other->acquire([10], 1);
        $this->assertNotNull($locks);
        $other->release($locks);
    }

    public function testRefreshKeepsOwnershipAndFailsAfterOwnershipIsLost(): void
    {
        $clock = new MockClock('2026-01-01');
        $service = $this->createLockService($clock);
        $other = $this->createLockService();
        $locks = $service->acquire([10], 1);
        $this->assertNotNull($locks);
        $clock->sleep(61);
        $service->refresh();
        $this->assertNull($other->acquire([10], 1));
        // Simulate an expired/deleted ownership token without waiting an hour.
        $locks[0]->release();
        $clock->sleep(61);
        try {
            $service->refresh();
            $this->fail('Lost ownership must stop protected sending.');
        } catch (\RuntimeException) {
            $reacquired = $other->acquire([10], 1);
            $this->assertNotNull($reacquired);
            $other->release($reacquired);
        } finally {
            $service->release($locks);
        }
    }

    public function testReleaseFailureDoesNotRetainOtherLocksOrRecipientState(): void
    {
        $service = $this->createLockService();
        $other = $this->createLockService();
        $locks = $service->acquire([10, 20], 7);
        $this->assertIsArray($locks);
        $this->assertCount(2, $locks);
        $original = $locks[1];
        $failure = new \RuntimeException('Controlled release failure.');
        $failing = $this->createStub(\Symfony\Component\Lock\LockInterface::class);
        $failing->method('release')->willReturnCallback(static function () use ($original, $failure): never {
            $original->release();
            throw $failure;
        });

        // Substitute only the failing release boundary; other locks remain real flock locks.
        $reflection = new \ReflectionClass($service);
        $heldProperty = $reflection->getProperty('heldLocks');
        $held = $heldProperty->getValue($service);
        foreach ($held as &$lock) {
            if ($lock === $original) {
                $lock = $failing;
            }
        }
        unset($lock);
        $heldProperty->setValue($service, $held);
        $referencesProperty = $reflection->getProperty('references');
        $references = $referencesProperty->getValue($service);
        $references[spl_object_id($failing)] = $references[spl_object_id($original)];
        unset($references[spl_object_id($original)]);
        $referencesProperty->setValue($service, $references);
        $locks[1] = $failing;

        try {
            $service->release($locks);
            $this->fail('The release error must reach the caller.');
        } catch (\RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $reacquired = $other->acquire([10, 20], 7);
        $this->assertNotNull($reacquired, 'Other locks must be released despite one failure.');
        $other->release($reacquired);
        $sameWorker = $service->acquire([10, 20], 7);
        $this->assertNotNull($sameWorker, 'Recipient state must be cleared in the long-running worker.');
        $service->release($sameWorker);
    }

    public function testFailedContentionRollbackDoesNotReleaseAnotherContactStripe(): void
    {
        mkdir($this->runDirectory.'/run', 0775, true);
        $realStore = new \Symfony\Component\Lock\Store\FlockStore($this->runDirectory.'/run');
        $failure = new \RuntimeException('Controlled rollback release failure.');
        $store = $this->createStub(\Symfony\Component\Lock\PersistingStoreInterface::class);
        $store->method('save')->willReturnCallback($realStore->save(...));
        $store->method('exists')->willReturnCallback($realStore->exists(...));
        $store->method('putOffExpiration')->willReturnCallback($realStore->putOffExpiration(...));
        $store->method('delete')->willReturnCallback(static function (\Symfony\Component\Lock\Key $key) use ($realStore, $failure): void {
            $realStore->delete($key);
            if ('campaign-email-contact-stripe-25' === (string) $key) {
                throw $failure;
            }
        });

        // Only the failing store boundary is substituted; ownership uses real flock locks.
        $reflection = new \ReflectionClass(MarketingEmailLock::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('factory')->setValue($service, new \Symfony\Component\Lock\LockFactory($store));
        $reflection->getProperty('clock')->setValue($service, new MockClock('2026-01-01'));
        $other = $this->createLockService();
        $blocking = (new \Symfony\Component\Lock\LockFactory($realStore))->createLock('campaign-email-contact-stripe-50');
        $this->assertTrue($blocking->acquire());
        $original = $service->acquire([10, 20, 30], 2);
        $this->assertNotNull($original);

        try {
            try {
                $service->acquire([10, 20, 30], 4);
                $this->fail('The failed rollback must reach the caller.');
            } catch (\Symfony\Component\Lock\Exception\LockReleasingException $exception) {
                $this->assertSame($failure, $exception->getPrevious());
            }

            $this->assertNull($other->acquire([30], 2), 'Rollback must not release the stripe still held for the original contact.');
        } finally {
            $service->release($original);
            $blocking->release();
        }

        $reacquired = $other->acquire([30], 2);
        $this->assertNotNull($reacquired);
        $other->release($reacquired);
    }

    private function createLockService(?ClockInterface $clock = null): MarketingEmailLock
    {
        $paths = $this->createStub(PathsHelper::class);
        $paths->method('getSystemPath')->willReturn($this->runDirectory.'/cache');

        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturnMap([
            ['cache_adapter', 'mautic.cache.adapter.filesystem'],
        ]);

        return new MarketingEmailLock($paths, $parameters, $clock);
    }
}
