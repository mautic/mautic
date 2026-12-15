<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\MonitoredEmail;

final class Attachment
{
    public ?string $id = null;

    public ?string $name = null;

    public ?string $filePath = null;
}
