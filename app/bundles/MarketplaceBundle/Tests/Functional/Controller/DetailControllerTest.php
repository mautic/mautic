<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\Tests\Functional\Controller;

use GuzzleHttp\Psr7\Response;
use Mautic\CoreBundle\Test\Guzzle\ClientMockTrait;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class DetailControllerTest extends MauticMysqlTestCase
{
    use ClientMockTrait;

    private const string BANNER_URL = 'https://marketplace-api.mautic.org/storage/v1/object/public/package-media/koco/mautic-recaptcha-bundle/banner.png';

    private const string PLACEHOLDER_URL = '/app/assets/images/placeholder-image.png';

    #[DataProvider('dataProvider')]
    public function testMarketplaceDetailPage(string $requestedPackage, int $responseCode, string $foundPackageName, string $foundPackageDesc, string $latestVersion = ''): void
    {
        $handlerStack = $this->getClientMockHandler();
        $handlerStack->append(
            new Response($responseCode, [], file_get_contents(__DIR__.'/../../ApiResponse/detail.json')) // Getting package detail from Packagist API.
        );

        $this->client->request(Request::METHOD_GET, "s/marketplace/detail/{$requestedPackage}");

        $responseContent = $this->client->getResponse()->getContent();

        self::assertResponseStatusCodeSame($responseCode);

        if ($responseCode >= 300) {
            return;
        }

        $this->assertStringContainsString($foundPackageDesc, (string) $responseContent);
        $this->assertStringContainsString($foundPackageName, (string) $responseContent);
        $this->assertStringContainsString($latestVersion, (string) $responseContent);
    }

    #[DataProvider('invalidDetailedDescriptions')]
    public function testInvalidDetailedDescriptionFallsBackToBaseDescription(mixed $description): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/detail.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($payload['package']['versions'] as &$version) {
            $version['extra']['detailed_description'] = $description;
            $version['extra']['expected_outcomes'] = ['unexpected' => 'Invalid outcomes'];
        }
        unset($version);
        $this->getClientMockHandler()->append(new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)));

        $crawler = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');
        $this->assertResponseIsSuccessful();
        $this->assertSame($payload['package']['description'], trim($crawler->filter('.marketplace-description')->text()));
        $this->assertStringNotContainsString('Invalid outcomes', $crawler->text());
        $this->assertStringNotContainsString('<script>alert(1)</script>', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function invalidDetailedDescriptions(): iterable
    {
        yield 'array' => [['unexpected' => '<script>alert(1)</script>']];
        yield 'boolean' => [true];
        yield 'number' => [42];
        yield 'null' => [null];
        yield 'empty string' => [''];
        yield 'whitespace' => [" \n\t"];
    }

    public function testRichPackageMetadataAndMarkdown(): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/detail.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($payload['package']['versions'] as &$version) {
            $version['extra'] = [
                'display_name' => 'Campaign example',
                'detailed_description' => "## Included features\n\n- **Recovery emails**\n\n<script>alert(1)</script>\n\n[Unsafe](javascript:alert(1))",
                'expected_outcomes' => 'More **conversions**',
                'industry' => ['Retail'],
                'mautic' => ['headline' => 'Bring customers back', 'languages' => ['en'], 'works-with' => ['^7.0']],
            ];
            $version['require'] = ['mautic/core-lib' => '^7.0'];
        }
        unset($version);
        $payload['package']['reviews'] = ['no reviews' => ['name' => null, 'rating' => null, 'review' => null]];
        $this->getClientMockHandler()->append(new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)));
        $crawler = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');
        self::assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('blockquote'));
        $this->assertSame('Included features', $crawler->filter('.marketplace-description h2')->text());
        $this->assertSame('Recovery emails', $crawler->filter('.marketplace-description li strong')->text());
        $this->assertCount(0, $crawler->filter('.marketplace-description script'));
        $this->assertCount(0, $crawler->filter('.marketplace-description a[href^="javascript:"]'));
        $this->assertStringContainsString('Campaign example', $crawler->filter('.leadspace h1')->text());
        $this->assertStringContainsString('Retail', $crawler->text());
        $this->assertStringContainsString('^7.0', $crawler->text());
        $this->assertStringContainsString('conversions', $crawler->text());
    }

    #[DataProvider('bannerProvider')]
    public function testPackageBannerUsesRegistryArtworkOrPlaceholder(?string $banner, string $expectedImage): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/detail.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['package']['banner_url'] = $banner;
        $this->getClientMockHandler()->append(new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)));

        $crawler = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');

        $this->assertResponseIsSuccessful();
        $image = explode('?', (string) $crawler->filter('.leadspace img')->attr('src'), 2)[0];
        $this->assertStringEndsWith($expectedImage, $image);
    }

    #[DataProvider('uploadedBannerProvider')]
    public function testUploadedPackageBannerUsesExactRegistryUrl(string $banner): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/detail.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['package']['banner_url'] = $banner;
        $this->getClientMockHandler()->append(new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)));

        $crawler = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');

        $this->assertResponseIsSuccessful();
        $image = explode('?', (string) $crawler->filter('.leadspace img')->attr('src'), 2)[0];
        $this->assertSame(self::BANNER_URL, $image);
    }

    public static function uploadedBannerProvider(): iterable
    {
        yield 'storage path' => ['package-media/koco/mautic-recaptcha-bundle/banner.png'];
        yield 'absolute URL' => [self::BANNER_URL];
    }

    public static function bannerProvider(): iterable
    {
        yield 'no banner' => [null, self::PLACEHOLDER_URL];
        yield 'empty banner' => ['', self::PLACEHOLDER_URL];
        yield 'zero banner' => ['0', self::PLACEHOLDER_URL];
        yield 'insecure URL' => ['http://marketplace-api.mautic.org/banner.png', self::PLACEHOLDER_URL];
        yield 'unsupported URL' => ['javascript:alert(1)', self::PLACEHOLDER_URL];
    }

    public function testPackageHeaderLinksToTypeAndSupportedVersionFilters(): void
    {
        $payload                    = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/detail.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['package']['type'] = 'mautic-resource';
        foreach ($payload['package']['versions'] as &$version) {
            $version['smv'] = '^5.0.2 || ^7.0|^8.0 || >=7.1 <8.0 || not-a-version';
        }
        unset($version);

        $this->getClientMockHandler()->append(
            new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/list_resource.json')),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/list_resource.json')),
        );
        $crawler = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');
        $this->assertResponseIsSuccessful();

        $tags = $crawler->filter('.leadspace a.label');
        $this->assertCount(5, $tags);
        $this->assertSame(['^5.0.2', '^7.0', '^8.0', '>=7.1 <8.0'], $tags->slice(1)->each(static fn (Crawler $tag): string => $tag->text()));
        $this->assertSame('https://marketplace.mautic.org/browse?mautic%5B0%5D=%5E5.0.2', $tags->eq(1)->attr('href'));
        $this->assertSame('https://marketplace.mautic.org/browse?mautic%5B0%5D=%5E7.0', $tags->eq(2)->attr('href'));
        $this->assertSame('https://marketplace.mautic.org/browse?mautic%5B0%5D=%5E8.0', $tags->eq(3)->attr('href'));
        $this->assertStringContainsString('>=7.1 <8.0', (string) $tags->eq(4)->attr('aria-label'));
        foreach ([1, 2, 3, 4] as $versionTag) {
            $this->assertSame('_blank', $tags->eq($versionTag)->attr('target'));
            $this->assertSame('noopener noreferrer', $tags->eq($versionTag)->attr('rel'));
            $this->assertSame('no-referrer', $tags->eq($versionTag)->attr('referrerpolicy'));
            $this->assertSame('ltr', $tags->eq($versionTag)->attr('dir'));
            $this->assertSame($tags->eq($versionTag)->attr('aria-label'), $tags->eq($versionTag)->attr('title'));
        }

        $list = $this->client->click($tags->first()->link());
        $this->assertResponseIsSuccessful();
        $this->assertSame('type:mautic-resource', $list->filter('#list-search')->attr('value'));
        $this->assertCount(2, $list->filter('a[href*="/marketplace/detail/"]'));
    }

    public function testLongPlainVersionConstraintKeepsFullTooltip(): void
    {
        $payload                    = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/detail.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['package']['type'] = 'mautic-resource';
        foreach ($payload['package']['versions'] as &$version) {
            $version['smv'] = '<7.0 >=5.0 !=6.1 !=6.2 !=6.3 !=6.4';
        }
        unset($version);

        $this->getClientMockHandler()->append(
            new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
        );
        $crawler = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');
        $this->assertResponseIsSuccessful();

        $this->assertSame(
            '&lt;7.0 &gt;=5.0 !=6.1 !=6.2 !=6.3 !=6.4',
            $crawler->filter('a.label[id^="marketplace-supported-version-"] span')->attr('title')
        );
    }

    public function testVersionConstraintMarkupIsEscapedAsText(): void
    {
        $payload                    = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/detail.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['package']['type'] = 'mautic-resource';
        foreach ($payload['package']['versions'] as &$version) {
            $version['smv'] = '^5.0 || <b>^7.0</b> || <7.0 >=5.0';
        }
        unset($version);

        $this->getClientMockHandler()->append(
            new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
        );
        $crawler = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');
        $this->assertResponseIsSuccessful();

        $this->assertSame(
            ['^5.0', '<7.0 >=5.0'],
            $crawler->filter('a.label[id^="marketplace-supported-version-"]')->each(static fn (Crawler $tag): string => $tag->text())
        );
        $content = $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('<b>^7.0</b>', (string) $content);
        $this->assertStringContainsString('&lt;7.0 &gt;=5.0', (string) $content);
    }

    public function testLongVersionConstraintTooltipIsEscapedAsText(): void
    {
        $payload                    = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/detail.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['package']['type'] = 'mautic-resource';
        foreach ($payload['package']['versions'] as &$version) {
            $version['smv'] = 'dev-<b>long-plain-branch-name</b>';
        }
        unset($version);

        $this->getClientMockHandler()->append(
            new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
        );
        $crawler = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');
        $this->assertResponseIsSuccessful();

        $this->assertSame(
            'dev-&lt;b&gt;long-plain-branch-name&lt;/b&gt;',
            $crawler->filter('a.label[id^="marketplace-supported-version-"] span')->attr('title')
        );
        $content = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('dev-<b>long-plain-branch-name', $content);
    }

    /**
     * A 404 from the registry API must render Mautic's normal "not found" page rather than
     * leaking the upstream registry URL/response body through an uncaught ApiException.
     */
    public function testMarketplaceDetailPageDoesNotLeakRegistryDetailsOnNotFound(): void
    {
        $handlerStack = $this->getClientMockHandler();
        $handlerStack->append(
            new Response(SymfonyResponse::HTTP_NOT_FOUND, [], (string) json_encode(['message' => 'Package not found']))
        );

        $this->client->request('GET', 's/marketplace/detail/mautic/unicorn');

        self::assertResponseStatusCodeSame(SymfonyResponse::HTTP_NOT_FOUND);

        $responseContent = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('marketplace.mautic.org', $responseContent);
        $this->assertStringNotContainsString('ApiException', $responseContent);
    }

    /**
     * @return iterable<array<string|int>>
     */
    public static function dataProvider(): iterable
    {
        yield [
            'mautic/unicorn',
            SymfonyResponse::HTTP_NOT_FOUND,
            'mautic/unicorn',
            'Package &#039;mautic/unicorn&#039; not found.',
        ];

        yield [
            'koco/mautic-recaptcha-bundle',
            SymfonyResponse::HTTP_OK,
            'Mautic Recaptcha Bundle', // Display name comes from the Packagist API response (detail.json).
            'This plugin brings reCAPTCHA integration to mautic.',
            '<a href="https://github.com/KonstantinCodes/mautic-recaptcha/releases/tag/3.0.1" id="latest-version" target="_blank" rel="noopener noreferrer">',
        ];
    }

    public function testMarketplaceDetailPageDisplaysReviewsFromObjectFormat(): void
    {
        $handlerStack = $this->getClientMockHandler();
        $handlerStack->append(
            new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__.'/../../ApiResponse/detail.json'))
        );

        $crawler = $this->client->request('GET', 's/marketplace/detail/koco/mautic-recaptcha-bundle');

        $this->assertResponseIsSuccessful();

        $responseContent = $this->client->getResponse()->getContent();

        // Verify reviews from object format (keyed by username) are displayed correctly
        $this->assertStringContainsString('john_doe', (string) $responseContent);
        $this->assertStringContainsString('Excellent reCAPTCHA integration!', (string) $responseContent);
        $this->assertStringContainsString('jane_smith', (string) $responseContent);
        $this->assertStringContainsString('Works great with Mautic forms', (string) $responseContent);

        // Verify star ratings are rendered (john_doe has 5 stars, jane_smith has 4)
        $starRows = $crawler->filter('.ri-star-fill');
        $this->assertGreaterThanOrEqual(9, $starRows->count()); // 5 + 4 filled stars
    }

    public function testMarketplaceDetailPageHandlesNoReviews(): void
    {
        $handlerStack = $this->getClientMockHandler();
        $handlerStack->append(
            new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__.'/../../ApiResponse/detail_no_reviews.json'))
        );

        $crawler = $this->client->request('GET', 's/marketplace/detail/koco/mautic-recaptcha-bundle');

        $this->assertResponseIsSuccessful();

        $responseContent = $this->client->getResponse()->getContent();

        // Verify the page renders successfully with no reviews
        $this->assertStringContainsString('Mautic Recaptcha Bundle', (string) $responseContent);

        // Verify no review blocks are rendered
        $this->assertCount(0, $crawler->filter('blockquote'));
        $this->assertCount(0, $crawler->filter('.ri-star-fill'));
    }
}
