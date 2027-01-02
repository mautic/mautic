<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Mailer\Handover;

final class EmailHandoverClock
{
    private ?\DateTimeImmutable $frozen = null;

    public function now(): \DateTimeImmutable
    {
        return $this->frozen ?? new \DateTimeImmutable();
    }

    public function freeze(\DateTimeImmutable $when): void
    {
        $this->frozen = $when;
    }
}
