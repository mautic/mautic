<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\Tests\Unit\DTO;

use Mautic\MarketplaceBundle\DTO\PackageBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PackageBaseTest extends TestCase
{
    #[DataProvider('bannerUrls')]
    public function testBannerUrlReadsOnlyStringMetadata(mixed $bannerUrl, ?string $expected): void
    {
        $package = PackageBase::fromArray([
            'name'       => 'mautic/example-bundle',
            'banner_url' => $bannerUrl,
        ]);

        $this->assertSame($expected, $package->bannerUrl);
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function bannerUrls(): iterable
    {
        yield 'https' => ['https://example.com/banner.png', 'https://example.com/banner.png'];
        yield 'relative path' => ['package-media/mautic/banner.png', 'package-media/mautic/banner.png'];
        yield 'not a string' => [['https://example.com/banner.png'], null];
        yield 'missing' => [null, null];
    }
}
