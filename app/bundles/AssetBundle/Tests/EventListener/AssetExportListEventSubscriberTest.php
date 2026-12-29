<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests\EventListener;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Event\AssetExportListEvent;
use Mautic\AssetBundle\EventListener\AssetExportListEventSubscriber;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AssetExportListEventSubscriberTest extends TestCase
{
    /**
     * Checks that the export takes the asset file from the configured upload directory.
     */
    #[DataProvider('uploadDirProvider')]
    public function testListsAssetFilesOfTheUploadDir(string $uploadDir): void
    {
        $event = $this->dispatchForAssets($uploadDir, [['storage_location' => 'local', 'path' => 'guide.pdf']]);

        $this->assertSame(['/srv/uploads/guide.pdf'], $event->getList());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function uploadDirProvider(): iterable
    {
        yield 'without a trailing slash' => ['/srv/uploads'];
        yield 'with a trailing slash' => ['/srv/uploads/'];
    }

    /**
     * Checks that assets without a local file add nothing to the export.
     */
    public function testIgnoresAssetsWithoutALocalFile(): void
    {
        $event = $this->dispatchForAssets('/srv/uploads', [
            ['storage_location' => 'remote', 'path' => null, 'remote_path' => 'https://example.com/guide.pdf'],
            ['storage_location' => 'local', 'path' => ''],
        ]);

        $this->assertSame([], $event->getList());
    }

    /**
     * Returns the event after the subscriber handled an export of the given assets.
     *
     * @param list<array<string, string|null>> $assets
     */
    private function dispatchForAssets(string $uploadDir, array $assets): AssetExportListEvent
    {
        $coreParametersHelper = $this->createStub(CoreParametersHelper::class);
        $coreParametersHelper->method('get')->willReturnMap([['upload_dir', null, $uploadDir]]);

        // @phpstan-ignore argument.type
        $event = new AssetExportListEvent([[Asset::ENTITY_NAME => $assets]]);
        (new AssetExportListEventSubscriber($coreParametersHelper))->onExportList($event);

        return $event;
    }
}
