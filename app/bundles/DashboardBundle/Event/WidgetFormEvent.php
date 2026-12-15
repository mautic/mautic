<?php

declare(strict_types=1);

namespace Mautic\DashboardBundle\Event;

use Mautic\CoreBundle\Event\CommonEvent;

final class WidgetFormEvent extends CommonEvent
{
    /**
     * @var array<string, mixed>|null
     */
    private ?array $form = null;

    private ?string $type = null;

    /**
     * Set the widget type.
     */
    public function setType(?string $type): void
    {
        $this->type = $type;
    }

    /**
     * Get the widget type.
     */
    public function getType(): ?string
    {
        return $this->type;
    }

    /**
     * Set the widget form.
     *
     * @param array<string, mixed> $form
     */
    public function setForm(array $form): void
    {
        $this->form = $form;
    }

    /**
     * Returns the widget edit form.
     *
     * @return array<string, mixed>|null
     */
    public function getForm(): ?array
    {
        return $this->form;
    }
}
