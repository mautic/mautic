<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Cache;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class MiddlewareCacheWarmerTest extends TestCase
{
    private const PROCESS_COUNT = 4;

    private const WARM_UPS_PER_PROCESS = 200;

    private string $cacheDirectory;

    protected function setUp(): void
    {
        $this->cacheDirectory = sys_get_temp_dir().'/'.uniqid('middleware_cache_', true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->cacheDirectory);
    }

    public function testTheCacheFileIsCompleteWhileOtherProcessesWriteIt(): void
    {
        $processes = [];

        for ($number = 0; $number < self::PROCESS_COUNT; ++$number) {
            $processes[] = $this->startWarmUps();
        }

        foreach ($processes as $process) {
            $this->assertSame(0, $process->wait(), $process->getErrorOutput().$process->getOutput());
        }
    }

    /**
     * Starts a process that writes the cache file again and again, reads it each time and stops at the first warning.
     */
    private function startWarmUps(): Process
    {
        $code = <<<'PHP'
            [, $autoloadFile, $cacheDirectory, $warmUps] = $argv;
            require $autoloadFile;
            set_error_handler(static fn (int $level, string $message) => throw new ErrorException($message));

            for ($warmUp = 0; $warmUp < (int) $warmUps; ++$warmUp) {
                (new Mautic\CoreBundle\Cache\MiddlewareCacheWarmer('prod'))->warmUp($cacheDirectory);

                if (!is_array(include $cacheDirectory.'/middlewares.cache.php')) {
                    throw new UnexpectedValueException('The cache file is empty.');
                }
            }
            PHP;

        $process = new Process([\PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 6).'/autoload.php', $this->cacheDirectory, (string) self::WARM_UPS_PER_PROCESS]);
        $process->start();

        return $process;
    }
}
