<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\EventListener;

use LightSaml\Context\Profile\ProfileContext;
use LightSaml\Error\LightSamlContextException;
use LightSaml\Error\LightSamlException;
use LightSaml\Model\Protocol\Response as LightSamlResponse;
use Mautic\ApiBundle\State\ResponseStartProcessor;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\LazyResponseException;
use Symfony\Component\Security\Core\Exception\LogoutException;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class ExceptionListener extends ErrorListener
{
    /**
     * The attribute of the error request that holds the status code for an invalid request to the v2 API.
     */
    public const API_STATUS_CODE = 'apiStatusCode';

    /**
     * Mautic handles the exception well before the Symfony error listener does, so onKernelException runs
     * at a high priority instead of the -128 the parent asks for.
     *
     * @return array<string, mixed>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER_ARGUMENTS => 'onControllerArguments',
            KernelEvents::EXCEPTION            => [
                ['logKernelException', 0],
                ['onKernelException', 253],
            ],
            KernelEvents::RESPONSE             => ['removeCspHeader', -128],
        ];
    }

    /**
     * @param string|object|mixed[]|null $controller
     * @param array<class-string, int>   $apiStatusCodes the status codes of the v2 API, by exception class
     */
    public function __construct(
        private readonly RouterInterface $router,
        string|object|array|null $controller,
        LoggerInterface $logger,
        private readonly array $apiStatusCodes = [],
    ) {
        parent::__construct($controller, $logger);
    }

    public function onKernelException(ExceptionEvent $event, ?string $eventName = null, ?EventDispatcherInterface $eventDispatcher = null): void
    {
        $exception = $event->getThrowable();

        if ($exception instanceof LightSamlContextException) {
            $context = $exception->getContext(); // Get context BEFORE overwriting $exception
            // Convert the LightSamlException to a AuthenticationException so it can be passed in the session.
            $exception = new AuthenticationException($exception->getMessage());
            // Redirect to login page with message
            if (
                $context instanceof ProfileContext
                && $context->getInboundContext()->getMessage() instanceof LightSamlResponse
            ) {
                $message = $context->getInboundContext()->getMessage();
                if (
                    method_exists($message, 'getStatus')
                    && 'urn:oasis:names:tc:SAML:2.0:status:Success' === $message->getStatus()->getStatusCode()->getValue()
                ) {
                    $session = $event->getRequest()->attributes->get('_session');
                    if ($session) {
                        $session->clear();
                    }
                    $event->setResponse(new RedirectResponse($this->router->generate('mautic_saml_login_retry')));

                    return;
                }
            }
        }
        // not keeping elseif statement to prevent prevent inner if condition above
        if ($exception instanceof LightSamlException) {
            $session = $event->getRequest()->attributes->get('_session');
            if ($session) {
                $session->set(SecurityRequestAttributes::AUTHENTICATION_ERROR, $exception);
            }
            $event->setResponse(new RedirectResponse($this->router->generate('login')));

            return;
        }

        // The authentication wraps a response in the LazyResponseException @see \Symfony\Component\Security\Http\Event\LazyResponseEvent::setResponse
        if ($exception instanceof LazyResponseException) {
            $response = $exception->getResponse();

            if ($response instanceof RedirectResponse) {
                return;
            }
        }

        // Check for exceptions we don't want to handle
        if ($exception instanceof AuthenticationException || $exception instanceof AccessDeniedException || $exception instanceof LogoutException
        ) {
            return;
        }

        $apiStatusCode = $this->getApiStatusCode($exception, $event->getRequest());

        if (!$exception instanceof AccessDeniedHttpException && !$exception instanceof NotFoundHttpException) {
            $logLevel = null !== $apiStatusCode && $apiStatusCode < 500 ? LogLevel::ERROR : null;
            $this->logException($exception, sprintf('Uncaught PHP Exception %s: "%s" at %s line %s', $exception::class, $exception->getMessage(), $exception->getFile(), $exception->getLine()), $logLevel);
        }

        $exception = $event->getThrowable();
        $request   = $event->getRequest();
        $request   = $this->duplicateRequest($exception, $request);
        $request->attributes->set(self::API_STATUS_CODE, $apiStatusCode);
        try {
            $response = $event->getKernel()->handle($request, HttpKernelInterface::SUB_REQUEST, false);

            $event->setResponse($response);
        } catch (\Exception $e) {
            $this->logException(
                $e,
                sprintf(
                    'Exception thrown when handling an exception (%s: %s at %s line %s)',
                    $e::class,
                    $e->getMessage(),
                    $e->getFile(),
                    $e->getLine()
                )
            );

            $wrapper = $e;

            while ($prev = $wrapper->getPrevious()) {
                if ($exception === $wrapper = $prev) {
                    throw $e;
                }
            }

            $prev = new \ReflectionProperty('Exception', 'previous');
            $prev->setValue($wrapper, $exception);

            throw $e;
        }
    }

    /**
     * Returns the status code that the exception_to_status setting of API Platform has for an error in a request to the v2
     * API. The listener of API Platform uses that setting too, but this listener answers first. An error while the response
     * is built is not caused by the request, so it gets none.
     */
    private function getApiStatusCode(\Throwable $exception, Request $request): ?int
    {
        if (!$request->attributes->has('_api_operation') || $request->attributes->has(ResponseStartProcessor::REQUEST_ATTRIBUTE)) {
            return null;
        }

        foreach ($this->apiStatusCodes as $class => $statusCode) {
            if ($exception instanceof $class) {
                return $statusCode;
            }
        }

        return null;
    }
}
