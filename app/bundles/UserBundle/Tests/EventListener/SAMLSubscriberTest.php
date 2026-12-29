<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\EventListener;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\UserBundle\EventListener\SAMLSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Router;

final class SAMLSubscriberTest extends TestCase
{
    private const LOGIN_URL = '/s/login';

    #[DataProvider('provideSamlRoutes')]
    public function testSamlRouteIsRedirectedToLoginIfSamlDisabled(string $route): void
    {
        $response = $this->getResponse($route, '');

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame(self::LOGIN_URL, $response->getTargetUrl());
    }

    #[DataProvider('provideSamlRoutes')]
    public function testSamlRouteIsLeftAloneIfSamlEnabled(string $route): void
    {
        $this->assertNotInstanceOf(Response::class, $this->getResponse($route, 'any_string'));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function provideSamlRoutes(): iterable
    {
        yield ['lightsaml_sp.login'];
        yield ['lightsaml_sp.login_check'];
        yield ['lightsaml_sp.metadata'];
        yield ['lightsaml_sp.discovery'];
        yield ['mautic_saml_login_retry'];
    }

    public function testOtherRouteIsLeftAloneIfSamlDisabled(): void
    {
        $this->assertNotInstanceOf(Response::class, $this->getResponse('mautic_page_public', ''));
    }

    /**
     * Returns the response that the subscriber gives to a request for the route, null when it lets the request pass.
     */
    private function getResponse(string $route, string $identityProviderMetadata): ?Response
    {
        $coreParametersHelper = $this->createStub(CoreParametersHelper::class);
        $coreParametersHelper->method('get')
            ->willReturn($identityProviderMetadata);

        $router = $this->createStub(Router::class);
        $router->method('generate')
            ->willReturn(self::LOGIN_URL);

        $request = new Request();
        $request->attributes->set('_route', $route);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        (new SAMLSubscriber($coreParametersHelper, $router))->onKernelRequest($event);

        return $event->getResponse();
    }
}
