<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Fixtures;

/**
 * A stream wrapper with two plugin folders that both look readable, but UnopenablePluginBundle fails to open, as a folder does that was removed after the check.
 */
final class UnopenableFolderStream
{
    public const PROTOCOL = 'unopenable-folder';

    private const FILE_NAMES = [
        'plugins'              => ['UnopenablePluginBundle', 'ReadablePluginBundle'],
        'ReadablePluginBundle' => ['ReadablePluginBundle.php'],
    ];

    /**
     * @var resource|null
     */
    public $context;

    /**
     * @var string[]
     */
    private array $fileNames = [];

    private int $position = 0;

    /**
     * @return array{mode: int}
     */
    public function url_stat(string $path): array
    {
        return ['mode' => str_ends_with($path, '.php') ? 0100444 : 0040555];
    }

    public function dir_opendir(string $path): bool
    {
        $this->fileNames = self::FILE_NAMES[basename($path)] ?? [];

        return [] !== $this->fileNames;
    }

    public function dir_readdir(): string|false
    {
        return $this->fileNames[$this->position++] ?? false;
    }

    public function dir_rewinddir(): bool
    {
        $this->position = 0;

        return true;
    }

    public function dir_closedir(): bool
    {
        return true;
    }
}
