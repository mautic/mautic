<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\Tests\Unit\Service;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\MarketplaceBundle\Service\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    #[DataProvider('catalogBanners')]
    public function testCatalogBannerUrlAcceptsOnlyPlainMediaPaths(?string $banner, ?string $expected): void
    {
        $config = new Config($this->parameters('https://cdn.example/mautic'));

        $this->assertSame($expected, $config->getCatalogBannerUrl($banner));
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function catalogBanners(): iterable
    {
        yield 'plain media path' => ['package-media/mautic/banner.png', 'https://cdn.example/mautic/package-media/mautic/banner.png'];
        yield 'dots inside a name' => ['package-media/a..b/banner.png', 'https://cdn.example/mautic/package-media/a..b/banner.png'];
        yield 'parent segment' => ['package-media/../../secret.png', null];
        yield 'parent segment before query' => ['package-media/..?x=1', null];
        yield 'parent segment before fragment' => ['package-media/../banner.png#x', null];
        yield 'backslash parent segment' => ['package-media/..\\\\..\\\\secret.png', null];
        yield 'single backslash parent segment' => ['package-media/..\\secret.png', null];
        yield 'encoded backslash parent segment' => ['package-media/..%5csecret.png', null];
        yield 'encoded slash parent segment' => ['package-media/..%2fsecret.png', null];
        yield 'control character in path' => ["package-media/.\t./secret.png", null];
        yield 'encoded parent segment' => ['package-media/%2e%2e/secret.png', null];
        yield 'current segment' => ['package-media/./banner.png', null];
        yield 'missing banner' => [null, null];
    }

    private function parameters(string $mediaUrl): CoreParametersHelper
    {
        $parameters = $this->createStub(CoreParametersHelper::class);
        $parameters->method('get')->willReturnCallback(
            static fn (string $key): mixed => Config::MARKETPLACE_MEDIA_URL === $key ? $mediaUrl : null
        );

        return $parameters;
    }
}
