<?php

declare(strict_types=1);

namespace MauticPlugin\MauticFullContactBundle\Services;

/**
 * This class handles all the Location information.
 *
 * @author   Keith Casey <contrib@caseysoftware.com>
 * @license  http://www.apache.org/licenses/LICENSE-2.0 Apache
 */
final class FullContact_Location extends FullContact_Base
{
    /**
     * Supported lookup methods.
     */
    protected array $_supportedMethods = ['normalizer', 'enrichment'];

    protected string $_resourceUri      = '';

    /**
     * This takes a name and breaks it into its individual parts.
     *
     * @param string $casing -> valid values are uppercase, lowercase, titlecase
     */
    public function normalizer(string $place, bool $includeZeroPopulation = false, string $casing = 'titlecase'): ?\stdClass
    {
        $includeZeroPopulation = ($includeZeroPopulation) ? 'true' : 'false';

        $this->_resourceUri = '/address/locationNormalizer.json';
        $this->_execute(['place' => $place, 'includeZeroPopulation' => $includeZeroPopulation,
            'method'             => 'normalizer', 'casing' => $casing, ]);

        return $this->response_obj;
    }

    public function enrichment(string $place, bool $includeZeroPopulation = false, string $casing = 'titlecase'): ?\stdClass
    {
        $includeZeroPopulation = ($includeZeroPopulation) ? 'true' : 'false';

        $this->_resourceUri = '/address/locationEnrichment.json';
        $this->_execute(['place' => $place, 'includeZeroPopulation' => $includeZeroPopulation,
            'method'             => 'enrichment', 'casing' => $casing, ]);

        return $this->response_obj;
    }
}
