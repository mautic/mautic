<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\EventListener;

use Mautic\UserBundle\EventListener\SAMLSubscriber;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Router;

#[AllowMockObjectsWithoutExpectations]
final class SAMLSubscriberTest extends TestCase
{
    /**
     * @var MockObject&RequestEvent
     */
    private MockObject $event;

    /**
     * @var MockObject&Router
     */
    private MockObject $router;

    protected function setUp(): void
    {
        $this->event = $this->createMock(RequestEvent::class);
        $this->event->expects($this->once())
            ->method('isMainRequest')
            ->willReturn(true);

        $this->router = $this->createMock(Router::class);
    }

    /**
     * Because this subscriber is removed from the kernel if the SAML is disabled,
     * this need to be tested always in the case it's enabled.
     */
    public function testRedirectIsIgnoredIfSamlEnabled(): void
    {
        $redirect   = '/redirect';
        $subscriber = new SAMLSubscriber($this->router);

        $request             = $this->createMock(Request::class);
        $request->attributes = new ParameterBag();

        $request->method('getRequestUri')
            ->willReturn('/saml/login');

        $this->event->method('getRequest')
            ->willReturn($request);

        $this->router->expects($this->once())
            ->method('generate')
            ->with('login')
            ->willReturn($redirect);

        $this->event->expects($this->once())
            ->method('setResponse')
            ->with(self::callback(static fn (RedirectResponse $response): bool => $redirect === $response->getTargetUrl() && Response::HTTP_FOUND === $response->getStatusCode()));

        $subscriber->onKernelRequest($this->event);
    }
}
