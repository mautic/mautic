<?php

namespace Mautic\CoreBundle\Controller;

use Mautic\CoreBundle\Event\BuildJsEvent;
use Mautic\CoreBundle\Event\BuildJsScope;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class JsController extends CommonController
{
    #[Route(
        path: '/mtc.js',
        name: 'mautic_js',
    )]
    public function indexAction(
        #[Autowire(param: 'kernel.debug')]
        bool $kernelDebug,
    ): Response {
        return $this->buildJs($kernelDebug);
    }

    #[Route(
        path: '/mautic-essential.js',
        name: 'mautic_essential_js',
    )]
    public function essentialAction(
        #[Autowire(param: 'kernel.debug')]
        bool $kernelDebug,
    ): Response {
        return $this->buildJs($kernelDebug, [BuildJsScope::RUNTIME, BuildJsScope::ESSENTIAL]);
    }

    #[Route(
        path: '/mautic-tracking.js',
        name: 'mautic_tracking_js',
    )]
    public function trackingAction(
        #[Autowire(param: 'kernel.debug')]
        bool $kernelDebug,
    ): Response {
        return $this->buildJs($kernelDebug, [BuildJsScope::TRACKING]);
    }

    /**
     * @param BuildJsScope[] $acceptedScopes
     */
    private function buildJs(bool $kernelDebug, array $acceptedScopes = [
        BuildJsScope::RUNTIME,
        BuildJsScope::ESSENTIAL,
        BuildJsScope::TRACKING,
    ]): Response
    {
        // Don't store a visitor with this request
        if (!defined('MAUTIC_NON_TRACKABLE_REQUEST')) {
            define('MAUTIC_NON_TRACKABLE_REQUEST', 1);
        }

        $event = new BuildJsEvent($this->getJsHeader(), $kernelDebug, $acceptedScopes);

        if ($this->dispatcher->hasListeners(BuildJsEvent::class)) {
            $this->dispatcher->dispatch($event);
        }

        return new Response($event->getJs(), Response::HTTP_OK, ['Content-Type' => 'application/javascript']);
    }

    /**
     * Build a JS header for the Mautic embedded JS.
     */
    private function getJsHeader(): string
    {
        $year = date('Y');

        return <<<JS_WRAP
/**
 * @package     MauticJS
 * @copyright   {$year} Mautic Contributors. All rights reserved.
 * @author      Mautic
 * @link        http://mautic.org
 * @license     GNU/GPLv3 http://www.gnu.org/licenses/gpl-3.0.html
 */
JS_WRAP;
    }
}
