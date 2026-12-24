<?php

declare(strict_types=1);

namespace Mautic\MarketplaceBundle\Tests\Functional\Controller;

use GuzzleHttp\Psr7\Response;
use Mautic\CoreBundle\Test\Guzzle\ClientMockTrait;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class ListControllerTest extends MauticMysqlTestCase
{
    use ClientMockTrait;

    public function testMarketplaceListsAvailablePackages(): void
    {
        $handlerStack = $this->getClientMockHandler();
        $handlerStack->append(
            new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__.'/../../ApiResponse/list.json'))  // Getting the package list from Packagist API.
        );

        $crawler = $this->client->request(Request::METHOD_GET, 's/marketplace');

        self::assertResponseIsSuccessful($this->client->getResponse()->getContent());

        $this->assertSame([
            'Mautic Saelos Bundle',
            'Mautic Recaptcha Bundle',
            'Mautic Ldap Auth Bundle',
            'Mautic Referrals Bundle',
            'Mautic Do Not Contact Extras Bundle',
        ], array_map(
            trim(...),
            $crawler->filter('#marketplace-packages h3')->extract(['_text'])
        ));
    }

    #[DataProvider('catalogArtwork')]
    public function testMarketplaceUsesRegistryCatalogArtwork(?string $banner, string $expected): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/list.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['results'][0]['displayname'] = 'Saelos for Mautic';
        $payload['results'][0]['headline']    = 'Manage your leads';
        $payload['results'][0]['banner_url']  = $banner;
        $this->getClientMockHandler()->append(new Response(SymfonyResponse::HTTP_OK, [], json_encode($payload, JSON_THROW_ON_ERROR)));

        $crawler = $this->client->request('GET', '/s/marketplace');

        $this->assertResponseIsSuccessful();
        $package = $crawler->filter('a[href$="/mautic/mautic-saelos-bundle"]')->first();
        $this->assertSame('/s/marketplace/detail/mautic/mautic-saelos-bundle', $package->attr('href'));
        $this->assertStringContainsString('Saelos for Mautic', $package->text());
        $this->assertStringContainsString('Manage your leads', $package->text());
        $this->assertStringEndsWith($expected, explode('?', (string) $package->filter('img')->attr('src'), 2)[0]);
    }

    public static function catalogArtwork(): iterable
    {
        $image = 'https://marketplace-api.mautic.org/storage/v1/object/public/package-media/mautic/saelos.png';
        yield 'registry path' => ['package-media/mautic/saelos.png', $image];
        yield 'registry URL' => [$image, $image];
        yield 'external host' => ['https://example.com/saelos.png', '/app/assets/images/placeholder-image.png'];
        yield 'missing artwork' => [null, '/app/assets/images/placeholder-image.png'];
    }

    public function testCardsShowPlainCopyAndEmptyRating(): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/list.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['results'][0]['headline']       = '## **Manage** your [leads](https://example.com)';
        $payload['results'][0]['type']           = 'unexpected-type';
        $payload['results'][0]['displayname']    = ['unexpected'];
        $payload['results'][1]['average_rating'] = 4.5;
        $this->getClientMockHandler()->append(new Response(SymfonyResponse::HTTP_OK, [], json_encode($payload, JSON_THROW_ON_ERROR)));

        $crawler = $this->client->request('GET', '/s/marketplace');

        $this->assertResponseIsSuccessful();
        $this->assertSame('Manage your leads', trim($crawler->filter('#marketplace-packages .card__copy')->eq(0)->text()));
        $this->assertStringContainsString('No ratings yet', $crawler->filter('#marketplace-packages .card__metadata')->eq(0)->text());
        $this->assertSame('Other', $crawler->filter('#marketplace-package-type-1')->text());
        $this->assertStringContainsString('4.5', $crawler->filter('#marketplace-packages .card__metadata')->eq(1)->text());
    }

    public function testCardsFallBackToDescriptionWhenHeadlineRendersEmpty(): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/list.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['results'][0]['headline']    = '<br>';
        $payload['results'][0]['description'] = 'Fallback copy';
        $this->getClientMockHandler()->append(new Response(SymfonyResponse::HTTP_OK, [], json_encode($payload, JSON_THROW_ON_ERROR)));

        $crawler = $this->client->request('GET', '/s/marketplace');

        $this->assertResponseIsSuccessful();
        $this->assertSame('Fallback copy', trim($crawler->filter('#marketplace-packages .card__copy')->eq(0)->text()));
    }

    public function testCardsEscapeMarkupDecodedFromPackageCopy(): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/list.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['results'][0]['headline'] = '&lt;img src=x onerror=alert(1)&gt;';
        $this->getClientMockHandler()->append(new Response(SymfonyResponse::HTTP_OK, [], json_encode($payload, JSON_THROW_ON_ERROR)));

        $crawler = $this->client->request('GET', '/s/marketplace');
        $content = (string) $this->client->getResponse()->getContent();

        $this->assertResponseIsSuccessful();
        $this->assertSame('<img src=x onerror=alert(1)>', trim($crawler->filter('#marketplace-packages .card__copy')->eq(0)->text()));
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $content);
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $content);
    }

    public function testDownloadCountsRoundDownToOneDecimal(): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/list.json'), true, 512, JSON_THROW_ON_ERROR);
        $payload['results'][0]['downloads'] = 1500;
        $payload['results'][1]['downloads'] = 1999;
        $this->getClientMockHandler()->append(new Response(SymfonyResponse::HTTP_OK, [], json_encode($payload, JSON_THROW_ON_ERROR)));

        $crawler = $this->client->request('GET', '/s/marketplace');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('1.5k', $crawler->filter('#marketplace-packages .card__metadata')->eq(0)->text());
        $this->assertStringContainsString('1.9k', $crawler->filter('#marketplace-packages .card__metadata')->eq(1)->text());
    }

    public function testMarketplaceListWithSearchQuery(): void
    {
        $handlerStack = $this->getClientMockHandler();
        $handlerStack->append(
            new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__.'/../../ApiResponse/list.json'))
        );

        $this->client->request('GET', '/s/marketplace?search=recaptcha');

        $this->assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function packageTypes(): iterable
    {
        yield 'plugins' => ['mautic-plugin', 'plugin', 'Plugin'];
        yield 'themes' => ['mautic-theme', 'theme', 'Theme'];
        yield 'resources' => ['mautic-resource', 'resource', 'Campaign'];
    }

    #[DataProvider('packageTypes')]
    public function testTypeFilterCanBeAppliedPaginatedAndReset(string $type, string $fixture, string $label): void
    {
        $payload = json_decode(file_get_contents(__DIR__.'/../../ApiResponse/list_'.$fixture.'.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($payload['results'] as $index => $package) {
            $this->queuePackageResponse(
                ['page' => (string) ($index + 1), 'limit' => '1', 'query' => 'newsletter', 'type' => $type],
                json_encode(['results' => [$package], 'total' => $payload['total']], JSON_THROW_ON_ERROR)
            );
        }
        $this->queuePackageResponse(
            ['page' => '1', 'limit' => '10', 'query' => 'newsletter'],
            file_get_contents(__DIR__.'/../../ApiResponse/list_all_types.json')
        );

        $search  = 'newsletter type:'.$type;
        $crawler = $this->client->request('GET', '/s/marketplace', ['search' => $search, 'limit' => 1]);
        $this->assertResponseIsSuccessful();
        $this->assertPackageRows($crawler, ['Newsletter '.$label.' One'], [$label]);
        $this->assertStringContainsString('2 items, 2 pages in total', $crawler->text(null, true));
        $popover = new Crawler($crawler->filter('button[data-bs-toggle="popover"]')->attr('data-bs-content'));
        $this->assertSame('type:'.$type, $popover->filter('#marketplace-package-type option[selected]')->attr('value'));
        $this->assertCount(1, $popover->filter('[data-filter-action="apply"]'));
        $this->assertCount(1, $popover->filter('[data-filter-action="reset"]'));

        $pageLink = $crawler->filter('a[href*="/marketplace/2?"]')->first()->attr('href');
        parse_str(parse_url($pageLink, PHP_URL_QUERY), $pageQuery);
        $this->assertSame($search, $pageQuery['search']);
        $crawler = $this->client->request('GET', $pageLink);
        $this->assertResponseIsSuccessful();
        $this->assertPackageRows($crawler, ['Newsletter '.$label.' Two'], [$label]);

        $crawler = $this->client->request('GET', '/s/marketplace', ['search' => 'newsletter', 'limit' => 10]);
        $this->assertResponseIsSuccessful();
        $this->assertPackageRows($crawler, [
            'Newsletter Plugin One', 'Newsletter Plugin Two',
            'Newsletter Theme One', 'Newsletter Theme Two',
            'Newsletter Campaign One', 'Newsletter Campaign Two',
        ], ['Plugin', 'Plugin', 'Theme', 'Theme', 'Campaign', 'Campaign']);
        $this->assertStringContainsString('6 items, 1 page in total', $crawler->text(null, true));
        $popover = new Crawler($crawler->filter('button[data-bs-toggle="popover"]')->attr('data-bs-content'));
        $this->assertSame('', $popover->filter('#marketplace-package-type option[selected]')->attr('value'));
        $this->assertCount(0, $this->getClientMockHandler());
    }

    public function testChangingTypeViaAjaxReplacesTheDisplayedPackages(): void
    {
        foreach (['plugin' => 'Plugin', 'theme' => 'Theme', 'resource' => 'Campaign'] as $type => $label) {
            $this->queuePackageResponse(
                ['page' => '1', 'limit' => '10', 'type' => 'mautic-'.$type],
                file_get_contents(__DIR__.'/../../ApiResponse/list_'.$type.'.json')
            );
            $this->client->xmlHttpRequest('GET', '/s/marketplace', ['search' => 'type:mautic-'.$type, 'limit' => 10]);
            $this->assertResponseIsSuccessful();
            $response = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $crawler  = new Crawler($response['newContent']);
            $this->assertPackageRows($crawler, ['Newsletter '.$label.' One', 'Newsletter '.$label.' Two'], [$label, $label]);
            $popover = new Crawler($crawler->filter('button[data-bs-toggle="popover"]')->attr('data-bs-content'));
            $this->assertSame('type:mautic-'.$type, $popover->filter('#marketplace-package-type option[selected]')->attr('value'));
        }
        $this->assertCount(0, $this->getClientMockHandler());
    }

    public function testTypeFilterWithNoMatchesCanBeReset(): void
    {
        $this->queuePackageResponse(
            ['page' => '1', 'limit' => '10', 'query' => 'nonexistent', 'type' => 'mautic-theme'],
            file_get_contents(__DIR__.'/../../ApiResponse/list_empty.json')
        );
        $this->queuePackageResponse(
            ['page' => '1', 'limit' => '10'],
            file_get_contents(__DIR__.'/../../ApiResponse/list_all_types.json')
        );
        $crawler = $this->client->request('GET', '/s/marketplace', ['search' => 'nonexistent type:mautic-theme', 'limit' => 10]);
        $this->assertResponseIsSuccessful();
        $this->assertPackageRows($crawler, [], []);
        $this->assertSame('nonexistent type:mautic-theme', $crawler->filter('#list-search')->attr('value'));

        $crawler = $this->client->request('GET', '/s/marketplace', ['search' => '']);
        $this->assertResponseIsSuccessful();
        $this->assertCount(6, $crawler->filter('#marketplace-packages a[data-toggle="ajax"]'));
        $this->assertSame('', $crawler->filter('#list-search')->attr('value'));
        $this->assertCount(0, $this->getClientMockHandler());
    }

    /**
     * @param array<string, string> $expectedQuery
     */
    private function queuePackageResponse(array $expectedQuery, string $body): void
    {
        $this->getClientMockHandler()->append(static function (RequestInterface $request) use ($expectedQuery, $body): Response {
            self::assertSame('GET', $request->getMethod());
            self::assertSame('/api/registry/v1/packages', $request->getUri()->getPath());
            parse_str($request->getUri()->getQuery(), $query);
            self::assertSame($expectedQuery, $query);

            return new Response(200, ['Content-Type' => 'application/json'], $body);
        });
    }

    /**
     * @param list<string> $names
     * @param list<string> $types
     */
    private function assertPackageRows(Crawler $crawler, array $names, array $types): void
    {
        $this->assertSame($names, array_map(trim(...), $crawler->filter('#marketplace-packages h3')->extract(['_text'])));
        $this->assertSame($types, array_map(trim(...), $crawler->filter('#marketplace-packages .label')->extract(['_text'])));
    }

    public function testFilterSurvivesReturningFromDetailAndCanBeCleared(): void
    {
        $handler = $this->getClientMockHandler();
        $list = file_get_contents(__DIR__.'/../../ApiResponse/list_resource.json');
        $allTypes = file_get_contents(__DIR__.'/../../ApiResponse/list_all_types.json');
        $handler->append(
            new Response(200, [], $list),
            new Response(200, [], file_get_contents(__DIR__.'/../../ApiResponse/detail.json')),
            new Response(200, [], $list),
            new Response(200, [], $allTypes),
            new Response(200, [], $allTypes)
        );

        $search = 'newsletter type:mautic-resource';
        $this->client->request('GET', '/s/marketplace', ['search' => $search]);
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/s/marketplace/detail/koco/mautic-recaptcha-bundle');
        self::assertResponseIsSuccessful();
        $backLink = $crawler->filter('a.btn-back')->attr('href');
        $crawler = $this->client->request('GET', $backLink);
        self::assertResponseIsSuccessful();
        $this->assertSame($search, $crawler->filter('#list-search')->attr('value'));
        $popover = new Crawler($crawler->filter('button[data-bs-toggle="popover"]')->attr('data-bs-content'));
        $this->assertSame('type:mautic-resource', $popover->filter('#marketplace-package-type option[selected]')->attr('value'));
        parse_str($handler->getLastRequest()->getUri()->getQuery(), $query);
        $this->assertSame('mautic-resource', $query['type']);
        $this->assertSame('newsletter', $query['query']);
        $this->assertPackageRows($crawler, ['Newsletter Campaign One', 'Newsletter Campaign Two'], ['Campaign', 'Campaign']);

        $this->client->request('GET', '/s/marketplace', ['search' => '']);
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/s/marketplace');
        self::assertResponseIsSuccessful();
        $this->assertSame('', $crawler->filter('#list-search')->attr('value'));
        parse_str($handler->getLastRequest()->getUri()->getQuery(), $query);
        $this->assertArrayNotHasKey('type', $query);
        $this->assertArrayNotHasKey('query', $query);
        $this->assertCount(6, $crawler->filter('#marketplace-packages a[data-toggle="ajax"]'));
        $this->assertCount(0, $handler);
    }

    public function testSearchCharactersSurviveSessionAndPagination(): void
    {
        $query  = 'Q&A "<script>alert(1)</script>"';
        $search = $query.' type:mautic-theme';
        $body   = file_get_contents(__DIR__.'/../../ApiResponse/list_theme.json');

        foreach ([['search' => $search, 'limit' => 1], []] as $parameters) {
            $this->queuePackageResponse(['page' => '1', 'limit' => '1', 'query' => $query, 'type' => 'mautic-theme'], $body);
            $crawler = $this->client->request('GET', '/s/marketplace', $parameters);
            $this->assertResponseIsSuccessful();
            $this->assertSame($search, $crawler->filter('#list-search')->attr('value'));
            $this->assertStringNotContainsString('<script>alert(1)</script>', (string) $this->client->getResponse()->getContent());
        }

        $pageLink = $crawler->filter('a[href*="/marketplace/2?"]')->first()->attr('href');
        $this->queuePackageResponse(['page' => '2', 'limit' => '1', 'query' => $query, 'type' => 'mautic-theme'], $body);
        $crawler = $this->client->request('GET', $pageLink);
        $this->assertResponseIsSuccessful();
        $this->assertSame($search, $crawler->filter('#list-search')->attr('value'));
        $this->assertCount(0, $this->getClientMockHandler());
    }

    public function testArraySearchDoesNotBreakSubsequentVisits(): void
    {
        foreach ([['search' => ['type:mautic-theme'], 'limit' => 10], []] as $parameters) {
            $this->queuePackageResponse(
                ['page' => '1', 'limit' => '10'],
                file_get_contents(__DIR__.'/../../ApiResponse/list_all_types.json')
            );

            $crawler = $this->client->request('GET', '/s/marketplace', $parameters);
            $this->assertResponseIsSuccessful();
            $this->assertSame('', $crawler->filter('#list-search')->attr('value'));
            $this->assertCount(6, $crawler->filter('#marketplace-packages a[data-toggle="ajax"]'));
        }

        $this->assertCount(0, $this->getClientMockHandler());
    }

    public function testMarketplaceListHandlesEmptyResults(): void
    {
        $handlerStack = $this->getClientMockHandler();
        $handlerStack->append(
            new Response(SymfonyResponse::HTTP_OK, [], file_get_contents(__DIR__.'/../../ApiResponse/list_empty.json'))
        );

        $crawler = $this->client->request(Request::METHOD_GET, 's/marketplace');

        self::assertResponseIsSuccessful();

        // Verify no packages are displayed when API returns no results
        $this->assertCount(0, $crawler->filter('#marketplace-packages'));
        $this->assertStringContainsString('There are no packages available', $crawler->text());
    }
}
