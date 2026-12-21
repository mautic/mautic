<?php

namespace Mautic\SmsBundle\Integration\Twilio;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\SmsBundle\Sms\MMSTransportInterface;
use Mautic\SmsBundle\Sms\TransportInterface;
use Psr\Log\LoggerInterface;
use Twilio\Exceptions\ConfigurationException;
use Twilio\Exceptions\TwilioException;
use Twilio\Rest\Client;

final class TwilioTransport implements TransportInterface, MMSTransportInterface
{
    private const string UNEXPECTED_RESPONSE_MESSAGE = 'mautic.sms.transport.twilio.unexpected_response';

    private ?Client $client = null;

    public function __construct(
        private readonly Configuration $configuration,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param string $content
     */
    public function sendSms(Lead $lead, $content): bool|string
    {
        return $this->sendMessage($lead, $content);
    }

    /**
     * @param array<mixed> $media
     */
    public function sendMms(Lead $lead, string $content, array $media): bool|string
    {
        return $this->sendMessage($lead, $content, $media);
    }

    /**
     * @param array<mixed> $media
     */
    private function sendMessage(Lead $lead, string $content, array $media = []): bool|string
    {
        $number = $lead->getLeadPhoneNumber();

        if (null === $number) {
            return false;
        }

        try {
            $messagingServiceSid = $this->configuration->getMessagingServiceSid();
            $this->configureClient();

            $messageInstance = $this->client->messages->create(
                $this->sanitizeNumber($number),
                $this->createPayload($messagingServiceSid, $content, $media)
            );

            // The SDK does not throw its own exception on a 3xx response with a JSON body, the message has no SID then
            if (null === $messageInstance->sid) {
                $this->logger->warning(self::UNEXPECTED_RESPONSE_MESSAGE);

                return self::UNEXPECTED_RESPONSE_MESSAGE;
            }

            return true;
        } catch (NumberParseException $numberParseException) {
            $this->logger->warning(
                $numberParseException->getMessage(),
                ['exception' => $numberParseException]
            );

            return $numberParseException->getMessage();
        } catch (ConfigurationException $configurationException) {
            $message = $configurationException->getMessage() ?: 'mautic.sms.transport.twilio.not_configured';
            $this->logger->warning(
                $message,
                ['exception' => $configurationException]
            );

            return $message;
        } catch (TwilioException $twilioException) {
            $this->logger->warning(
                $twilioException->getMessage(),
                ['exception' => $twilioException]
            );

            return $twilioException->getMessage();
        } catch (\TypeError $typeError) {
            // The SDK does not throw its own exception on a 3xx response, it fails on the empty body instead
            $this->logger->warning(
                self::UNEXPECTED_RESPONSE_MESSAGE,
                ['exception' => $typeError]
            );

            return self::UNEXPECTED_RESPONSE_MESSAGE;
        }
    }

    /**
     * @return string
     *
     * @throws NumberParseException
     */
    private function sanitizeNumber(string $number)
    {
        $util   = PhoneNumberUtil::getInstance();
        $parsed = $util->parse($number, 'US');

        return $util->format($parsed, PhoneNumberFormat::E164);
    }

    /**
     * @param mixed[] $media
     *
     * @return mixed[]
     */
    private function createPayload(string $messagingServiceSid, string $content, array $media): array
    {
        $payload = [
            'messagingServiceSid' => $messagingServiceSid,
            'body'                => $content,
        ];

        if ([] !== $media) {
            $payload['mediaUrl'] = $media;
        }

        return $payload;
    }

    /**
     * @throws ConfigurationException
     */
    private function configureClient(): void
    {
        if ($this->client) {
            // Already configured
            return;
        }

        $this->client = new Client(
            $this->configuration->getAccountSid(),
            $this->configuration->getAuthToken()
        );
    }
}
