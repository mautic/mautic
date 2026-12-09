<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\Tests\Functional\Controller;

use GuzzleHttp\Psr7\Response;
use Mautic\CoreBundle\Test\Guzzle\ClientMockTrait;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class DetailControllerTest extends MauticMysqlTestCase
{
    use ClientMockTrait;

    private const BANNER_URL = 'https://marketplace-api.mautic.org/storage/v1/object/public/package-media/koco/mautic-recaptcha-bundle/banner.png';

    public function testRelatedPackagesLinkToOtherDetailsPages(): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/detail.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['package']['type'] = 'mautic-resource';
        $this->getClientMockHandler()->append(
            new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/list_resource.json')),
        );
        $page = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');
        $this->assertResponseIsSuccessful();
        $this->assertCount(2, $page->filter('.marketplace-package-related .card-group__item'));
        $this->assertSelectorExists('.marketplace-package-related[data-section-pill-title="Similar campaigns"]');
        $this->assertSelectorTextContains('.marketplace-package-related', 'Similar campaigns');
        $this->assertCount(0, $page->filter('.marketplace-package-detail__sidebar a[href$="/download"]'));
    }

    public function testInstallInstructionsNameThePlugin(): void
    {
        $this->getClientMockHandler()->append(
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/detail.json')),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/list_empty.json')),
        );
        $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.marketplace-package-install', 'composer require koco/mautic-recaptcha-bundle');
        $this->assertSelectorTextContains('.marketplace-package-install', 'php bin/console mautic:marketplace:install koco/mautic-recaptcha-bundle');
    }

    #[DataProvider('dataProvider')]
    public function testMarketplaceDetailPage(string $requestedPackage, int $responseCode, string $foundPackageName, string $foundPackageDesc): void
    {
        $handlerStack = $this->getClientMockHandler();
        $handlerStack->append(
            new Response($responseCode, [], file_get_contents(__DIR__.'/../../ApiResponse/detail.json')),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/list_empty.json')),
        );

        $this->client->request('GET', "s/marketplace/detail/{$requestedPackage}");

        $responseContent = $this->client->getResponse()->getContent();

        self::assertResponseStatusCodeSame($responseCode);

        if ($responseCode >= 300) {
            return;
        }

        $this->assertStringContainsString($foundPackageDesc, (string) $responseContent);
        $this->assertStringContainsString($foundPackageName, (string) $responseContent);
        $this->assertSelectorTextContains('.marketplace-package-stats', 'Downloads');
        $this->assertSelectorTextContains('.marketplace-package-versions', '3.0.1');
        $this->assertSelectorTextContains('.marketplace-package-install', 'Install instructions');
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
        $this->getClientMockHandler()->append(
            new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/list_empty.json')),
        );

        $crawler = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');
        $this->assertResponseIsSuccessful();
        $this->assertSame($payload['package']['description'], trim($crawler->filter('.marketplace-detail__description')->text()));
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

    public function testPackageGalleryDisplaysOnlyUsableImages(): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/detail.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['package']['gallery'] = [
            ['url' => 'package-media/koco/mautic-recaptcha-bundle/banner.png', 'alt' => 'Package preview'],
            ['url' => 'javascript:alert(1)', 'alt' => 'Invalid image'],
        ];
        $this->getClientMockHandler()->append(
            new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/list_empty.json')),
        );
        $page = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');
        $this->assertResponseIsSuccessful();
        $trigger = $page->filter('a[data-bs-target^="#galleryModal_"]');
        $this->assertCount(1, $trigger);
        $this->assertSame(self::BANNER_URL, $trigger->filter('img')->attr('src'));
        $this->assertSame('Package preview', $page->filter($trigger->attr('data-bs-target').' img')->attr('alt'));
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
        $this->getClientMockHandler()->append(
            new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/list_empty.json')),
        );
        $crawler = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');
        self::assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('blockquote'));
        $this->assertSame('Included features', $crawler->filter('.marketplace-detail__description h2')->text());
        $this->assertSame('Recovery emails', $crawler->filter('.marketplace-detail__description li strong')->text());
        $this->assertCount(0, $crawler->filter('.marketplace-detail__description script'));
        $this->assertCount(0, $crawler->filter('.marketplace-detail__description a[href^="javascript:"]'));
        $this->assertStringContainsString('Campaign example', $crawler->filter('.leadspace h1')->text());
        $this->assertSelectorTextContains('.detail-header section h3', 'Expected outcomes');
        $this->assertSelectorTextContains('.detail-header section', 'conversions');
        $pill = $crawler->filter('mautic-section-pill');
        $this->assertSame('Sections', $pill->filter('[role="menu"]')->attr('aria-label'));
        $titles = $crawler->filter($pill->attr('data-sections') ?? '')->each(static fn (Crawler $node): string => $node->attr('data-section-pill-title') ?? $node->text());
        $this->assertSame(['Description', 'Included features', 'Expected outcomes', 'Reviews', 'Install instructions'], $titles);
    }

    #[DataProvider('bannerProvider')]
    public function testPackageBannerUsesRegistryArtworkOrPlaceholder(?string $banner, string $expectedImage): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/detail.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['package']['banner_url'] = $banner;
        $this->getClientMockHandler()->append(
            new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/list_empty.json')),
        );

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
        $this->getClientMockHandler()->append(
            new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/list_empty.json')),
        );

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
        yield 'no banner' => [null, '/app/assets/images/placeholder-image.png'];
        yield 'empty banner' => ['', '/app/assets/images/placeholder-image.png'];
        yield 'zero banner' => ['0', '/app/assets/images/placeholder-image.png'];
        yield 'insecure URL' => ['http://marketplace-api.mautic.org/banner.png', '/app/assets/images/placeholder-image.png'];
        yield 'unsupported URL' => ['javascript:alert(1)', '/app/assets/images/placeholder-image.png'];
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
        ];
    }

    public function testMarketplaceDetailPageDisplaysReviewsFromObjectFormat(): void
    {
        $handlerStack = $this->getClientMockHandler();
        $handlerStack->append(
            new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__.'/../../ApiResponse/detail.json')),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/list_empty.json')),
        );

        $crawler = $this->client->request('GET', 's/marketplace/detail/koco/mautic-recaptcha-bundle');

        $this->assertResponseIsSuccessful();

        $responseContent = $this->client->getResponse()->getContent();

        // Verify reviews from object format (keyed by username) are displayed correctly
        $this->assertStringContainsString('john_doe', (string) $responseContent);
        $this->assertStringContainsString('Excellent reCAPTCHA integration!', (string) $responseContent);
        $this->assertStringContainsString('jane_smith', (string) $responseContent);
        $this->assertStringContainsString('Works great with Mautic forms', (string) $responseContent);
        $this->assertStringNotContainsString('marketplace.package.versions.heading', $crawler->text());

        // Verify star ratings are rendered (john_doe has 5 stars, jane_smith has 4)
        $starRows = $crawler->filter('.ri-star-fill');
        $this->assertGreaterThanOrEqual(9, $starRows->count());
        $this->assertCount(0, $crawler->filter('.marketplace-package-reviews form, #ratePackage')); // 5 + 4 filled stars
    }

    public function testMarketplaceDetailPageHandlesNoReviews(): void
    {
        $handlerStack = $this->getClientMockHandler();
        $handlerStack->append(
            new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__.'/../../ApiResponse/detail_no_reviews.json')),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/list_empty.json')),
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
