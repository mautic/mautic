<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\DependencyInjection\EnvProcessor;

use Mautic\CoreBundle\DependencyInjection\EnvProcessor\JsonResolveProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\EnvVarProcessor;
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
        $this->assertSame($expectedSettings, $this->readSettings($settings));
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
        $this->assertNull($this->readSettings(null));
    }

    /**
     * Reads the settings from an environment variable, like the container does.
     *
     * @param array<mixed>|null $settings
     *
     * @return array<mixed>|null
     */
    private function readSettings(?array $settings): ?array
    {
        $container            = new Container(new ParameterBag(['kernel.environment' => 'test', 'double_quote' => 'a"b', 'backslash' => 'a\b', 'list' => []]));
        $symfonyProcessor     = new EnvVarProcessor($container);
        $environmentVariables = ['SETTINGS' => json_encode($settings, JSON_THROW_ON_ERROR), 'PASSWORD' => 'a"b\c'];

        $getEnv = static fn (string $name): mixed => match ($name) {
            'json:SETTINGS'   => $symfonyProcessor->getEnv('json', 'SETTINGS', static fn (string $name): string => $environmentVariables[$name]),
            'strrev:PASSWORD' => strrev($environmentVariables['PASSWORD']),
            default           => $environmentVariables[$name],
        };

        return (new JsonResolveProcessor(new ContainerBag($container)))->getEnv('jsonResolve', 'SETTINGS', $getEnv);
    }
}
