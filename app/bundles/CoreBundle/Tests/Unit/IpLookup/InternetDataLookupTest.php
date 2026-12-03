<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\IpLookup;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Response;
use Mautic\CoreBundle\IpLookup\InternetDataLookup;

final class InternetDataLookupTest extends \PHPUnit\Framework\TestCase
{
    private string $cacheDir = __DIR__.'/../../../../../../var/cache/test';

    public function testIpLookupSuccessful(): void
    {
        // Mock http connector
        $mockHttp = $this->createMock(Client::class);

        // Mock a successful response, as a key's full answer carries it
        $mockResponse = new Response(200, [], '{"ip":"146.70.116.130","is_bogon":false,"is_tor":false,"is_relay":false,"is_anycast":false,"location":{"continent":"EU","continent_name":"Europe","country":"AT","country_name":"Austria","timezone":"Europe/Vienna","currency_code":"EUR","currency_name":"Euro","currency_symbol":"€","flag_emoji":"🇦🇹","flag_unicode":"U+1F1E6 U+1F1F9","region":"Vienna","region_code":"AT-9","city":"Vienna","postal_code":"1230","latitude":48.20849,"longitude":16.37208,"accuracy_radius":10,"geoname_id":"2761369","dma_code":"","last_changed":"2026-10-06"},"tor":{},"relay":{},"asn":{"asn":9009,"name":"M247 Europe SRL","domain":"m247global.com","type":"hosting","prefix":"146.70.116.0/24","country":"RO","rpki_status":"not_found"},"company":{"name":"M247 LTD Vienna Infrastructure","domain":"m247.ro","type":"hosting","country":"AT"},"hostname":"","cap_reached":false}');

        $mockHttp->expects($this->once())
            ->method('get')
            ->willReturn($mockResponse);

        $ipService = new InternetDataLookup('mockApiKey', null, $this->cacheDir, null, $mockHttp);

        $details = $ipService->setIpAddress('146.70.116.130')->getDetails();

        $this->assertEquals('Vienna', $details['city']);
        $this->assertEquals('Vienna', $details['region']);
        $this->assertEquals('Austria', $details['country']);
        $this->assertEquals('1230', $details['zipcode']);
        $this->assertEquals('48.20849', $details['latitude']);
        $this->assertEquals('16.37208', $details['longitude']);
        $this->assertEquals('Europe/Vienna', $details['timezone']);
        $this->assertEquals('M247 Europe SRL', $details['isp']);
        $this->assertEquals('M247 LTD Vienna Infrastructure', $details['organization']);
    }

    public function testBasicAnswerHasNoCity(): void
    {
        $mockHttp = $this->createMock(Client::class);

        // A saved live answer without the key's full fields: the country and the network only
        $mockResponse = new Response(200, [], '{"ip":"8.8.8.8","is_bogon":false,"is_tor":false,"is_relay":false,"is_anycast":true,"location":{"continent":"NA","continent_name":"North America","country":"US","country_name":"United States","timezone":"America/Los_Angeles","currency_code":"USD","currency_name":"Dollar","currency_symbol":"$","flag_emoji":"🇺🇸","flag_unicode":"U+1F1FA U+1F1F8"},"tor":{},"relay":{},"asn":{"asn":15169,"name":"Google LLC","domain":"google.com","prefix":"8.8.8.0/24","country":"US","rpki_status":"valid"},"hostname":"dns.google"}');

        $mockHttp->expects($this->once())
            ->method('get')
            ->willReturn($mockResponse);

        $ipService = new InternetDataLookup('mockApiKey', null, $this->cacheDir, null, $mockHttp);

        $details = $ipService->setIpAddress('8.8.8.8')->getDetails();

        $this->assertEquals('United States', $details['country']);
        $this->assertEquals('America/Los_Angeles', $details['timezone']);
        $this->assertEquals('Google LLC', $details['isp']);
        $this->assertSame('', $details['city']);
        $this->assertSame('', $details['region']);
        $this->assertSame('', $details['zipcode']);
        $this->assertSame('', $details['latitude']);
        $this->assertSame('', $details['longitude']);
        $this->assertSame('', $details['organization']);
    }

    public function testNoLookupWithoutApiKey(): void
    {
        $mockHttp = $this->createMock(Client::class);

        $mockHttp->expects($this->never())
            ->method('get');

        $ipService = new InternetDataLookup(null, null, $this->cacheDir, null, $mockHttp);

        $details = $ipService->setIpAddress('8.8.8.8')->getDetails();

        $this->assertSame('', $details['country']);
        $this->assertSame('', $details['city']);
    }

    public function testUnreadableAnswerLeavesDetailsEmpty(): void
    {
        $mockHttp = $this->createMock(Client::class);

        $mockHttp->expects($this->once())
            ->method('get')
            ->willReturn(new Response(200, [], 'Bad Gateway'));

        $ipService = new InternetDataLookup('mockApiKey', null, $this->cacheDir, null, $mockHttp);

        $details = $ipService->setIpAddress('8.8.8.8')->getDetails();

        $this->assertSame('', $details['country']);
        $this->assertSame('', $details['city']);
    }
}
