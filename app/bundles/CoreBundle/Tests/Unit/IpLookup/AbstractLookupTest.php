<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\IpLookup;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Mautic\CoreBundle\IpLookup\IpstackLookup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AbstractLookupTest extends TestCase
{
    /**
     * @return iterable<string, array{Response, string}>
     */
    public static function secondResponseProvider(): iterable
    {
        yield 'the service knows only the country' => [new Response(200, [], '{"country_name":"Germany"}'), 'Germany'];
        yield 'the service knows nothing' => [new Response(200, [], '{}'), ''];
        yield 'the service answers with an error' => [new Response(500), ''];
    }

    #[DataProvider('secondResponseProvider')]
    public function testLookupKeepsNoDetailOfThePreviousAddress(Response $secondResponse, string $expectedCountry): void
    {
        $firstResponse = new Response(200, [], '{"country_name":"United States","region_name":"California","city":"San Francisco","zip":"94107","time_zone":"America/Los_Angeles","latitude":37.7697,"longitude":-122.3933,"isp":"Provider","organization":"Company","extra":"Extra"}');
        $client        = new Client(['handler' => HandlerStack::create(new MockHandler([$firstResponse, $secondResponse]))]);
        $lookup        = new IpstackLookup('token', null, null, new NullLogger(), $client);

        $this->assertNotContains('', $lookup->setIpAddress('192.0.2.1')->getDetails());

        $this->assertSame(
            [
                'city'         => '',
                'region'       => '',
                'zipcode'      => '',
                'country'      => $expectedCountry,
                'latitude'     => '',
                'longitude'    => '',
                'isp'          => '',
                'organization' => '',
                'timezone'     => '',
                'extra'        => '',
            ],
            $lookup->setIpAddress('192.0.2.2')->getDetails()
        );
    }
}
