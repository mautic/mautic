<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Entity\AssetRepository;
use Mautic\AssetBundle\EventListener\AssetImportExportSubscriber;
use Mautic\AssetBundle\Model\AssetModel;
use Mautic\CoreBundle\Event\EntityExportEvent;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Model\AuditLogModel;
use Mautic\CoreBundle\Serializer\ImportEntityDenormalizer;
use Mautic\CoreBundle\Test\ReflectionHelper;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class AssetImportExportSubscriberTest extends TestCase
{
    #[DataProvider('disallowProvider')]
    public function testExportWritesDisallowAsBoolean(?bool $disallow, bool $expected): void
    {
        $asset = new Asset();
        ReflectionHelper::setEntityId($asset, 1);
        $asset->setTitle('Asset');
        $asset->setDisallow($disallow);

        $assetModel = $this->createStub(AssetModel::class);
        $assetModel->method('getEntity')->willReturn($asset);

        $subscriber = new AssetImportExportSubscriber(
            $assetModel,
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(AssetRepository::class),
            $this->createStub(AuditLogModel::class),
            $this->createStub(IpLookupHelper::class),
            $this->createStub(ImportEntityDenormalizer::class),
        );

        $event = new EntityExportEvent(Asset::ENTITY_NAME, 1);
        $subscriber->onAssetExport($event);

        $this->assertSame([$expected], array_column($event->getEntities()[Asset::ENTITY_NAME], 'disallow'));
    }

    /**
     * @return iterable<string, array{?bool, bool}>
     */
    public static function disallowProvider(): iterable
    {
        // Builds with setDisallow(bool) cannot import a null
        yield 'null is exported as false' => [null, false];
        yield 'false stays false' => [false, false];
        yield 'true stays true' => [true, true];
    }
}
