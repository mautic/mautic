<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\IpLookup\MaxmindDownloadLookup;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

final class ConfigControllerTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams['validate_remote_domains'] = 'validate remote domains enabled' === $this->dataName();

        if ('testIpLookupAttributionKeyIsTranslated' === $this->name()) {
            $this->configParams['ip_lookup_service'] = 'ipwho';
        }

        if ('testIpLookupAttributionPlainStringIsShownAsIs' === $this->name()) {
            $this->configParams['ip_lookup_service'] = 'maxmind_download';
        }

        parent::setUp();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function dataListOfRemoteDomainsVisibility(): iterable
    {
        yield 'validate remote domains disable' => [false];
        yield 'validate remote domains enabled' => [true];
    }

    #[DataProvider('dataListOfRemoteDomainsVisibility')]
    public function testListOfRemoteDomainsVisibility(bool $enabled): void
    {
        $this->client->request(Request::METHOD_GET, '/s/config/edit/coreconfig');
        self::assertResponseIsSuccessful();

        $content = $this->client->getResponse()->getContent();
        $label   = 'List of allowed remote domains (one per line)';

        if ($enabled) {
            $this->assertStringContainsString($label, (string) $content);
        } else {
            $this->assertStringNotContainsString($label, (string) $content);
        }
    }

    public function testIpLookupAttributionKeyIsTranslated(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/config/edit/coreconfig');
        self::assertResponseIsSuccessful();

        $content = (string) $this->client->getResponse()->getContent();

        $this->assertStringContainsString("<a href='https://www.ipwho.org/' target='_blank'>IPWho.org</a> offers free and paid lookup plans. API key required.", $content);
        $this->assertStringNotContainsString('mautic.core.ip_lookup.ipwho.attribution', $content);
    }

    public function testIpLookupAttributionPlainStringIsShownAsIs(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/config/edit/coreconfig');
        self::assertResponseIsSuccessful();

        $this->assertStringContainsString(new MaxmindDownloadLookup()->getAttribution(), (string) $this->client->getResponse()->getContent());
    }
}
