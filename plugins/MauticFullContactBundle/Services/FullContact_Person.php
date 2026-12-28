<?php

declare(strict_types=1);

namespace MauticPlugin\MauticFullContactBundle\Services;

/**
 * This class handles everything related to the Person lookup API.
 *
 * @author   Keith Casey <contrib@caseysoftware.com>
 * @license  http://www.apache.org/licenses/LICENSE-2.0 Apache
 */
final class FullContact_Person extends FullContact_Base
{
    /**
     * Supported lookup methods.
     */
    protected array $_supportedMethods = ['email', 'phone', 'twitter'];

    protected string $_resourceUri      = '/person.json';

    public function lookupByEmail(string $search): ?\stdClass
    {
        $this->_execute(['email' => $search, 'method' => 'email']);

        return $this->response_obj;
    }

    public function lookupByEmailMD5(string $search): ?\stdClass
    {
        $this->_execute(['emailMD5' => $search, 'method' => 'email']);

        return $this->response_obj;
    }

    public function lookupByPhone(string $search): ?\stdClass
    {
        $this->_execute(['phone' => $search, 'method' => 'phone']);

        return $this->response_obj;
    }

    public function lookupByTwitter(string $search): ?\stdClass
    {
        $this->_execute(['twitter' => $search, 'method' => 'twitter']);

        return $this->response_obj;
    }
}
