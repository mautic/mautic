<?php

declare(strict_types=1);

namespace Mautic\FormBundle\EventListener;

use Mautic\FormBundle\Event\FormExportEmailSentEvent;
use Mautic\FormBundle\Event\FormExportPrepareFileEvent;
use Mautic\FormBundle\Event\FormExportSchedulerEvent;
use Mautic\FormBundle\Event\FormExportSendEmailEvent;
use Mautic\FormBundle\Model\FormExportSchedulerModel;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class FormScheduledExportSubscriber
{
    public function __construct(
        private FormExportSchedulerModel $formExportSchedulerModel,
    ) {
    }

    #[AsEventListener(event: FormExportPrepareFileEvent::class)]
    public function onFormExportPrepareFile(FormExportSchedulerEvent $event): void
    {
        $event->setFilePath($this->formExportSchedulerModel->processAndGetExportFilePath($event->getFormExportScheduler()));
    }

    #[AsEventListener(event: FormExportSendEmailEvent::class)]
    public function onFormExportSendEmail(FormExportSchedulerEvent $event): void
    {
        $this->formExportSchedulerModel->sendEmail($event->getFormExportScheduler(), $event->getFilePath());
    }

    #[AsEventListener(event: FormExportEmailSentEvent::class)]
    public function onFormExportEmailSent(FormExportSchedulerEvent $event): void
    {
        $this->formExportSchedulerModel->deleteEntity($event->getFormExportScheduler());
    }
}
