<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Command;

use Mautic\CoreBundle\Command\ModeratedCommand;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\Tests\Unit\Command\src\FakeModeratedCommand;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

final class ModeratedCommandTest extends TestCase
{
    public function testCompleteRunReleasesRemainingAndMainLocksAfterAnError(): void
    {
        $failure = new \RuntimeException('Email lock release failed');
        $emailLock = $this->createMock(LockInterface::class);
        $emailLock->expects($this->once())->method('release')->willThrowException($failure);
        $mainLock = $this->createMock(LockInterface::class);
        $mainLock->expects($this->once())->method('release');
        (new \ReflectionProperty(ModeratedCommand::class, 'locks'))->setValue($this->fakeModeratedCommand, [$mainLock, $emailLock]);
        $this->fakeModeratedCommand->setLock($mainLock);
        file_put_contents($this->lockFilePath, 'owned cleanup test');

        try {
            $this->fakeModeratedCommand->forceCompleteRun();
            $this->fail('The first release failure must be reported after cleanup');
        } catch (\RuntimeException $exception) {
            $this->assertSame($failure, $exception);
        }

        $this->assertSame([], (new \ReflectionProperty(ModeratedCommand::class, 'locks'))->getValue($this->fakeModeratedCommand));
        $this->assertFileDoesNotExist($this->lockFilePath);
    }

    private string $lockFilePath;

    /**
     * @var MockObject&CoreParametersHelper
     */
    private MockObject $coreParametersHelper;

    /**
     * @var MockObject&InputInterface
     */
    private MockObject $input;

    /**
     * @var MockObject&PathsHelper
     */
    private MockObject $pathsHelper;

    private NullOutput $output;

    private FakeModeratedCommand $fakeModeratedCommand;

    protected function setUp(): void
    {
        $this->lockFilePath         = sys_get_temp_dir().'/test_lock_file.lock';
        $this->input                = $this->createMock(InputInterface::class);
        $this->pathsHelper          = $this->createMock(PathsHelper::class);
        $this->coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $this->output               = new NullOutput();

        $this->fakeModeratedCommand = new FakeModeratedCommand(
            $this->pathsHelper,
            $this->coreParametersHelper
        );

        $this->fakeModeratedCommand->setLockFile($this->lockFilePath);
    }

    protected function tearDown(): void
    {
        if (file_exists($this->lockFilePath)) {
            unlink($this->lockFilePath);
        }
    }

    public function testUnableToWriteLockFileThrowsAnException(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->pathsHelper->expects($this->once())
            ->method('getSystemPath')
            ->with('cache')
            ->willReturn('/does/not/exist');

        $this->input->method('getOption')
            ->willReturnCallback(
                fn (string $name): ?string => match ($name) {
                    'lock_mode' => 'file_lock',
                    default     => null,
                }
            );

        $this->fakeModeratedCommand->run($this->input, $this->output);
    }

    public function testLockByPassDoesNotAttemptToCreateALock(): void
    {
        $this->pathsHelper->expects($this->never())
            ->method('getSystemPath');

        $this->input->method('getOption')
            ->willReturnCallback(
                fn (string $name): string|true|null => match ($name) {
                    'lock_mode'      => ModeratedCommand::MODE_FLOCK,
                    'bypass-locking' => true,
                    default          => null,
                }
            );

        $this->fakeModeratedCommand->run($this->input, $this->output);
    }

    public function testDeprecatedForceOptionIsRecognized(): void
    {
        $this->pathsHelper->expects($this->never())
            ->method('getSystemPath');

        $this->input->method('getOption')
            ->willReturnCallback(
                fn (string $name): bool|string|null => match ($name) {
                    'lock_mode'      => ModeratedCommand::MODE_FLOCK,
                    'bypass-locking' => false,
                    'force'          => true,
                    default          => null,
                }
            );

        $this->fakeModeratedCommand->run($this->input, $this->output);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failedWriteLimits')]
    public function testPidLockRejectsFailedOwnerWrite(int $limit): void
    {
        if (!function_exists('posix_setrlimit') || !function_exists('pcntl_signal')) {
            $this->markTestSkipped('POSIX resource limits and signal handling are required.');
        }
        $directory = sys_get_temp_dir().'/mautic-pid-write-'.bin2hex(random_bytes(6));
        mkdir($directory);
        (new \ReflectionProperty(ModeratedCommand::class, 'runDirectory'))->setValue($this->fakeModeratedCommand, $directory);
        (new \ReflectionProperty(ModeratedCommand::class, 'output'))->setValue($this->fakeModeratedCommand, $this->output);
        $limits = posix_getrlimit();
        $softLimit = is_int($limits['soft filesize']) ? $limits['soft filesize'] : POSIX_RLIMIT_INFINITY;
        $hardLimit = is_int($limits['hard filesize']) ? $limits['hard filesize'] : POSIX_RLIMIT_INFINITY;
        $handler = pcntl_signal_get_handler(SIGXFSZ);
        pcntl_signal(SIGXFSZ, SIG_IGN);
        try {
            $this->assertTrue(posix_setrlimit(POSIX_RLIMIT_FSIZE, $limit, $hardLimit));
            $result = (new \ReflectionMethod(ModeratedCommand::class, 'checkPid'))->invoke($this->fakeModeratedCommand, 'owned-write-failure', false);
            posix_setrlimit(POSIX_RLIMIT_FSIZE, $softLimit, $hardLimit);
            foreach (glob($directory.'/*') ?: [] as $file) {
                $this->assertSame('', file_get_contents($file));
            }
            $this->assertFalse($result);
            $this->assertSame([], (new \ReflectionProperty(ModeratedCommand::class, 'lockFiles'))->getValue($this->fakeModeratedCommand));
            $this->assertTrue((new \ReflectionMethod(ModeratedCommand::class, 'checkPid'))->invoke($this->fakeModeratedCommand, 'owned-write-failure', false));
            $this->fakeModeratedCommand->forceCompleteRun();
        } finally {
            posix_setrlimit(POSIX_RLIMIT_FSIZE, $softLimit, $hardLimit);
            pcntl_signal(SIGXFSZ, $handler);
            foreach (glob($directory.'/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
        $this->assertFalse($result);
        $this->assertSame([], (new \ReflectionProperty(ModeratedCommand::class, 'lockFiles'))->getValue($this->fakeModeratedCommand));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function failedWriteLimits(): iterable
    {
        yield 'no bytes written' => [0];
        yield 'partial PID written' => [1];
    }

    public function testFileCleanupContinuesAndPreservesTheFirstReleaseError(): void
    {
        $directory = sys_get_temp_dir().'/mautic-unlink-failure-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $file = $directory.'/later.lock';
        file_put_contents($file, 'owned');
        file_put_contents($this->lockFilePath, 'owned main');
        $failure = new \RuntimeException('release failed first');
        $lock = $this->createMock(LockInterface::class);
        $lock->expects($this->once())->method('release')->willThrowException($failure);
        $this->fakeModeratedCommand->setLock($lock);
        (new \ReflectionProperty(ModeratedCommand::class, 'lockFiles'))->setValue($this->fakeModeratedCommand, [$directory, $file]);
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });
        try {
            try {
                $this->fakeModeratedCommand->forceCompleteRun();
                $this->fail('The release error must be reported after all cleanup attempts');
            } catch (\RuntimeException $exception) {
                $this->assertSame($failure, $exception);
            }
            $this->assertFileDoesNotExist($file);
            $this->assertFileDoesNotExist($this->lockFilePath);
            $this->assertSame([], (new \ReflectionProperty(ModeratedCommand::class, 'lockFiles'))->getValue($this->fakeModeratedCommand));
        } finally {
            restore_error_handler();
            if (file_exists($file)) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    public function testPidLock(): void
    {
        if (!$this->fakeModeratedCommand->isPidSupported()) {
            $this->markTestSkipped('getmypid and/or posix_getpgid are not available');
        }

        $cacheDir = __DIR__.'/resource/cache/tmp';

        $this->pathsHelper->expects($this->once())
            ->method('getSystemPath')
            ->with('cache')
            ->willReturn($cacheDir);

        $this->input->method('getOption')
            ->willReturnCallback(
                fn (string $name): string|false|null => match ($name) {
                    'lock_mode'      => ModeratedCommand::MODE_PID,
                    'bypass-locking' => false,
                    default          => null,
                }
            );

        $this->fakeModeratedCommand->run($this->input, $this->output);

        // Assert that the file lock was created
        $runDir   = $cacheDir.'/../run';
        $this->assertFileExists($runDir);

        $finder = new Finder();
        $finder->in($runDir)
            ->name('sf*')
            ->files();

        $this->assertCount(1, $finder);

        // Complete the command
        $this->fakeModeratedCommand->forceCompleteRun();

        // Clean up the files
        $finder = new Finder();
        $finder->in($runDir)
            ->name('sf*')
            ->files();

        $this->assertCount(0, $finder);

        // Cleanup
        rmdir($runDir);
    }

    public function testFileLock(): void
    {
        $cacheDir = __DIR__.'/resource/cache/tmp';

        $this->pathsHelper->expects($this->once())
            ->method('getSystemPath')
            ->with('cache')
            ->willReturn($cacheDir);

        $this->input->method('getOption')
            ->willReturnCallback(
                fn (string $name): string|false|null => match ($name) {
                    'lock_mode'      => ModeratedCommand::MODE_FLOCK,
                    'bypass-locking' => false,
                    default          => null,
                }
            );

        $this->fakeModeratedCommand->run($this->input, $this->output);

        $runDir = $cacheDir.'/../run';
        $this->assertFileExists($runDir);

        $finder = new Finder();
        $finder->in($runDir)
            ->name('sf*')
            ->files();

        $this->assertCount(1, $finder);

        // Check the file is locked
        $file        = $this->getFirstFile($finder);
        $fileHandler = fopen($file->getPathname(), 'r');
        if (flock($fileHandler, LOCK_EX | LOCK_NB)) {
            $this->fail('file is not locked');
        }
        fclose($fileHandler);

        // Finish the command
        $this->fakeModeratedCommand->forceCompleteRun();

        // Check the file is unlocked
        $fileHandler = fopen($file->getPathname(), 'r');
        if (!flock($fileHandler, LOCK_EX | LOCK_NB)) {
            $this->fail('file is still locked');
        }
        flock($fileHandler, LOCK_UN | LOCK_NB);
        fclose($fileHandler);

        // Cleanup
        unlink($file->getPathname());
        rmdir($runDir);
    }

    public function testRedisLock(): void
    {
        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->willReturn(['dsn' => '']);

        $this->input->method('getOption')
            ->willReturnCallback(
                fn (string $name): string|false|null => match ($name) {
                    'lock_mode'      => ModeratedCommand::MODE_REDIS,
                    'bypass-locking' => false,
                    default          => null,
                }
            );

        $this->expectException(\InvalidArgumentException::class);

        $this->fakeModeratedCommand->run($this->input, $this->output);
    }

    private function getFirstFile(Finder $finder): SplFileInfo
    {
        $iterator = $finder->getIterator();
        $iterator->rewind();

        return $iterator->current();
    }

    public function testCompleteRunRemovesLockFileWhenItExists(): void
    {
        // Create a dummy lock file
        file_put_contents($this->lockFilePath, 'test_lock');
        $this->assertFileExists($this->lockFilePath);

        // Mock the lock object to ensure release is called if it exists
        $lock = $this->createMock(LockInterface::class);
        $lock->expects($this->once())
            ->method('release');

        $this->fakeModeratedCommand->setLock($lock);

        // Call the completeRun method
        $this->fakeModeratedCommand->forceCompleteRun();

        // Assert that the lock file is removed
        $this->assertFileDoesNotExist($this->lockFilePath);
    }

    public function testCompleteRunDoesNothingWhenLockFileDoesNotExist(): void
    {
        $this->assertFileDoesNotExist($this->lockFilePath);

        // Mock the lock object to ensure release is called if it exists
        $lock = $this->createMock(LockInterface::class);
        $lock->expects($this->once())
            ->method('release');

        $this->fakeModeratedCommand->setLock($lock);

        // Call the completeRun method
        $this->fakeModeratedCommand->forceCompleteRun();

        // Assert that no error is thrown and file still does not exist
        $this->assertFileDoesNotExist($this->lockFilePath);
    }

    public function testCompleteRunHandlesNullLockObject(): void
    {
        // Ensure lock object is null
        $this->fakeModeratedCommand->setLock();

        // Create a dummy lock file
        file_put_contents($this->lockFilePath, 'test_lock');
        $this->assertFileExists($this->lockFilePath);

        // Call the completeRun method
        $this->fakeModeratedCommand->forceCompleteRun();

        // Assert that the lock file is removed
        $this->assertFileDoesNotExist($this->lockFilePath);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('releasedLockProvider')]
    public function testRenewalKeepsOnlyOwnedLocks(bool $rollback): void
    {
        // Like Redis, reject refresh after the ownership token was removed.
        $store = new class() extends InMemoryStore {
            public function putOffExpiration(Key $key, float $ttl): void
            {
                if (!$this->exists($key)) {
                    throw new LockConflictedException();
                }
                parent::putOffExpiration($key, $ttl);
            }
        };
        $factory = new LockFactory($store);
        $mainKey = $this->fakeModeratedCommand->getName().'-main';
        $additionalKey = $this->fakeModeratedCommand->getName().'-additional';
        $main = $factory->createLock($mainKey, 3600);
        $additional = $factory->createLock($additionalKey, 3600);
        $this->assertTrue($main->acquire());
        $this->assertTrue($additional->acquire());
        (new \ReflectionProperty(ModeratedCommand::class, 'locks'))->setValue($this->fakeModeratedCommand, [$mainKey => $main, $additionalKey => $additional]);
        $this->fakeModeratedCommand->setLock($additional);
        if ($rollback) {
            (new \ReflectionMethod(ModeratedCommand::class, 'releaseLocksFrom'))->invoke($this->fakeModeratedCommand, 1, 0);
        } else {
            $this->fakeModeratedCommand->releaseAdditional(['-additional']);
        }
        $this->fakeModeratedCommand->refreshLocks();
        $next = $factory->createLock($additionalKey);
        $this->assertTrue($next->acquire());
        $this->assertFalse($factory->createLock($mainKey)->acquire());
        $next->release();
        $this->fakeModeratedCommand->forceCompleteRun();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function releasedLockProvider(): iterable
    {
        yield 'completed additional work' => [false];
        yield 'partial acquisition rollback' => [true];
    }

    public function testAdditionalLockCanBeReusedAndIsReleasedWithTheRun(): void
    {
        $cacheDir = __DIR__.'/resource/cache/tmp';
        try {
            $this->pathsHelper->method('getSystemPath')->with('cache')->willReturn($cacheDir);
            $this->input->method('getOption')
                ->willReturnCallback(
                    fn (string $name): string|false|null => match ($name) {
                        'lock_mode'      => ModeratedCommand::MODE_FLOCK,
                        'bypass-locking' => false,
                        default          => null,
                    }
                );

            $this->assertTrue($this->fakeModeratedCommand->runWithKey($this->input, $this->output, '-main'));
            $this->assertTrue($this->fakeModeratedCommand->checkAdditional($this->input, $this->output, ['campaign-email-1']));
            $this->assertTrue($this->fakeModeratedCommand->checkAdditional($this->input, $this->output, ['campaign-email-1']));

            $this->fakeModeratedCommand->forceCompleteRun();

            $secondCommand = new FakeModeratedCommand($this->pathsHelper, $this->coreParametersHelper);
            $this->assertTrue($secondCommand->runWithKey($this->input, $this->output, '-other-main'));
            $this->assertTrue($secondCommand->checkAdditional($this->input, $this->output, ['campaign-email-1']));
            $secondCommand->forceCompleteRun();
        } finally {
            $this->removeRunDirectory($cacheDir.'/../run');
        }
    }

    public function testAdditionalLockAcquisitionRollsBackWhenAFollowingKeyIsBusy(): void
    {
        $cacheDir = __DIR__.'/resource/cache/tmp';
        try {
            $this->pathsHelper->method('getSystemPath')->with('cache')->willReturn($cacheDir);
            $this->input->method('getOption')
                ->willReturnCallback(
                    fn (string $name): string|false|null => match ($name) {
                        'lock_mode'      => ModeratedCommand::MODE_FLOCK,
                        'bypass-locking' => false,
                        default          => null,
                    }
                );

            $firstCommand  = new FakeModeratedCommand($this->pathsHelper, $this->coreParametersHelper);
            $secondCommand = new FakeModeratedCommand($this->pathsHelper, $this->coreParametersHelper);
            $this->assertTrue($firstCommand->runWithKey($this->input, $this->output, '-first-main'));
            $this->assertTrue($firstCommand->checkAdditional($this->input, $this->output, ['campaign-email-2']));
            $this->assertTrue($secondCommand->runWithKey($this->input, $this->output, '-second-main'));

            $this->assertFalse($secondCommand->checkAdditional($this->input, $this->output, ['campaign-email-1', 'campaign-email-2']));

            $thirdCommand = new FakeModeratedCommand($this->pathsHelper, $this->coreParametersHelper);
            $this->assertTrue($thirdCommand->runWithKey($this->input, $this->output, '-third-main'));
            $this->assertTrue($thirdCommand->checkAdditional($this->input, $this->output, ['campaign-email-1']));

            $thirdCommand->forceCompleteRun();
            $secondCommand->forceCompleteRun();
            $firstCommand->forceCompleteRun();
        } finally {
            $this->removeRunDirectory($cacheDir.'/../run');
        }
    }

    private function removeRunDirectory(string $runDirectory): void
    {
        foreach (glob($runDirectory.'/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        if (is_dir($runDirectory)) {
            rmdir($runDirectory);
        }
    }
}
