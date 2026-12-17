<?php

declare(strict_types=1);

namespace MauticPlugin\MauticFocusBundle\Security;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Symfony\Component\HttpFoundation\Request;

final readonly class PersonalizationRequest
{
    public function __construct(private CoreParametersHelper $parameters)
    {
    }

    public function isAllowed(Request $request): bool
    {
        $origin = $request->headers->get('Origin');

        if (!$request->isMethod(Request::METHOD_POST) || !$request->isXmlHttpRequest()
            || null === $origin || 'null' === $origin) {
            return false;
        }

        // Use exact origins for contact data, even when tracking CORS is unrestricted.
        return $request->getSchemeAndHttpHost() === $origin
            || in_array($origin, (array) $this->parameters->get('cors_valid_domains'), true);
    }
}
