<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Event;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Symfony\Contracts\EventDispatcher\Event;

class ListChangeEvent extends Event
{
    private ?Lead $lead = null;

    /**
     * @var array<Lead|array<string, mixed>>|null
     */
    private ?array $leads = null;

    /**
     * @param array<Lead|array<string, mixed>>|Lead $leads contacts as entities, or as rows with an "id" key as a segment rebuild sends them
     */
    public function __construct(
        Lead|array $leads,
        private readonly LeadList $list,
        private readonly bool $added = true,
        private readonly ?\DateTime $date = null,
    ) {
        if (is_array($leads)) {
            $this->leads = $leads;
        } else {
            $this->lead = $leads;
        }
    }

    /**
     * Returns the Lead entity.
     */
    public function getLead(): ?Lead
    {
        return $this->lead;
    }

    public function getList(): LeadList
    {
        return $this->list;
    }

    /**
     * Returns batch array of leads.
     *
     * @return array<Lead|array<string, mixed>>|null
     */
    public function getLeads(): ?array
    {
        return $this->leads;
    }

    public function wasAdded(): bool
    {
        return $this->added;
    }

    public function wasRemoved(): bool
    {
        return !$this->added;
    }

    public function getDate(): ?\DateTime
    {
        return $this->date;
    }
}
