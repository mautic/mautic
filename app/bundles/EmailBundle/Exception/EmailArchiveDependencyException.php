<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Exception;

final class EmailArchiveDependencyException extends EmailArchiveException
{
    public function __construct()
    {
        parent::__construct('A published campaign uses this email.');
    }

    public function getDependencyType(): string
    {
        return 'campaign';
    }
}
