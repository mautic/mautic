<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\DependencyInjection\EnvProcessor;

use Mautic\CoreBundle\DependencyInjection\EnvProcessor\JsonResolveProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\EnvVarProcessor;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

final class JsonResolveProcessorTest extends TestCase
{
    /**
     * @param array<mixed> $settings
     * @param array<mixed> $expectedSettings
     */
    #[DataProvider('provideSettings')]
    public function testEachTextIsResolved(array $settings, array $expectedSettings): void
    {
        $this->assertSame($expectedSettings, $this->readSettings(json_encode($settings, JSON_THROW_ON_ERROR)));
    }

    /**
     * @return iterable<string, array{array<mixed>, array<mixed>}>
     */
    public static function provideSettings(): iterable
    {
        yield 'parameter' => [['%kernel.environment%'], ['test']];
        yield 'parameter inside a text' => [['path' => '/var/%kernel.environment%/cache'], ['path' => '/var/test/cache']];
        yield 'parameter in a key' => [['%kernel.environment%' => 1], ['test' => 1]];
        yield 'parameter in a list inside the list' => [['options' => ['parameters' => ['%kernel.environment%']]], ['options' => ['parameters' => ['test']]]];
        yield 'parameter with a double quote' => [['password' => '%double_quote%'], ['password' => 'a"b']];
        yield 'parameter with a backslash' => [['password' => '%backslash%'], ['password' => 'a\b']];
        yield 'environment variable' => [['password' => '%env(PASSWORD)%'], ['password' => 'a"b\c']];
        yield 'environment variable with a prefix' => [['%env(strrev:PASSWORD)%'], ['c\b"a']];
        yield 'two percent signs stand for one' => [['a%%2Fb%%2Fc', '%%kernel.environment%%'], ['a%2Fb%2Fc', '%kernel.environment%']];
        yield 'one percent sign' => [['a%2Fb'], ['a%2Fb']];
        yield 'no parameter between two percent signs' => [['a%2Fb%2Fc'], ['a%2Fb%2Fc']];
        yield 'parameter that is no text' => [['%list%'], ['%list%']];
        yield 'one percent sign in each of two texts' => [['50%', '20%'], ['50%', '20%']];
        yield 'values that are no text' => [[1, 1.5, true, null, []], [1, 1.5, true, null, []]];
    }

    public function testNullStaysNull(): void
    {
        $this->assertNull($this->readSettings('null'));
    }

    #[DataProvider('provideTextsWithListsFromTheEnvironment')]
    public function testEnvironmentVariableCanHoldTheWholeListOrAPartOfIt(string $settings): void
    {
        $this->assertSame(['one', 'two'], $this->readSettings($settings));
    }

    /**
     * @return iterable<string, string[]>
     */
    public static function provideTextsWithListsFromTheEnvironment(): iterable
    {
        yield 'whole list' => ['%env(LIST)%'];
        yield 'part of the list' => ['["one", %env(LAST_ITEM)%]'];
    }

    public function testTextThatIsNoJsonIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid JSON in env var');

        $this->readSettings('one, two');
    }

    /**
     * Reads the settings from an environment variable, like the container does.
     *
     * @return array<mixed>|null
     */
    private function readSettings(string $settings): ?array
    {
        $container            = new Container(new ParameterBag(['kernel.environment' => 'test', 'double_quote' => 'a"b', 'backslash' => 'a\b', 'list' => []]));
        $symfonyProcessor     = new EnvVarProcessor($container);
        $environmentVariables = ['SETTINGS' => $settings, 'PASSWORD' => 'a"b\c', 'LIST' => '["one", "two"]', 'LAST_ITEM' => '"two"'];

        $getEnv = static function (string $name) use (&$getEnv, $symfonyProcessor, $environmentVariables): mixed {
            if (isset($environmentVariables[$name])) {
                return $environmentVariables[$name];
            }

            [$prefix, $nameWithoutPrefix] = explode(':', $name, 2);

            return 'strrev' === $prefix ? strrev($getEnv($nameWithoutPrefix)) : $symfonyProcessor->getEnv($prefix, $nameWithoutPrefix, $getEnv);
        };

        return (new JsonResolveProcessor(new ContainerBag($container)))->getEnv('jsonResolve', 'SETTINGS', $getEnv);
    }
}
