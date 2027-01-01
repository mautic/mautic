<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Event;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\PageBundle\Entity\Page;
use Symfony\Contracts\EventDispatcher\Event;

final class PageDisplayEvent extends Event
{
    /**
     * Preferred lead to be used in listeners.
     */
    private ?Lead $lead = null;

    /**
     * The timezone of the contact the page is shown to, when the request tells who they are. It is here on its own
     * so dates can be shown in it for a contact who turned tracking off, who is not the tracked contact.
     */
    private ?string $timezone = null;

    public function __construct(
        private string $content,
        private readonly Page $page,
        private array $params = [],
    ) {
    }

    /**
     * Returns the Page entity.
     */
    public function getPage(): Page
    {
        return $this->page;
    }

    /**
     * Get page content.
     */
    public function getContent(): string
    {
        return $this->content;
    }

    /**
     * Set page content.
     */
    public function setContent(string $content): void
    {
        $this->content = $content;
    }

    public function getParams(): array
    {
        return $this->params;
    }

    public function setParams(array $params): void
    {
        $this->params = $params;
    }

    public function getLead(): ?Lead
    {
        return $this->lead;
    }

    public function setLead(Lead $lead): void
    {
        $this->lead = $lead;
    }

    public function getTimezone(): ?string
    {
        return $this->timezone;
    }

    public function setTimezone(?string $timezone): void
    {
        $this->timezone = $timezone ?: null;
    }
}
