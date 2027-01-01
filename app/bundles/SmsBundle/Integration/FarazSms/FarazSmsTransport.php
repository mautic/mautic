<?php

declare(strict_types=1);

namespace Mautic\SmsBundle\Integration\FarazSms;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use Mautic\SmsBundle\Sms\TransportInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class FarazSmsTransport implements TransportInterface
{
    public function __construct(
        private readonly IntegrationHelper $integrationHelper,
        private readonly HttpClientInterface $client,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @param string $content
     */
    public function sendSms(Lead $lead, $content): bool|string
    {
        $number = $lead->getLeadPhoneNumber();

        if (null === $number) {
            return false;
        }

        $recipient = preg_replace('/[\s()\-]/', '', $number) ?? '';
        foreach (['+98', '0098', '98'] as $prefix) {
            if (str_starts_with($recipient, $prefix)) {
                $recipient = '0'.substr($recipient, strlen($prefix));
                break;
            }
        }

        if (1 !== preg_match('/\A09[0-9]{9}\z/', $recipient)) {
            return $this->error('mautic.sms.farazsms.invalid_number');
        }

        $integration = $this->integrationHelper->getIntegrationObject('FarazSms');
        $settings    = $integration?->getIntegrationSettings();

        if (!$integration || !$settings || !$settings->getIsPublished()) {
            return $this->error('mautic.sms.farazsms.not_configured');
        }

        $keys       = $integration->getDecryptedApiKeys() ?? [];
        $lineNumber = (string) ($keys['username'] ?? '');
        $apiKey     = (string) ($keys['password'] ?? '');

        if ('' === $apiKey || 1 !== preg_match('/\A[0-9]+\z/', $lineNumber)) {
            return $this->error('mautic.sms.farazsms.not_configured');
        }

        try {
            $response = $this->client->request(
                'POST',
                'https://api.farazsms.com/ws/v1/sms/simple',
                [
                    'headers' => [
                        'Api-Key' => $apiKey,
                        'Accept'  => 'application/json',
                    ],
                    'json' => [
                        'text'          => $content,
                        'recipients'    => [$recipient],
                        'line_number'   => $lineNumber,
                        'number_format' => 'english',
                    ],
                    'timeout'       => 15,
                    'max_redirects' => 0,
                ]
            );
            $status = $response->getStatusCode();
            $result = json_decode($response->getContent(false), true);
        } catch (ExceptionInterface $exception) {
            $this->logger->warning('Faraz SMS request failed.', ['exception_type' => $exception::class]);

            return $this->error('mautic.sms.farazsms.failed');
        }

        $data  = is_array($result) ? ($result['data'] ?? null) : null;
        $state = is_array($data) ? ($data['status'] ?? null) : null;

        if (
            $status < 200 || $status >= 300
            || !is_array($result)
            || 'success' !== ($result['status'] ?? null)
            || in_array($state, ['insufficient-balance', 'cancelled', 'rejected'], true)
        ) {
            $this->logger->warning('Faraz SMS did not accept the message.', ['status' => $status]);

            return $this->error('mautic.sms.farazsms.failed');
        }

        return true;
    }

    private function error(string $key): string
    {
        return $this->translator->trans($key);
    }
}
