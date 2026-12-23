<?php

declare(strict_types=1);

namespace Mautic\FormBundle\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\FormRepository;
use Mautic\FormBundle\Entity\Submission;

#[AsDoctrineListener(Events::postPersist)]
#[AsDoctrineListener(Events::postRemove)]
#[AsDoctrineListener(Events::postFlush)]
#[AsDoctrineListener(Events::onClear)]
final class SubmissionSubscriber
{
    /**
     * @var int[]
     */
    private array $formIdsOfSavedSubmissions = [];

    /**
     * @var int[]
     */
    private array $formIdsOfDeletedSubmissions = [];

    public function __construct(
        private readonly FormRepository $formRepository,
    ) {
    }

    /**
     * Keep the denormalised forms.submission_count in lock-step with the actual
     * number of form_submissions rows. Incrementing here (instead of on the
     * FORM_ON_SUBMIT event) guarantees symmetry with postRemove: a submission
     * that is persisted and then deleted in the same request - e.g. when a form
     * action throws a ValidationException - nets to zero instead of drifting.
     */
    public function postPersist(LifecycleEventArgs $args): void
    {
        if (!$form = $this->getSubmissionForm($args)) {
            return;
        }

        $this->formIdsOfSavedSubmissions[] = $form->getId();
    }

    public function postRemove(LifecycleEventArgs $args): void
    {
        if (!$form = $this->getSubmissionForm($args)) {
            return;
        }

        $this->formIdsOfDeletedSubmissions[] = $form->getId();
    }

    /**
     * Changes the counts after the flush has committed. Until then, the insert of a submission holds a shared lock on
     * the row of its form, so two submissions of one form that both change the count end in a deadlock.
     */
    public function postFlush(): void
    {
        $formIdsOfSavedSubmissions   = $this->formIdsOfSavedSubmissions;
        $formIdsOfDeletedSubmissions = $this->formIdsOfDeletedSubmissions;
        $this->onClear();

        foreach ($formIdsOfSavedSubmissions as $formId) {
            $this->formRepository->incrementSubmissionCount($formId);
        }

        foreach ($formIdsOfDeletedSubmissions as $formId) {
            $this->formRepository->decrementSubmissionCount($formId);
        }
    }

    /**
     * Forgets the submissions of a flush that failed, because Doctrine clears the entity manager then.
     */
    public function onClear(): void
    {
        $this->formIdsOfSavedSubmissions   = [];
        $this->formIdsOfDeletedSubmissions = [];
    }

    private function getSubmissionForm(LifecycleEventArgs $args): ?Form
    {
        $entity = $args->getObject();

        if (!$entity instanceof Submission) {
            return null;
        }

        return $entity->getForm();
    }
}
