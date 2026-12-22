<?php

namespace Mautic\CoreBundle\Event;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\Event;

abstract class AbstractCustomRequestEvent extends Event
{
    protected ?Request $request = null;

    /**
     * @var string
     */
    protected $route;

    protected ?array $routeParams = [];

    public function __construct(?Request $request = null)
    {
        if ($request) {
            /** @var Request $resolvedRequest */
            $resolvedRequest = ($request->isXmlHttpRequest() && $request->attributes->has('request')) ? $request->attributes->get('request') : $request;
            $this->request   = $resolvedRequest;
            if ($this->request->attributes->has('ajaxRoute')) {
                $ajaxRoute         = $this->request->attributes->get('ajaxRoute');
                $this->route       = $ajaxRoute['_route'];
                $this->routeParams = $ajaxRoute['_route_params'];
            } else {
                $this->route       = $this->request->attributes->get('_route');
                $this->routeParams = $this->request->attributes->get('_route_params');
            }

            $this->routeParams ??= [];
        }
    }

    public function getRequest(): ?Request
    {
        return $this->request;
    }

    /**
     * Get Symfony route name for the current view.
     *
     * @return array|mixed
     */
    public function getRoute(bool $withParams = false)
    {
        return ($withParams) ? [$this->route, $this->routeParams] : $this->route;
    }

    public function checkRouteContext(array|string|null $route): bool
    {
        if (null == $this->request) {
            return false;
        }

        if (null !== $route) {
            [$currentRoute, $routeParams]     = $this->getRoute(true);
            $givenRoute                       = $route;
            $givenRouteParams                 = [];
            if (is_array($route)) {
                [$givenRoute, $givenRouteParams] = $route;
            }

            if ($givenRoute !== $currentRoute) {
                return false;
            }

            foreach ($givenRouteParams as $param => $value) {
                if (!isset($routeParams[$param]) || $value !== $routeParams[$param]) {
                    return false;
                }
            }
        }

        return true;
    }
}
