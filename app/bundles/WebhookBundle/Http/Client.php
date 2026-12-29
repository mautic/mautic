<?php

namespace Mautic\WebhookBundle\Http;

use GuzzleHttp\Psr7\Request;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PrivateAddressChecker;
use Mautic\WebhookBundle\Exception\PrivateAddressException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;

final readonly class Client
{
    public function __construct(
        private CoreParametersHelper $coreParametersHelper,
        private \GuzzleHttp\Client $httpClient,
        private PrivateAddressChecker $privateAddressChecker,
    ) {
    }

    /**
     * @throws ClientExceptionInterface
     */
    public function post(string $url, array $payload, ?string $secret = null): ResponseInterface
    {
        $jsonPayload = json_encode($payload);
        $signature   = null === $secret ? '' : base64_encode(hash_hmac('sha256', $jsonPayload, $secret, true));
        $headers     = [
            'Content-Type'      => 'application/json',
            'X-Origin-Base-URL' => (string) $this->coreParametersHelper->get('site_url'),
            'Webhook-Signature' => $signature,
            'User-Agent'        => 'Webhook',
        ];

        $allowedPrivateAddresses = $this->coreParametersHelper->get('webhook_allowed_private_addresses');
        $this->privateAddressChecker->setAllowedPrivateAddresses($allowedPrivateAddresses);

        if (!$this->privateAddressChecker->isAllowedUrl($url)) {
            throw new PrivateAddressException();
        }

        return $this->httpClient->sendRequest(new Request('POST', $url, $headers, $jsonPayload));
    }
}
