<?php

declare(strict_types=1);

namespace MauticPlugin\MauticCrmBundle\Api\Salesforce\Helper;

final class RequestUrl
{
    /**
     * Correctly generate the URL based on given URL parts.
     */
    public static function get(string $apiUrl, ?string $queryUrl, ?string $operation = null, ?string $object = null): string
    {
        if ($queryUrl) {
            return ($operation) ? sprintf($queryUrl.'/%s', $operation) : $queryUrl;
        }

        return sprintf($apiUrl.'/%s/%s', $object, $operation);
    }
}
