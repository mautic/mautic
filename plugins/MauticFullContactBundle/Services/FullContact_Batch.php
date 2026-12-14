<?php

declare(strict_types=1);

namespace MauticPlugin\MauticFullContactBundle\Services;

use MauticPlugin\MauticFullContactBundle\Exception\NoCreditException;
use MauticPlugin\MauticFullContactBundle\Exception\NotImplementedException;
use stdClass;

/**
 * This class handles everything related to the Company lookup API.
 *
 * @author   Adam Curtis <me@alc.im>
 * @license  http://www.apache.org/licenses/LICENSE-2.0 Apache
 */
final class FullContact_Batch extends FullContact_Base
{
    protected string $_resourceUri = '/batch.json';

    /**
     * @throws NoCreditException
     * @throws NotImplementedException
     */
    public function sendRequests(array $requests): ?stdClass
    {
        $this->_execute([], ['requests' => $requests]);

        return $this->response_obj;
    }
}
