<?php

declare(strict_types=1);

namespace MauticPlugin\MauticFocusBundle\Tests\Unit\Security;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use MauticPlugin\MauticFocusBundle\Security\PersonalizationRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class PersonalizationRequestTest extends TestCase
{
    /** @param array<string, string> $headers */
    #[DataProvider('requests')]
    public function testRequiresPostAndExplicitOrigin(string $method, array $headers, bool $allowed): void
    {
        $parameters = $this->createMock(CoreParametersHelper::class);
        $parameters->method('get')->with('cors_valid_domains')->willReturn(['https://publisher.test', 'https://*.other.test', '*']);
        $policy = new PersonalizationRequest($parameters);
        $request = Request::create('https://mautic.test/focus/1/personalization', $method, [], [], [], $headers);

        $this->assertSame($allowed, $policy->isAllowed($request));
    }

    /** @return iterable<string, array{string, array<string, string>, bool}> */
    public static function requests(): iterable
    {
        $xhr = ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        yield 'same origin' => ['POST', $xhr + ['HTTP_ORIGIN' => 'https://mautic.test'], true];
        yield 'trusted external origin' => ['POST', $xhr + ['HTTP_ORIGIN' => 'https://publisher.test'], true];
        yield 'untrusted origin' => ['POST', $xhr + ['HTTP_ORIGIN' => 'https://publisher.test.example'], false];
        yield 'wildcard match' => ['POST', $xhr + ['HTTP_ORIGIN' => 'https://sub.other.test'], false];
        yield 'missing origin' => ['POST', $xhr, false];
        yield 'opaque origin' => ['POST', $xhr + ['HTTP_ORIGIN' => 'null'], false];
        yield 'script request' => ['GET', ['HTTP_ORIGIN' => 'https://mautic.test'], false];
        yield 'plain post' => ['POST', ['HTTP_ORIGIN' => 'https://mautic.test'], false];
    }
}
