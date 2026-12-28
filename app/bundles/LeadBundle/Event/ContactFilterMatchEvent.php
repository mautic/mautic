<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched for each filter of dynamic content (web and email) before core evaluates it.
 * A listener that evaluates the filter sets the result; core then uses it in the AND/OR logic.
 */
final class ContactFilterMatchEvent extends Event
{
    private ?bool $matched = null;

    /**
     * @param array<string, mixed> $filter
     * @param array<string, mixed> $contact
     */
    public function __construct(
        private readonly array $filter,
        private readonly array $contact,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function getFilter(): array
    {
        return $this->filter;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContact(): array
    {
        return $this->contact;
    }

    public function setMatched(bool $matched): void
    {
        $this->matched = $matched;
        $this->stopPropagation();
    }

    public function isEvaluated(): bool
    {
        return null !== $this->matched;
    }

    public function isMatched(): bool
    {
        return true === $this->matched;
    }
}
