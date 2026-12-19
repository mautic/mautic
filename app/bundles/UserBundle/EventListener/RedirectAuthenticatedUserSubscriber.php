<?php

declare(strict_types=1);

namespace Mautic\UserBundle\EventListener;

use Mautic\UserBundle\Controller\SecurityController;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class RedirectAuthenticatedUserSubscriber
{
    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST)]
    public function onKernelRequest(RequestEvent $event): void
    {
        $controller = $event->getRequest()->attributes->get('_controller');
        \assert(is_string($controller));

        if (!str_contains($controller, SecurityController::class)) {
            return;
        }

        // Don't redirect from OIDC actions - oidcRequiredAction needs user to link account,
        // oidcCheckAction needs to return 404 for direct access
        if (str_contains($controller, 'oidcRequiredAction')
            || str_contains($controller, 'oidcCheckAction')
            || str_contains($controller, 'oidcLoginAction')) {
            return;
        }

        // redirect user if they are already authenticated
        if ($this->authorizationChecker->isGranted('IS_AUTHENTICATED_FULLY')
            || $this->authorizationChecker->isGranted('IS_AUTHENTICATED_REMEMBERED')
        ) {
            $event->setResponse(new RedirectResponse($this->urlGenerator->generate('mautic_dashboard_index')));
        }
    }
}
