<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\Tests\Functional\ApiPlatform;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An asset created through API v2 starts from the "Track asset downloads" setting, like one created in the UI or through API v1.
 */
final class AssetTrackingDefaultApiV2FunctionalTest extends MauticMysqlTestCase
{
    private const GLOBAL_SETTING = 'track_asset_downloads';

    private const FIELD = 'trackDownloads';

    private const ASSET = ['title' => 'Price list', 'alias' => 'price-list', 'storageLocation' => 'local', 'path' => 'price-list.pdf'];

    protected function setUp(): void
    {
        $this->configParams[self::GLOBAL_SETTING] = !str_contains((string) $this->dataName(), 'setting off');

        parent::setUp();
    }

    /**
     * @return iterable<string, array{array<string, bool>, bool}>
     */
    public static function trackDownloadsProvider(): iterable
    {
        yield 'setting off, field left out' => [[], false];
        yield 'setting off, field sent as true' => [[self::FIELD => true], true];
        yield 'setting off, field sent as false' => [[self::FIELD => false], false];
        yield 'setting on, field left out' => [[], true];
        yield 'setting on, field sent as false' => [[self::FIELD => false], false];
    }

    /**
     * @param array<string, bool> $sent
     */
    #[DataProvider('trackDownloadsProvider')]
    public function testNewAssetStartsFromTheGlobalSettingUnlessTheRequestSaysOtherwise(array $sent, bool $expected): void
    {
        $this->client->request(
            Request::METHOD_POST,
            '/api/v2/assets',
            [],
            [],
            ['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'application/ld+json'],
            (string) json_encode($sent + self::ASSET)
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($expected, $response[self::FIELD], 'the answer says what was stored');

        $this->assertStoredTrackDownloads($expected);
    }

    /**
     * JSON:API puts the fields under data.attributes, so the field has to be found there too.
     *
     * @param array<string, bool> $sent
     */
    #[DataProvider('trackDownloadsProvider')]
    public function testNewAssetSentAsJsonApiStartsFromTheGlobalSettingUnlessTheRequestSaysOtherwise(array $sent, bool $expected): void
    {
        $this->client->request(
            Request::METHOD_POST,
            '/api/v2/assets',
            [],
            [],
            ['CONTENT_TYPE' => 'application/vnd.api+json', 'HTTP_ACCEPT' => 'application/vnd.api+json'],
            (string) json_encode(['data' => ['type' => 'Asset', 'attributes' => $sent + self::ASSET]])
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame($expected, $response['data']['attributes'][self::FIELD], 'the answer says what was stored');

        $this->assertStoredTrackDownloads($expected);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function globalSettingProvider(): iterable
    {
        yield 'setting off' => [false];
        yield 'setting on' => [true];
    }

    /**
     * A JSON-LD request doesn't use data.attributes, so a field placed there isn't a value that was sent.
     */
    #[DataProvider('globalSettingProvider')]
    public function testFieldInTheJsonApiPlaceOfAJsonLdRequestIsNotTakenAsSent(bool $expected): void
    {
        $this->client->request(
            Request::METHOD_POST,
            '/api/v2/assets',
            [],
            [],
            ['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'application/ld+json'],
            (string) json_encode(self::ASSET + ['data' => ['attributes' => [self::FIELD => !$expected]]])
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $this->assertStoredTrackDownloads($expected);
    }

    private function assertStoredTrackDownloads(bool $expected): void
    {
        $this->em->clear();
        $asset = $this->em->getRepository(Asset::class)->findOneBy(['alias' => self::ASSET['alias']]);
        $this->assertInstanceOf(Asset::class, $asset);
        $this->assertSame($expected, $asset->getTrackDownloads());
    }
}
