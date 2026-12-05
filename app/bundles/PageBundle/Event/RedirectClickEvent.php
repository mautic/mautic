<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Event;

use Mautic\PageBundle\Entity\Redirect;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\EventDispatcher\Event;

final class RedirectClickEvent extends Event
{
    public function __construct(
        private readonly Redirect $redirect,
        private readonly Request $request,
        private readonly bool $isClickTracked,
        private readonly \DateTimeImmutable $clickedAt,
    ) {
    }

    public function getRedirect(): Redirect
    {
        return $this->redirect;
    }

    public function getRequest(): Request
    {
        return $this->request;
    }

    /**
     * False when the request isn't trackable or link click tracking is off. A tracked click can still be one that
     * the bot check leaves out of the hits.
     */
    public function isClickTracked(): bool
    {
        return $this->isClickTracked;
    }

    public function getClickedAt(): \DateTimeImmutable
    {
        return $this->clickedAt;
    }
}
