<?php

declare(strict_types=1);

namespace Mautic\FormBundle\EventListener;

use Doctrine\DBAL\Exception as DBALException;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\Submission;
use Mautic\FormBundle\Entity\SubmissionTotalRepository;
use Mautic\FormBundle\Event\SubmissionEvent;
use Mautic\FormBundle\FormEvents;
use Mautic\PageBundle\Helper\AggregateAnalyticsHelper;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Keeps the submission totals that the form's stats are built from. A submission counts once it has gone through,
 * unless aggregate analytics are off or it was sent from the form's preview in Mautic.
 */
final readonly class SubmissionTotalSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private SubmissionTotalRepository $submissionTotalRepository,
        private AggregateAnalyticsHelper $aggregateAnalyticsHelper,
        private RouterInterface $router,
        private LoggerInterface $mauticLogger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            FormEvents::FORM_ON_SUBMIT => ['onFormSubmit', 0],
        ];
    }

    public function onFormSubmit(SubmissionEvent $event): void
    {
        if (!$this->aggregateAnalyticsHelper->isEnabled()) {
            return;
        }

        $submission = $event->getSubmission();
        $form       = $submission->getForm();

        if ($this->isSentFromThePreviewInMautic($submission, $form)) {
            return;
        }

        try {
            $this->submissionTotalRepository->increment($form->getId(), $submission->getDateSubmitted());
        } catch (DBALException $exception) {
            $this->mauticLogger->warning('Failed to record submission total for form {formId}.', [
                'formId'    => $form->getId(),
                'exception' => $exception,
            ]);
        }
    }

    /**
     * The Preview button in Mautic opens the form on its own page under /s/, so a submission from there is a test,
     * not a result. The public /form/{id} page is what the iframe embed code loads, so submissions from it count.
     */
    private function isSentFromThePreviewInMautic(Submission $submission, Form $form): bool
    {
        $refererPath = parse_url((string) $submission->getReferer(), PHP_URL_PATH);

        if (!is_string($refererPath)) {
            return false;
        }

        $previewPath = $this->router->generate('mautic_form_action', ['objectAction' => 'preview', 'objectId' => $form->getId()]);

        return rtrim($refererPath, '/') === rtrim($previewPath, '/');
    }
}
