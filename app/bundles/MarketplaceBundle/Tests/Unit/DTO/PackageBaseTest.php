<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\Tests\Unit\DTO;

use Mautic\MarketplaceBundle\DTO\PackageBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PackageBaseTest extends TestCase
{
    #[DataProvider('bannerUrls')]
    public function testBannerUrlAcceptsOnlyHttpsUrls(mixed $bannerUrl, ?string $expected): void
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
        yield 'http' => ['http://example.com/banner.png', null];
        yield 'javascript' => ['javascript:alert(1)', null];
        yield 'relative path' => ['/assets/banner.png', null];
        yield 'not a string' => [['https://example.com/banner.png'], null];
        yield 'missing' => [null, null];
    }
}
