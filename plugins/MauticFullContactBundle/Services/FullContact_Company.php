<?php

declare(strict_types=1);

namespace MauticPlugin\MauticFullContactBundle\Services;

/**
 * This class handles everything related to the Company lookup API.
 *
 * @author   Adam Curtis <me@alc.im>
 * @license  http://www.apache.org/licenses/LICENSE-2.0 Apache
 */
final class FullContact_Company extends FullContact_Base
{
    /**
     * Supported lookup methods.
     */
    protected array $_supportedMethods = ['domain'];

    protected string $_resourceUri      = '/company/lookup.json';

    public function lookupByDomain(string $search): ?\stdClass
    {
        $this->_execute(['domain' => $search, 'method' => 'domain']);

        return $this->response_obj;
    }
}
