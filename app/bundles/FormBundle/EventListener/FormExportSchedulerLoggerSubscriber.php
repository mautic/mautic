<?php

declare(strict_types=1);

namespace Mautic\FormBundle\EventListener;

use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\FormBundle\Event\FormExportEmailSentEvent;
use Mautic\FormBundle\Event\FormExportScheduledEvent;
use Mautic\FormBundle\Event\FormExportSchedulerEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class FormExportSchedulerLoggerSubscriber
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(event: FormExportScheduledEvent::class)]
    public function onFormExportScheduled(FormExportSchedulerEvent $event): void
    {
        $this->logger->info('Form results export scheduled', $this->getContext($event));
    }

    #[AsEventListener(event: FormExportEmailSentEvent::class)]
    public function onFormExportEmailSent(FormExportSchedulerEvent $event): void
    {
        $this->logger->info('Form results export processed and emailed', $this->getContext($event) + ['file' => basename($event->getFilePath())]);
    }

    /**
     * @return array<string, int|string|null>
     */
    private function getContext(FormExportSchedulerEvent $event): array
    {
        $formExportScheduler = $event->getFormExportScheduler();

        return [
            'schedulerId'      => $formExportScheduler->getId(),
            'formId'           => $formExportScheduler->getForm()?->getId(),
            'userId'           => $formExportScheduler->getUser()?->getId(),
            'scheduledAtUtc'   => $formExportScheduler->getScheduledDateTime()
                ?->setTimezone(new \DateTimeZone('UTC'))
                ->format(DateTimeHelper::FORMAT_DB),
        ];
    }
}
