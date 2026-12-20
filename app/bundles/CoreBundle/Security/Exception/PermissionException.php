<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Security\Exception;

class PermissionException extends \InvalidArgumentException
{
    /**
     * @var int
     */
    protected $code = 403;
}
