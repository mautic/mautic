<?php

namespace Mautic\EmailBundle\EventListener;

use Doctrine\ORM\ORMException;
use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\CampaignBuilderEvent;
use Mautic\CampaignBundle\Event\CampaignExecutionEvent;
use Mautic\CampaignBundle\Event\EventPreview;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CampaignBundle\Executioner\Dispatcher\Exception\LogNotProcessedException;
use Mautic\CampaignBundle\Executioner\Dispatcher\Exception\LogPassedAndFailedException;
use Mautic\CampaignBundle\Executioner\Exception\CannotProcessEventException;
use Mautic\CampaignBundle\Executioner\Exception\NoContactsFoundException;
use Mautic\CampaignBundle\Executioner\RealTimeExecutioner;
use Mautic\CampaignBundle\Executioner\Scheduler\Exception\NotSchedulableException;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Event\EmailOpenEvent;
use Mautic\EmailBundle\Event\EmailReplyEvent;
use Mautic\EmailBundle\Exception\EmailCouldNotBeSentException;
use Mautic\EmailBundle\Form\Type\EmailClickDecisionType;
use Mautic\EmailBundle\Form\Type\EmailSendType;
use Mautic\EmailBundle\Form\Type\EmailToUserType;
use Mautic\EmailBundle\Helper\MailHelper;
use Mautic\EmailBundle\Helper\MarketingEmailLock;
use Mautic\EmailBundle\Helper\UrlMatcher;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\EmailBundle\Model\SendEmailToUser;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\PageBundle\Entity\Hit;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class CampaignSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private EmailModel $emailModel,
        private RealTimeExecutioner $realTimeExecutioner,
        private SendEmailToUser $sendEmailToUser,
        private TranslatorInterface $translator,
        private LeadModel $leadModel,
        private StatRepository $statRepository,
        // Optional only for legacy direct callers; the container injects the guard.
        private ?MarketingEmailLock $marketingEmailLock = null, // @phpstan-ignore mautic.noNullableServiceInConstructor
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CampaignEvents::CAMPAIGN_ON_BUILD        => ['onCampaignBuild', 0],
            EventPreview::class                      => ['onEventPreviewRequest', 0],
            EmailEvents::EMAIL_ON_OPEN               => ['onEmailOpen', 0],
            EmailEvents::EMAIL_PRE_SEND              => ['onEmailPreSend', -1024],
            EmailEvents::ON_CAMPAIGN_BATCH_ACTION    => [
                ['onCampaignTriggerActionSendEmailToContact', 0],
                ['onCampaignTriggerActionSendEmailToUser', 1],
            ],
            EmailEvents::ON_CAMPAIGN_TRIGGER_DECISION => ['onCampaignTriggerDecision', 0],
            EmailEvents::EMAIL_ON_REPLY               => ['onEmailReply', 0],
        ];
    }

    public function onEmailPreSend(): void
    {
        $this->marketingEmailLock?->refresh();
    }

    public function onCampaignBuild(CampaignBuilderEvent $event): void
    {
        $event->addDecision(
            'email.open',
            [
                'label'                  => 'mautic.email.campaign.event.open',
                'description'            => 'mautic.email.campaign.event.open_descr',
                'eventName'              => EmailEvents::ON_CAMPAIGN_TRIGGER_DECISION,
                'connectionRestrictions' => [
                    'source' => [
                        'action' => [
                            'email.send',
                        ],
                    ],
                ],
            ]
        );

        $event->addDecision(
            'email.click',
            [
                'label'                  => 'mautic.email.campaign.event.click',
                'description'            => 'mautic.email.campaign.event.click_descr',
                'eventName'              => EmailEvents::ON_CAMPAIGN_TRIGGER_DECISION,
                'formType'               => EmailClickDecisionType::class,
                'connectionRestrictions' => [
                    'source' => [
                        'action' => [
                            'email.send',
                        ],
                    ],
                ],
            ]
        );

        $event->addAction(
            'email.send',
            [
                'label'                => 'mautic.email.campaign.event.send',
                'description'          => 'mautic.email.campaign.event.send_descr',
                'batchEventName'       => EmailEvents::ON_CAMPAIGN_BATCH_ACTION,
                'formType'             => EmailSendType::class,
                'formTypeOptions'      => ['update_select' => 'campaignevent_properties_email', 'with_email_types' => true],
                'formTheme'            => '@MauticEmail/FormTheme/EmailSendList/emailsend_list_row.html.twig',
                'channel'              => 'email',
                'channelIdField'       => 'email',
            ]
        );

        $event->addDecision(
            'email.reply',
            [
                'label'                  => 'mautic.email.campaign.event.reply',
                'description'            => 'mautic.email.campaign.event.reply_descr',
                'eventName'              => EmailEvents::ON_CAMPAIGN_TRIGGER_DECISION,
                'connectionRestrictions' => [
                    'source' => [
                        'action' => [
                            'email.send',
                        ],
                    ],
                ],
            ]
        );

        $event->addAction(
            'email.send.to.user',
            [
                'label'                => 'mautic.email.campaign.event.send.to.user',
                'description'          => 'mautic.email.campaign.event.send.to.user_descr',
                'batchEventName'       => EmailEvents::ON_CAMPAIGN_BATCH_ACTION,
                'formType'             => EmailToUserType::class,
                'formTypeOptions'      => ['update_select' => 'campaignevent_properties_useremail_email'],
                'formTheme'            => '@MauticEmail/FormTheme/EmailSendList/email_to_user_row.html.twig',
                'channel'              => 'email',
                'channelIdField'       => 'email',
            ]
        );
    }

    public function onEventPreviewRequest(EventPreview $eventPreview): void
    {
        if ($eventPreview->isType('email.send')) {
            $eventId           = $eventPreview->event->getId();
            $statsSummaryArray = $this->statRepository->getStatsSummaryForCampaignEvents([$eventId]);
            $emailStats        = $statsSummaryArray[$eventId];
            $eventPreview->addEventStat('sent_count', $emailStats['sent_count']);
            $eventPreview->addEventStat('read_count', $emailStats['read_count']);
            $eventPreview->addEventStat('clicked_count', $emailStats['clicked_count']);
            $eventPreview->addEventStat('open_rate', round($emailStats['open_rate'] * 100, 2).'%');
            $eventPreview->addEventStat('click_through_rate', round($emailStats['click_through_rate'] * 100, 2).'%');
            $eventPreview->addEventStat('click_through_open_rate', round($emailStats['click_through_open_rate'] * 100, 2).'%');
        }
    }

    /**
     * Trigger campaign event for opening of an email.
     *
     * @throws LogNotProcessedException
     * @throws LogPassedAndFailedException
     * @throws CannotProcessEventException
     * @throws NotSchedulableException
     */
    public function onEmailOpen(EmailOpenEvent $event): void
    {
        $email = $event->getEmail();

        if (null !== $email) {
            $this->realTimeExecutioner->execute('email.open', $email, 'email', $email->getId());
        }
    }

    /**
     * Trigger campaign event for reply to an email.
     *
     * @throws CannotProcessEventException
     * @throws LogNotProcessedException
     * @throws LogPassedAndFailedException
     * @throws NotSchedulableException
     */
    public function onEmailReply(EmailReplyEvent $event): void
    {
        $email = $event->getEmail();
        if (null !== $email) {
            $this->realTimeExecutioner->execute('email.reply', $email, 'email', $email->getId());
        }
    }

    public function onCampaignTriggerDecision(CampaignExecutionEvent $event): void
    {
        /** @var Email $eventDetails */
        $eventDetails = $event->getEventDetails();
        $eventParent  = $event->getEvent()['parent'];
        $eventConfig  = $event->getConfig();

        if (null == $eventDetails) {
            $event->setResult(false);

            return;
        }

        // check to see if the parent event is a "send email" event and that it matches the current email opened or clicked
        if (!empty($eventParent) && 'email.send' === $eventParent['type']) {
            // click decision
            if ($event->checkContext('email.click')) {
                /** @var Hit $hit */
                $hit = $eventDetails;
                if (in_array((int) $eventParent['properties']['email'], $eventDetails->getEmail()->getRelatedEntityIds())) {
                    if (!empty($eventConfig['urls']['list'])) {
                        $limitToUrls = (array) $eventConfig['urls']['list'];
                        if (UrlMatcher::hasMatch($limitToUrls, $hit->getUrl())) {
                            $event->setResult(true);

                            return;
                        }
                    } else {
                        $event->setResult(true);

                        return;
                    }
                }
                $event->setResult(false);

                return;
            }
            if ($event->checkContext('email.open')) {
                $event->setResult(in_array((int) $eventParent['properties']['email'], $eventDetails->getRelatedEntityIds()));

                return;
            }
            if ($event->checkContext('email.reply')) {
                $event->setResult(in_array((int) $eventParent['properties']['email'], $eventDetails->getRelatedEntityIds()));

                return;
            }
        }

        $event->setResult(false);
    }

    /**
     * Triggers the action which sends email to contacts.
     *
     * @throws ORMException
     * @throws NoContactsFoundException
     */
    public function onCampaignTriggerActionSendEmailToContact(PendingEvent $event): void
    {
        if (!$event->checkContext('email.send')) {
            return;
        }

        $config  = $event->getEvent()->getProperties();

        if (!isset($config['email'])) {
            $event->passAllWithError($this->translator->trans('mautic.email.campaign.event.failure_missing_email'));

            return;
        }

        $emailId = (int) $config['email'];
        $email   = $this->emailModel->getEntity($emailId);

        if (!$email || !$email->isPublished()) {
            $event->passAllWithError($this->translator->trans('mautic.email.campaign.event.failure_missing_email'));

            return;
        }
        $event->setChannel('email', $emailId);

        $type    = $config['email_type'] ?? MailHelper::EMAIL_TYPE_TRANSACTIONAL;
        $options = [
            'source'         => ['campaign.event', $event->getEvent()->getId()],
            'email_attempts' => $config['attempts'] ?? 3,
            'email_priority' => $config['priority'] ?? 2,
            'email_type'     => $type,
            'return_errors'  => true,
            'dnc_as_error'   => true,
            'customHeaders'  => [
                'X-EMAIL-ID' => $emailId,
            ],
            'ignoreDNC'      => $email->getSendToDnc(),
        ];

        // Determine if this email is Repeatable/Non Repeatable
        $pending         = $event->getPending();
        $contacts        = $event->getContacts();
        $contactIds      = $event->getContactIds();
        $credentialArray = [];
        $emailCategory   = $email->getCategory() ? $email->getCategory()->getId() : null;

        foreach ($contacts as $logId => $contact) {
            $leadCredentials                      = $contact->getProfileFields();
            $leadCredentials['primaryIdentifier'] = $contact->getPrimaryIdentifier();
            // Set owner_id to support the "Owner is mailer" feature
            if ($contact->getOwner()) {
                $leadCredentials['owner_id'] = $contact->getOwner()->getId();
            }

            if (empty($leadCredentials['email'])) {
                // Pass with a note to the UI because no use retrying
                $event->passWithError(
                    $pending->get($logId),
                    $this->translator->trans(
                        'mautic.email.contact_has_no_email',
                        ['%contact%' => $contact->getPrimaryIdentifier()]
                    )
                );
                unset($contactIds[$contact->getId()]);
                continue;
            }

            if (!$options['ignoreDNC']) {
                $categories = $this->leadModel->getUnsubscribedLeadCategoriesIds($contact);
                if ($emailCategory && [] !== $categories && in_array($emailCategory, $categories)) {
                    // Pass with a note to the UI because no use retrying
                    $event->passWithError(
                        $pending->get($logId),
                        $this->translator->trans(
                            'mautic.email.contact_has_unsubscribed_from_category',
                            ['%contact%' => $contact->getPrimaryIdentifier(), '%category%' => $emailCategory]
                        )
                    );
                    unset($contactIds[$contact->getId()]);
                    continue;
                }
            }

            $credentialArray[$logId] = $leadCredentials;
        }

        $sendEmail = function () use (&$credentialArray, $email, $options, $event, $pending): void {
            if (0 === count($credentialArray)) {
                return;
            }

            $errors = $this->emailModel->sendEmail($email, $credentialArray, $options);

            // Fail those that failed to send
            foreach ($errors as $failedContactId => $reason) {
                $log = $event->findLogByContactId($failedContactId);
                unset($credentialArray[$log->getId()]);

                if ($this->translator->trans('mautic.email.dnc') === $reason) {
                    // Do not log DNC as errors because they'll be retried rather just let the UI know
                    $event->passWithError($log, $reason);
                    continue;
                }

                $event->fail($log, $reason);
            }

            // Pass everyone else
            foreach (array_keys($credentialArray) as $logId) {
                $event->pass($pending->get($logId));
            }
        };

        if (MailHelper::EMAIL_TYPE_MARKETING == $type) {
            $marketingEmailIds = [$emailId];
            foreach ($email->getVariantChildren() as $child) {
                $marketingEmailIds[] = (int) $child->getId();
            }

            // Keep protected units short so a large --batch-limit neither
            // monopolizes the shared stripes nor delays lease renewal.
            foreach (array_chunk($credentialArray, 16, true) as $credentialsChunk) {
                $credentialArray = $credentialsChunk;
                $contactIds = [];
                foreach (array_keys($credentialArray) as $logId) {
                    $contactId = $contacts->get($logId)?->getId();
                    if ($contactId) {
                        $contactIds[$contactId] = $contactId;
                    }
                }
                $locks = [];
                try {
                    foreach ($credentialArray as $logId => $credentials) {
                        $contact = $contacts->get($logId);
                        $contactId = $contact?->getId();
                        if (!$contact instanceof Lead || !$contactId) {
                            continue;
                        }

                        $contactLocks = null === $this->marketingEmailLock ? [] : $this->marketingEmailLock->acquire($marketingEmailIds, (int) $contactId);
                        if (null !== $contactLocks) {
                            $locks[$logId] = $contactLocks;
                            continue;
                        }

                        // Another worker may still fail its send: contention must
                        // remain retryable and must not advance successful children.
                        $event->fail(
                            $pending->get($logId),
                            $this->translator->trans('mautic.email.send.inprogress'),
                            new \DateInterval('PT1M')
                        );
                        unset($credentialArray[$logId], $contactIds[$contactId]);
                    }

                    $statRepository = $this->emailModel->getStatRepository();
                    // Determine if this lead has received the email before and if so, don't send it again
                    $stats = $statRepository->getSentCountForContacts($contactIds, $emailId);

                    // Merge stats from variant children
                    foreach ($email->getVariantChildren() as $child) {
                        // Contact IDs are numeric keys and must not be reindexed.
                        $stats += $statRepository->getSentCountForContacts($contactIds, $child->getId());
                    }

                    foreach ($stats as $contactId => $sentCount) {
                        /** @var LeadEventLog $log */
                        $log = $event->findLogByContactId($contactId);
                        // Pass with a note to the UI because no use retrying
                        $event->passWithError(
                            $log,
                            $this->translator->trans('mautic.email.contact_already_received_marketing_email', ['%contact%' => $credentialArray[$log->getId()]['primaryIdentifier']])
                        );
                        unset($credentialArray[$log->getId()]);
                    }

                    $sendEmail();
                } finally {
                    $firstReleaseError = null;
                    foreach ($locks as $contactLocks) {
                        try {
                            $this->marketingEmailLock?->release($contactLocks);
                        } catch (\Throwable $exception) {
                            $firstReleaseError ??= $exception;
                        }
                    }
                    if (null !== $firstReleaseError) {
                        throw $firstReleaseError;
                    }
                }
            }

            return;
        }

        $sendEmail();
    }

    /**
     * @throws ORMException
     */
    public function onCampaignTriggerActionSendEmailToUser(PendingEvent $event): void
    {
        if (!$event->checkContext('email.send.to.user')) {
            return;
        }

        $config   = $event->getEvent()->getProperties();
        $contacts = $event->getContacts();
        $pending  = $event->getPending();

        /**
         * @var int  $logId
         * @var Lead $contact
         */
        foreach ($contacts as $logId => $contact) {
            try {
                $this->sendEmailToUser->sendEmailToUsers($config, $contact);
                $event->pass($pending->get($logId));
            } catch (EmailCouldNotBeSentException $e) {
                $event->fail($pending->get($logId), $e->getMessage());
            }
        }
    }
}
