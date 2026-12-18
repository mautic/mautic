<?php

declare(strict_types=1);

namespace MauticPlugin\MauticFullContactBundle\Services;

/**
 * This class just tells us what icons we have available.
 *
 * @author   Keith Casey <contrib@caseysoftware.com>
 * @license  http://www.apache.org/licenses/LICENSE-2.0 Apache
 */
final class FullContact_Icon extends FullContact_Base
{
    protected array $_supportedMethods = ['available'];

    protected string $_resourceUri      = '/icon/';

    public function available(): ?\stdClass
    {
        $this->_execute(['method' => 'available']);

        return $this->response_obj;
    }
}
