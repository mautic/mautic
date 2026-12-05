<?php

declare(strict_types=1);

namespace Mautic\FormBundle\EventListener;

use Mautic\CoreBundle\Model\NotificationModel;
use Mautic\FormBundle\Event\FormExportEmailSentEvent;
use Mautic\FormBundle\Event\FormExportScheduledEvent;
use Mautic\FormBundle\Event\FormExportSchedulerEvent;
use Mautic\FormBundle\Notification\FormExportAdminNotification;
use Mautic\UserBundle\Entity\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class FormExportSchedulerNotificationSubscriber
{
    public function __construct(
        private NotificationModel $notificationModel,
        private TranslatorInterface $translator,
        private FormExportAdminNotification $formExportAdminNotification,
    ) {
    }

    #[AsEventListener(event: FormExportScheduledEvent::class)]
    public function onFormExportScheduled(FormExportSchedulerEvent $event): void
    {
        /** @var User $user */
        $user = $event->getFormExportScheduler()->getUser();

        $this->notificationModel->addNotification(
            $this->translator->trans('mautic.form.export.being.prepared', ['%user_email%' => $user->getEmail()]),
            'info',
            false,
            'mautic.form.export.being.prepared.header',
            null,
            null,
            $user
        );

        $this->formExportAdminNotification->notifyRequested($event->getFormExportScheduler());
    }

    #[AsEventListener(event: FormExportEmailSentEvent::class)]
    public function onFormExportEmailSent(FormExportSchedulerEvent $event): void
    {
        $this->formExportAdminNotification->notifyCompleted($event->getFormExportScheduler());
    }
}
