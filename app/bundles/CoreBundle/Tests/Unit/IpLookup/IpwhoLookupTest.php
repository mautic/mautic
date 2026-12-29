<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\IpLookup;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Mautic\CoreBundle\IpLookup\IpwhoLookup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class IpwhoLookupTest extends TestCase
{
    private string $cacheDir = __DIR__.'/../../../../../../var/cache/test';

    public function testIpLookupSuccessful(): void
    {
        // Saved live reply, without its userAgent object
        $mockHandler = new MockHandler([new Response(200, [], '{"success":true,"data":{"ip":"18.3.8.190","geoLocation":{"continent":"North America","continentCode":"NA","country":"United States","countryCode":"US","capital":"Washington","region":"Massachusetts","regionCode":"MA","city":"Cambridge","postal_Code":"02139","dial_code":"+1","is_in_eu":false,"latitude":42.3649,"longitude":-71.0987,"accuracy_radius":20},"timezone":{"time_zone":"America/New_York","abbr":"EST","offset":-18000,"is_dst":false,"utc":"-05:00","current_time":"2026-12-29T01:15:30-05:00"},"flag":{"flag_Icon":"🇺🇸","flag_unicode":"U+1F1FA U+1F1F8"},"currency":{"code":"USD","symbol":"$","name":"US Dollar","name_plural":"US dollars"},"connection":{"asn_number":3,"asn_org":"Massachusetts Institute of Technology","isp":"Massachusetts Institute of Technology","org":"Massachusetts Institute of Technology","domain":null,"connection_type":"Cable/DSL"},"security":{"isVpn":false,"isTor":false,"isThreat":"low"}}}')]);
        $mockHttp    = new Client(['handler' => HandlerStack::create($mockHandler)]);
        $ipService   = new IpwhoLookup('test-key', null, $this->cacheDir, null, $mockHttp);

        $details = $ipService->setIpAddress('18.3.8.190')->getDetails();

        $this->assertSame('https://api.ipwho.org/ip/18.3.8.190', (string) $mockHandler->getLastRequest()?->getUri());
        $this->assertSame('Bearer test-key', $mockHandler->getLastRequest()->getHeaderLine('Authorization'));
        $this->assertSame('Cambridge', $details['city']);
        $this->assertSame('Massachusetts', $details['region']);
        $this->assertSame('02139', $details['zipcode']);
        $this->assertSame('United States', $details['country']);
        $this->assertEqualsWithDelta(42.3649, $details['latitude'], PHP_FLOAT_EPSILON);
        $this->assertEqualsWithDelta(-71.0987, $details['longitude'], PHP_FLOAT_EPSILON);
        $this->assertSame('America/New_York', $details['timezone']);
        $this->assertSame('Massachusetts Institute of Technology', $details['isp']);
        $this->assertSame('Massachusetts Institute of Technology', $details['organization']);
    }

    public function testNullFieldsAreLeftEmpty(): void
    {
        // Saved live reply: region, city and postal code are null for many addresses
        $mockHandler = new MockHandler([new Response(200, [], '{"success":true,"data":{"ip":"8.8.8.8","geoLocation":{"continent":"North America","continentCode":"NA","country":"United States","countryCode":"US","capital":"Washington","region":null,"regionCode":null,"city":null,"postal_Code":null,"dial_code":"+1","is_in_eu":false,"latitude":37.751,"longitude":-97.822,"accuracy_radius":1000},"timezone":{"time_zone":"America/Chicago","abbr":"CST","offset":-21600,"is_dst":false,"utc":"-06:00","current_time":"2026-12-28T23:57:22-06:00"},"flag":{"flag_Icon":"🇺🇸","flag_unicode":"U+1F1FA U+1F1F8"},"currency":{"code":"USD","symbol":"$","name":"US Dollar","name_plural":"US dollars"},"connection":{"asn_number":15169,"asn_org":"Google LLC","isp":"Google","org":"Google","domain":null,"connection_type":"Corporate"},"security":{"isVpn":false,"isTor":false,"isThreat":"low"}}}')]);
        $mockHttp    = new Client(['handler' => HandlerStack::create($mockHandler)]);
        $ipService   = new IpwhoLookup('test-key', null, $this->cacheDir, null, $mockHttp);

        $details = $ipService->setIpAddress('8.8.8.8')->getDetails();

        $this->assertSame('', $details['city']);
        $this->assertSame('', $details['region']);
        $this->assertSame('', $details['zipcode']);
        $this->assertSame('United States', $details['country']);
        $this->assertSame('Google', $details['isp']);
        $this->assertSame('Google', $details['organization']);
    }

    #[DataProvider('failedResponseProvider')]
    public function testFailedResponseIsLoggedAndLeavesDetailsEmpty(int $status, string $body): void
    {
        $mockHttp = new Client(['handler' => HandlerStack::create(new MockHandler([new Response($status, [], $body)]))]);
        $logger   = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $details = new IpwhoLookup('test-key', null, $this->cacheDir, $logger, $mockHttp)
            ->setIpAddress('203.0.113.9')
            ->getDetails();

        $this->assertSame([], array_filter($details));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function failedResponseProvider(): iterable
    {
        yield 'reserved or invalid address' => [404, '{"success":false,"message":"Reserved range/Invalid IP address"}'];
        yield 'invalid API key' => [401, '{"error":"invalid_api_key"}'];
        yield 'over the limit' => [429, ''];
        yield 'success false' => [200, '{"success":false,"message":"Reserved range/Invalid IP address"}'];
        yield 'not JSON' => [200, 'Bad Gateway'];
    }

    public function testNoLookupWithoutApiKey(): void
    {
        $mockHandler = new MockHandler();
        $mockHttp    = new Client(['handler' => HandlerStack::create($mockHandler)]);
        $logger      = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $details = new IpwhoLookup('', null, $this->cacheDir, $logger, $mockHttp)
            ->setIpAddress('8.8.8.8')
            ->getDetails();

        $this->assertNull($mockHandler->getLastRequest());
        $this->assertSame([], array_filter($details));
    }
}
