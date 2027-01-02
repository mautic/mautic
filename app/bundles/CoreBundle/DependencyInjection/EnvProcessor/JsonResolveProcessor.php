<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\DependencyInjection\EnvProcessor;

use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;

/**
 * Reads a setting that holds a list. Unlike "json:resolve:", it decodes the JSON first and then puts the values of parameters
 * and environment variables in each text. So these values can hold any character, and two percent signs that have no
 * parameter's name between them stay as they are.
 *
 * A setting that is no JSON yet, for example because an environment variable holds the whole list, still uses "json:resolve:".
 */
final readonly class JsonResolveProcessor implements EnvVarProcessorInterface
{
    public function __construct(
        private ContainerBagInterface $parameters,
    ) {
    }

    /**
     * @return array<mixed>|null
     */
    public function getEnv(string $prefix, string $name, \Closure $getEnv): ?array
    {
        $settings = json_decode((string) $getEnv($name), true);

        return is_array($settings) ? $this->resolveList($settings, $getEnv) : $getEnv('json:resolve:'.$name);
    }

    public static function getProvidedTypes(): array
    {
        return [
            'jsonResolve' => 'array',
        ];
    }

    /**
     * @param array<mixed> $list
     *
     * @return array<mixed>
     */
    private function resolveList(array $list, \Closure $getEnv): array
    {
        $resolvedList = [];
        foreach ($list as $key => $value) {
            $resolvedKey                = is_string($key) ? $this->resolveText($key, $getEnv) : $key;
            $resolvedList[$resolvedKey] = match (true) {
                is_array($value)  => $this->resolveList($value, $getEnv),
                is_string($value) => $this->resolveText($value, $getEnv),
                default           => $value,
            };
        }

        return $resolvedList;
    }

    /**
     * Puts the value in place of each %parameter% and %env(NAME)%, and one percent sign in place of two.
     */
    private function resolveText(string $text, \Closure $getEnv): string
    {
        return (string) preg_replace_callback('/%%|%([^%\s]+)%/', function (array $match) use ($getEnv): string {
            if (!isset($match[1])) {
                return '%';
            }

            if (1 === preg_match('/^env\((.+)\)$/', $match[1], $environmentVariable)) {
                return (string) $getEnv($environmentVariable[1]);
            }

            $value = $this->parameters->has($match[1]) ? $this->parameters->get($match[1]) : null;

            return is_scalar($value) ? (string) $value : $match[0];
        }, $text);
    }
}
