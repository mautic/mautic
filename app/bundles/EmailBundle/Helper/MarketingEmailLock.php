<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Helper;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\RedisStore;

/**
 * Serializes the duplicate-send check for one contact and one marketing email.
 *
 * The lock is deliberately contact-scoped so campaign workers can continue to
 * process different contacts in parallel. The same guard is used by batch and
 * real-time campaign execution paths.
 */
final class MarketingEmailLock
{
    private const STRIPE_COUNT = 64;
    private const LOCK_TTL = 3600;
    private const REFRESH_INTERVAL = 60;

    private readonly LockFactory $factory;
    private readonly ClockInterface $clock;

    /** @var array<int, LockInterface> */
    private array $heldLocks = [];

    /** @var array<int, int> */
    private array $references = [];

    /** @var array<string, true> */
    private array $activeRecipients = [];

    private int $refreshAt = 0;

    public function __construct(
        PathsHelper $pathsHelper,
        CoreParametersHelper $coreParametersHelper,
        // Do not autowire the wall-clock based framework clock into lease timing.
        #[Autowire(expression: 'null')]
        ?ClockInterface $clock = null,
        #[Autowire(expression: 'null')]
        ?LockFactory $factory = null,
    ) {
        $this->clock = $clock ?? new MonotonicClock();
        $this->factory = $factory ?? new LockFactory($this->createStore($pathsHelper, $coreParametersHelper));
    }

    /**
     * @param array<int, int> $emailIds
     *
     * @phpstan-impure
     *
     * @return array<int, LockInterface>|null
     */
    public function acquire(array $emailIds, int $contactId): ?array
    {
        $recipientKeys = [];
        foreach ($emailIds as $emailId) {
            $key = $emailId.':'.$contactId;
            if (isset($this->activeRecipients[$key])) {
                return null;
            }
            $recipientKeys[$key] = true;
        }
        $this->refresh();
        $stripes = [];
        foreach ($emailIds as $emailId) {
            if ($emailId > 0) {
                $stripe = hexdec(substr(hash('sha256', $emailId.':'.$contactId), 0, 8)) % self::STRIPE_COUNT;
                $stripes[$stripe] = $stripe;
            }
        }
        sort($stripes, SORT_NUMERIC);

        $locks = [];
        $contended = false;
        try {
            foreach ($stripes as $stripe) {
                if (isset($this->heldLocks[$stripe])) {
                    $lock = $this->heldLocks[$stripe];
                    ++$this->references[spl_object_id($lock)];
                    $locks[] = $lock;
                    continue;
                }

                // Fixed global stripes bound both flock handles and persistent
                // files independently of batch size, contacts and email count.
                // Hash collisions may defer unrelated work, never bypass the guard.
                $lock = $this->factory->createLock('campaign-email-contact-stripe-'.$stripe, self::LOCK_TTL);
                if (!$lock->acquire()) {
                    $contended = true;
                    break;
                }
                $this->heldLocks[$stripe] = $lock;
                $this->references[spl_object_id($lock)] = 1;
                $locks[] = $lock;
            }
        } catch (\Throwable $exception) {
            $this->release($locks);
            throw $exception;
        }

        // Keep contention cleanup outside the acquisition catch: a failed
        // release must not roll back shared stripe references a second time.
        if ($contended) {
            $this->release($locks);

            return null;
        }

        $this->activeRecipients += $recipientKeys;

        return $locks;
    }

    /**
     * Renew all live leases before protected sends. The interval bounds Redis
     * round trips while ensuring an expired lease fails before sending resumes.
     */
    public function refresh(): void
    {
        $now = $this->clock->now()->getTimestamp();
        if ($now < $this->refreshAt) {
            return;
        }
        foreach ($this->heldLocks as $lock) {
            if (!$lock->isAcquired()) {
                throw new LockConflictedException('A marketing email execution lock was lost.');
            }
            $lock->refresh(self::LOCK_TTL);
        }
        $this->refreshAt = $now + self::REFRESH_INTERVAL;
    }

    /**
     * @param array<int, LockInterface> $locks
     */
    public function release(array $locks): void
    {
        $firstError = null;
        foreach (array_reverse($locks) as $lock) {
            $id = spl_object_id($lock);
            if (!isset($this->references[$id]) || --$this->references[$id] > 0) {
                continue;
            }
            unset($this->references[$id]);
            $stripe = array_search($lock, $this->heldLocks, true);
            if (false !== $stripe) {
                unset($this->heldLocks[$stripe]);
            }
            try {
                $lock->release();
            } catch (\Throwable $exception) {
                $firstError ??= $exception;
            }
        }
        if ([] === $this->heldLocks) {
            $this->refreshAt = 0;
            $this->activeRecipients = [];
        }
        if (null !== $firstError) {
            throw $firstError;
        }
    }

    private function createStore(PathsHelper $pathsHelper, CoreParametersHelper $coreParametersHelper): FlockStore|RedisStore
    {
        $cacheAdapter = $coreParametersHelper->get('cache_adapter');
        if (in_array($cacheAdapter, ['mautic.cache.adapter.redis', 'mautic.cache.adapter.redis_tag_aware'], true)) {
            $cacheAdapterConfig = $coreParametersHelper->get('cache_adapter_redis');
            $redis              = RedisAdapter::createConnection(
                $cacheAdapterConfig['dsn'] ?? null,
                $cacheAdapterConfig['options'] ?? []
            );

            return new RedisStore($redis, 3600);
        }

        $cacheDirectory = $pathsHelper->getSystemPath('cache');
        if (!is_dir($cacheDirectory) && !@mkdir($cacheDirectory, 0775, true) && !is_dir($cacheDirectory)) {
            throw new \RuntimeException($cacheDirectory.' could not be created.');
        }

        $runDirectory = $cacheDirectory.'/../run';
        if (!is_dir($runDirectory) && !@mkdir($runDirectory, 0775, true) && !is_dir($runDirectory)) {
            throw new \RuntimeException($runDirectory.' could not be created.');
        }

        return new FlockStore($runDirectory);
    }
}
