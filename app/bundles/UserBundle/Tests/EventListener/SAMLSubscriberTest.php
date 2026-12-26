<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\EventListener;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\UserBundle\EventListener\SAMLSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\Router;

final class SAMLSubscriberTest extends TestCase
{
    /**
     * @var MockObject&RequestEvent
     */
    private MockObject $event;

    /**
     * @var MockObject&CoreParametersHelper
     */
    private MockObject $coreParametersHelper;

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

        $this->coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $this->router               = $this->createMock(Router::class);
    }

    /**
     * Checks that a SAML URL is sent to the login page when SAML is disabled.
     */
    public function testSamlUrlIsRedirectedToLoginIfSamlDisabled(): void
    {
        $redirect   = '/redirect';
        $subscriber = new SAMLSubscriber($this->coreParametersHelper, $this->router);

        $request             = $this->createMock(Request::class);
        $request->attributes = new ParameterBag();

        $request->method('getPathInfo')
            ->willReturn('/saml/login');

        $this->event->method('getRequest')
            ->willReturn($request);

        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('saml_idp_metadata')
            ->willReturn('');

        $this->router->expects($this->once())
            ->method('generate')
            ->with('login')
            ->willReturn($redirect);

        $this->event->expects($this->once())
            ->method('setResponse')
            ->with(new RedirectResponse($redirect));

        $subscriber->onKernelRequest($this->event);
    }

    /**
     * Checks that a SAML URL is left alone when SAML is enabled.
     */
    public function testRedirectIsIgnoredIfSamlEnabled(): void
    {
        $subscriber = new SAMLSubscriber($this->coreParametersHelper, $this->router);

        $request             = $this->createMock(Request::class);
        $request->attributes = new ParameterBag();

        $request->method('getPathInfo')
            ->willReturn('/saml/login');

        $this->event->method('getRequest')
            ->willReturn($request);

        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('saml_idp_metadata')
            ->willReturn('any_string');

        $this->router->expects($this->never())
            ->method('generate');

        $this->event->expects($this->never())
            ->method('setResponse');

        $subscriber->onKernelRequest($this->event);
    }

    /**
     * Lists requests to other pages whose full URL has "/saml/" in it.
     *
     * @return iterable<string, array{Request}>
     */
    public static function provideOtherRequests(): iterable
    {
        yield 'in the query string' => [Request::create('/s/contacts?search=/saml/')];
        yield 'in the folder of the installation' => [Request::create('/saml/mautic/index.php/s/login', server: [
            'SCRIPT_NAME'     => '/saml/mautic/index.php',
            'SCRIPT_FILENAME' => '/var/www/saml/mautic/index.php',
        ])];
    }

    /**
     * Checks that a request to another page is left alone when SAML is disabled.
     */
    #[DataProvider('provideOtherRequests')]
    public function testOtherRequestIsNotRedirectedIfSamlDisabled(Request $request): void
    {
        $this->event->method('getRequest')
            ->willReturn($request);
        $this->coreParametersHelper->method('get')
            ->willReturn('');
        $this->router->method('generate')
            ->willReturn('/s/login');
        $this->event->expects($this->never())
            ->method('setResponse');

        $subscriber = new SAMLSubscriber($this->coreParametersHelper, $this->router);
        $subscriber->onKernelRequest($this->event);
    }
}
