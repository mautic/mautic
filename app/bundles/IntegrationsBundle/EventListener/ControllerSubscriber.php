<?php

declare(strict_types=1);

namespace Mautic\IntegrationsBundle\EventListener;

use Mautic\IntegrationsBundle\Controller\ConfigController;
use Mautic\IntegrationsBundle\Exception\IntegrationNotFoundException;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use Mautic\PluginBundle\Controller\PluginController;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Controller\ControllerResolverInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class ControllerSubscriber
{
    public function __construct(
        private IntegrationsHelper $integrationsHelper,
        private ControllerResolverInterface $resolver,
        private IntegrationHelper $integrationHelper,
    ) {
    }

    #[AsEventListener(
        event: KernelEvents::CONTROLLER,
    )]
    public function onKernelController(ControllerEvent $event): void
    {
        $request = $event->getRequest();

        if (PluginController::class.'::configAction' === ($request->attributes->all()['_controller'] ?? $request->query->all()['_controller'] ?? $request->request->all()['_controller'] ?? null)) {
            $integrationName = $request->attributes->all()['name'] ?? $request->query->all()['name'] ?? $request->request->all()['name'] ?? null;
            $page            = $request->attributes->all()['page'] ?? $request->query->all()['page'] ?? $request->request->all()['page'] ?? null;

            try {
                try {
                    $this->integrationsHelper->getIntegration($integrationName);
                } catch (IntegrationNotFoundException) {
                    // The settings row may not exist yet; the legacy helper creates the missing ones, as the plugin list does
                    $this->integrationHelper->getIntegrationObject($integrationName);
                    $this->integrationsHelper->getIntegration($integrationName);
                }

                $request->attributes->add(
                    [
                        'integration'   => $integrationName,
                        'page'          => $page,
                        '_controller'   => ConfigController::class.'::editAction',
                        '_route_params' => [
                            'integration' => $integrationName,
                            'page'        => $page,
                        ],
                    ]
                );

                $controller = $this->resolver->getController($request);
                $event->setController($controller);
            } catch (IntegrationNotFoundException) {
                // Old integration so ignore and let old PluginBundle code handle it
            }
        }
    }
}
