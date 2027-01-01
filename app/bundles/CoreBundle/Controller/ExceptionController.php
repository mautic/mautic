<?php

namespace Mautic\CoreBundle\Controller;

use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Validator\Exception\ValidationException;
use Mautic\ApiBundle\Helper\RequestHelper;
use Mautic\CoreBundle\Helper\ThemeHelper;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotAcceptableHttpException;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;
use Symfony\Component\HttpKernel\Log\DebugLoggerInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;

final class ExceptionController extends CommonController
{
    public function showAction(Request $request, \Throwable $exception, ThemeHelper $themeHelper, ?DebugLoggerInterface $logger = null): JsonResponse|Response
    {
        $rejectedFields = $exception instanceof ValidationException ? $this->getMessagesByField($exception->getConstraintViolationList()) : [];
        $formatMessage  = $this->getFormatMessage($exception, $this->getParentRequest());
        $exception      = FlattenException::createFromThrowable($exception, $exception->getCode(), $request->headers->all());
        $class          = $exception->getClass();
        $currentContent = $this->getAndCleanOutputBuffering((int) $request->headers->get('X-Php-Ob-Level', -1));
        $layout         = 'prod' == MAUTIC_ENV ? 'Error' : 'Exception';
        $code           = $exception->getStatusCode();

        // All valid status codes are within the range of 100 to 599, inclusive
        // @see https://www.rfc-editor.org/rfc/rfc9110.html#name-status-codes
        if ($code < 100 || $code > 599) {
            // thrown exception that didn't set a code
            $code = 500;
        }

        // Special handling for oauth and api urls
        if (
            (str_contains($request->getUri(), '/oauth') && !str_contains($request->getUri(), 'authorize'))
            || RequestHelper::isApiRequest($request)
            || (!defined('MAUTIC_AJAX_VIEW') && str_contains($request->server->get('HTTP_ACCEPT', ''), 'application/json'))
        ) {
            $allowRealMessage =
                'dev' === MAUTIC_ENV
                || [] !== $rejectedFields
                || str_contains($class, 'UnexpectedValueException')
                || str_contains($class, 'NotFoundHttpException')
                || str_contains($class, 'AccessDeniedHttpException');

            $message   = $formatMessage ?? ($allowRealMessage
                ? $exception->getMessage()
                : $this->translator->trans(
                    'mautic.core.error.generic',
                    ['%code%' => $code]
                ));
            $dataArray = [
                'errors' => [
                    [
                        'message' => $message,
                        'code'    => $code,
                        'type'    => null,
                    ],
                ],
            ];

            if ([] !== $rejectedFields) {
                $dataArray['errors'][0]['details'] = $rejectedFields;
            }

            if ('dev' == MAUTIC_ENV) {
                $dataArray['trace'] = $exception->getTrace();
            }

            // Normal behavior in Symfony dev mode is to send 200 with error message,
            // but this is used in prod mode for all "/api" requests too. (#224)
            return new JsonResponse($dataArray, $code);
        }

        if ($request->get('prod')) {
            $layout = 'Error';
        }

        $anonymous    = $this->security->isAnonymous();
        $baseTemplate = '@MauticCore/Default/slim.html.twig';
        if ($anonymous) {
            if ($templatePage = $themeHelper->getTheme()->getErrorPageTemplate((string) $code)) {
                $baseTemplate = $templatePage;
            }
        }

        $template   = "@MauticCore/{$layout}/{$code}.html.twig";
        if (!$this->twig->getLoader()->exists($template)) {
            $template = "@MauticCore/{$layout}/base.html.twig";
        }

        $statusText = Response::$statusTexts[$code] ?? '';

        $url      = $request->getRequestUri();
        $urlParts = parse_url($url);

        return $this->delegateView(
            [
                'viewParameters'  => [
                    'baseTemplate'   => $baseTemplate,
                    'status_code'    => $code,
                    'status_text'    => $statusText,
                    'exception'      => $exception,
                    'logger'         => $logger,
                    'currentContent' => $currentContent,
                    'isPublicPage'   => $anonymous,
                ],
                'contentTemplate' => $template,
                'passthroughVars' => [
                    'error' => [
                        'code'      => $code,
                        'text'      => $statusText,
                        'exception' => ('dev' == MAUTIC_ENV) ? $exception->getMessage() : '',
                        'trace'     => ('dev' == MAUTIC_ENV) ? $exception->getTrace() : '',
                    ],
                    'route' => $urlParts['path'] ?? $url,
                ],
                'responseCode'    => $code,
            ]
        );
    }

    /**
     * Returns the message for a request whose format, or the format it asks for, is not supported in the v2 API. The
     * message of API Platform repeats the header of the request, which may not be valid in JSON.
     */
    private function getFormatMessage(\Throwable $exception, ?Request $failedRequest): ?string
    {
        $operation = $failedRequest?->attributes->get('_api_operation');
        if (!$operation instanceof HttpOperation) {
            return null;
        }

        return match (true) {
            $exception instanceof UnsupportedMediaTypeHttpException => $this->translator->trans('mautic.core.error.unsupported_media_type', ['%formats%' => $this->getMimeTypes($operation->getInputFormats())]),
            $exception instanceof NotAcceptableHttpException        => $this->translator->trans('mautic.core.error.not_acceptable', ['%formats%' => $this->getMimeTypes($this->getOutputFormats($operation, $failedRequest))]),
            default                                                 => null,
        };
    }

    /**
     * Returns the formats that a request can ask for. An address that ends in a format, for example ".json", allows only this one.
     *
     * @return array<int|string, string|string[]>
     */
    private function getOutputFormats(HttpOperation $operation, Request $request): array
    {
        $formats     = $operation->getOutputFormats() ?? [];
        $routeFormat = (string) $request->attributes->get('_format');

        return isset($formats[$routeFormat]) ? [$routeFormat => $formats[$routeFormat]] : $formats;
    }

    /**
     * @param array<int|string, string|string[]>|null $formats
     */
    private function getMimeTypes(?array $formats): string
    {
        return implode(', ', array_merge(...array_map(static fn (array|string $mimeTypes): array => (array) $mimeTypes, array_values($formats ?? []))));
    }

    /**
     * Returns the messages of every rejected field, in the format that the v1 API uses for the details of an error.
     *
     * @return array<string, string[]>
     */
    private function getMessagesByField(ConstraintViolationListInterface $violations): array
    {
        $messages = [];
        foreach ($violations as $violation) {
            $messages[$violation->getPropertyPath()][] = (string) $violation->getMessage();
        }

        return $messages;
    }

    private function getAndCleanOutputBuffering(?int $startObLevel): string|false
    {
        if (ob_get_level() <= $startObLevel) {
            return '';
        }

        Response::closeOutputBuffers($startObLevel + 1, true);

        return ob_get_clean();
    }
}
