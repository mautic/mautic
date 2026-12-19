<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\EventListener;

use Mautic\DashboardBundle\Controller\DashboardController;
use Mautic\UserBundle\Controller\SecurityController;
use Mautic\UserBundle\EventListener\RedirectAuthenticatedUserSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class RedirectAuthenticatedUserSubscriberTest extends TestCase
{
    #[DataProvider('provideGrantedAttributes')]
    public function testAuthenticatedUserIsRedirectedToDashboard(string $grantedAttribute): void
    {
        $event = $this->dispatch(SecurityController::class.'::loginAction', $grantedAttribute);

        $response = $event->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('/s/dashboard', $response->getTargetUrl());
    }

    /**
     * @return \Iterator<string, array{string}>
     */
    public static function provideGrantedAttributes(): \Iterator
    {
        yield 'fully authenticated' => ['IS_AUTHENTICATED_FULLY'];
        yield 'remembered' => ['IS_AUTHENTICATED_REMEMBERED'];
    }

    public function testAnonymousUserIsNotRedirected(): void
    {
        $event = $this->dispatch(SecurityController::class.'::loginAction', null);

        $this->assertNull($event->getResponse());
    }

    #[DataProvider('provideIgnoredControllers')]
    public function testIgnoredControllers(string $controller): void
    {
        $event = $this->dispatch($controller, 'IS_AUTHENTICATED_FULLY');

        $this->assertNull($event->getResponse());
    }

    /**
     * @return \Iterator<string, array{string}>
     */
    public static function provideIgnoredControllers(): \Iterator
    {
        yield 'another controller' => [DashboardController::class.'::indexAction'];
        yield 'OIDC required' => [SecurityController::class.'::oidcRequiredAction'];
        yield 'OIDC check' => [SecurityController::class.'::oidcCheckAction'];
        yield 'OIDC login' => [SecurityController::class.'::oidcLoginAction'];
    }

    private function dispatch(string $controller, ?string $grantedAttribute): RequestEvent
    {
        $authorizationChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authorizationChecker->method('isGranted')
            ->willReturnCallback(static fn (string $attribute): bool => $attribute === $grantedAttribute);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/s/dashboard');

        $request = new Request(attributes: ['_controller' => $controller]);
        $event   = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        new RedirectAuthenticatedUserSubscriber($authorizationChecker, $urlGenerator)->onKernelRequest($event);

        return $event;
    }
}
