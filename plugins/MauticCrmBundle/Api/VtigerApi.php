<?php

namespace MauticPlugin\MauticCrmBundle\Api;

use Mautic\PluginBundle\Exception\ApiErrorException;
use MauticPlugin\MauticCrmBundle\Integration\VtigerIntegration;

/**
 * @property VtigerIntegration $integration
 */
final class VtigerApi extends CrmApi
{
    private string $element = 'Leads';

    private function request(string $operation, string $element, array $elementData = [], string $method = 'GET'): mixed
    {
        $tokenData = $this->integration->getKeys();

        $request_url = $this->integration->getApiUrl();
        $parameters  = [
            'operation'   => $operation,
            'sessionName' => $tokenData['sessionName'],
            'elementType' => $element,
        ];

        if ([] !== $elementData) {
            $parameters['element'] = json_encode($elementData);
        }
        $response = $this->integration->makeRequest($request_url, $parameters, $method);

        if (!empty($response['error'])) {
            $error = $response['error']['message'];

            throw new ApiErrorException($error);
        }

        return $response['result'];
    }

    public function listTypes(): mixed
    {
        return $this->request('listtypes', $this->element);
    }

    /**
     * List leads.
     */
    public function getLeadFields(string $object): mixed
    {
        if ('company' === $object) {
            $object = 'Accounts';
        } else {
            $object = $this->element;
        }

        return $this->request('describe', $object);
    }

    public function createLead(array $data): mixed
    {
        return $this->request('create', $this->element, $data, 'POST');
    }
}
