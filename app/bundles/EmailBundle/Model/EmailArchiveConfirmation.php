<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Model;

enum EmailArchiveConfirmation
{
    case STANDARD;
    case UNPUBLISH;
}
