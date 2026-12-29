<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Event;

use Mautic\CoreBundle\Event\CommonEvent;
use Mautic\FormBundle\Entity\Form;

final class FormResultsExportEvent extends CommonEvent
{
    /**
     * @param array<int, array<string, mixed>> $results
     */
    public function __construct(
        private readonly Form $form,
        private array $results,
    ) {
    }

    public function getForm(): Form
    {
        return $this->form;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getResults(): array
    {
        return $this->results;
    }

    /**
     * @param array<int, array<string, mixed>> $results
     */
    public function setResults(array $results): void
    {
        $this->results = $results;
    }
}
