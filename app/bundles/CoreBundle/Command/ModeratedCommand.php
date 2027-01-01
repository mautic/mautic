<?php

namespace Mautic\CoreBundle\Command;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\RedisStore;

abstract class ModeratedCommand extends Command
{
    public const string MODE_PID   = 'pid';

    public const string MODE_FLOCK = 'flock';

    public const string MODE_REDIS = 'redis';

    protected string $moderationKey = '';

    protected string $moderationMode = '';

    protected ?string $runDirectory = null;

    protected ?float $lockExpiration = null;

    protected ?string $lockFile = null;

    private ?LockInterface $lock = null;

    /**
     * @var OutputInterface
     */
    protected $output;

    public function __construct(
        protected PathsHelper $pathsHelper,
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
        parent::__construct();
    }

    /**
     * Set moderation options.
     */
    protected function configure(): void
    {
        $this
            ->addOption('--bypass-locking', null, InputOption::VALUE_NONE, 'Bypass locking.')
            ->addOption(
                '--timeout',
                '-t',
                InputOption::VALUE_REQUIRED,
                'If getmypid() is disabled on this system, lock files will be used. This option will assume the process is dead after the specified number of seconds and will execute anyway. This is disabled by default.'
            )
            ->addOption(
                '--lock_mode',
                '-x',
                InputOption::VALUE_REQUIRED,
                'Allowed value are "pid", "flock" or redis. By default, lock will try with pid, if not available will use file system',
                self::MODE_PID
            )
            ->addOption('--force', '-f', InputOption::VALUE_NONE, 'Deprecated; use --bypass-locking instead.');
    }

    protected function checkRunStatus(InputInterface $input, OutputInterface $output, string $moderationKey = ''): bool
    {
        // Bypass locking
        if ((bool) $input->getOption('bypass-locking') || (bool) $input->getOption('force')) {
            return true;
        }

        $this->output = $output;

        $timeout              = $input->getOption('timeout');
        $this->lockExpiration = null !== $timeout ? (float) $timeout : null;

        $this->moderationMode = $input->getOption('lock_mode');
        if (!in_array($this->moderationMode, [self::MODE_PID, self::MODE_FLOCK, self::MODE_REDIS])) {
            $output->writeln('<error>Unknown locking method specified.</error>');

            return false;
        }

        // Allow multiple runs of the same command if executing different IDs, etc
        $this->moderationKey = $this->getName().$moderationKey;
        if (in_array($this->moderationMode, [self::MODE_PID, self::MODE_FLOCK])) {
            $this->createRunDirectory();
        }

        // Check if the command is currently running
        if (!$this->checkStatus()) {
            $output->writeln('<error>Script in progress. Can force execution by using --bypass-locking.</error>');

            return false;
        }

        return true;
    }

    /**
     * Complete this run.
     */
    protected function completeRun(): void
    {
        if ($this->lock) {
            $this->lock->release();
        }

        // Attempt to keep things tidy
        if ($this->lockFile && file_exists($this->lockFile)) {
            unlink($this->lockFile);
        }
    }

    private function checkStatus(): bool
    {
        if (self::MODE_PID === $this->moderationMode && $this->isPidSupported()) {
            return $this->checkPid();
        }

        return $this->checkFlock();
    }

    private function checkPid(): bool
    {
        $this->lockFile = sprintf(
            '%s/sf.%s.%s.lock',
            $this->runDirectory,
            preg_replace('/[^a-z0-9\._-]+/i', '-', $this->moderationKey),
            hash('sha256', $this->moderationKey)
        );

        // Check if the PID is still running
        error_clear_last();
        $fp = @fopen($this->lockFile, 'c+');
        if (false === $fp) {
            // This needs to throw an exception in order to not silently fail when there is an issue.
            // Returning false here would report a permanent misconfiguration as ordinary lock
            // contention, which every caller maps to a successful exit code.
            throw new \RuntimeException(sprintf('%s could not be opened (%s). Check that the run directory is writable by the user running this command.', $this->lockFile, error_get_last()['message'] ?? 'reason unknown'));
        }

        if (!flock($fp, LOCK_EX)) {
            $this->output->writeln("<error>Failed to lock {$this->lockFile}.</error>");

            return false;
        }

        $pid = fgets($fp, 8192);
        if ($pid && posix_getpgid((int) $pid)) {
            $this->output->writeln('<info>Script with pid '.$pid.' in progress.</info>');

            flock($fp, LOCK_UN);
            fclose($fp);

            return false;
        }

        // Write current PID to lock file
        ftruncate($fp, 0);
        rewind($fp);

        fwrite($fp, (string) getmypid());
        fflush($fp);

        flock($fp, LOCK_UN);
        fclose($fp);

        return true;
    }

    private function checkFlock(): bool
    {
        $this->lock = $this->createLockFactory($this->moderationMode)->createLock($this->moderationKey, $this->lockExpiration);

        return $this->lock->acquire();
    }

    /**
     * Creates locks in the store that the lock of the run uses: Redis, or else the run directory of this installation.
     */
    protected function createLockFactory(string $lockMode): LockFactory
    {
        switch ($lockMode) {
            case self::MODE_REDIS:
                $cacheAdapterConfig = $this->coreParametersHelper->get('cache_adapter_redis');
                $redisDsn           = $cacheAdapterConfig['dsn'] ?? null;
                $redisOptions       = $cacheAdapterConfig['options'] ?? [];
                $redis              = RedisAdapter::createConnection($redisDsn, $redisOptions);
                $store              = new RedisStore($redis, $this->lockExpiration ?? 3600);
                break;
            default:
                $this->createRunDirectory();
                $store = new FlockStore($this->runDirectory);
        }

        return new LockFactory($store);
    }

    /**
     * Sets up the directory of the lock and pid files. An error must not go unnoticed, so it throws an exception.
     */
    private function createRunDirectory(): void
    {
        $this->runDirectory ??= $this->pathsHelper->getSystemPath('cache').'/../run';

        if (!file_exists($this->runDirectory) && !@mkdir($this->runDirectory)) {
            throw new \RuntimeException($this->runDirectory.' could not be created.');
        }
    }

    public function isPidSupported(): bool
    {
        // getmypid may be disabled and posix_getpgid is not available on Windows machines
        if (!function_exists('getmypid') || !function_exists('posix_getpgid')) {
            return false;
        }

        $disabled = explode(',', ini_get('disable_functions'));

        return !in_array('getmypid', $disabled) && !in_array('posix_getpgid', $disabled);
    }
}
