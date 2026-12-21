<?php

namespace Mautic\SmsBundle\EventListener;

use Mautic\CampaignBundle\Event\CampaignBuilderEvent;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\SmsBundle\Entity\Sms;
use Mautic\SmsBundle\Form\Type\SmsSendType;
use Mautic\SmsBundle\Model\SmsModel;
use Mautic\SmsBundle\Sms\TransportChain;
use Mautic\SmsBundle\SmsEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class CampaignSendSubscriber
{
    public function __construct(
        private SmsModel $smsModel,
        private TransportChain $transportChain,
        private TranslatorInterface $translator,
    ) {
    }

    #[AsEventListener(
        event: CampaignBuilderEvent::class,
    )]
    public function onCampaignBuild(CampaignBuilderEvent $event): void
    {
        if (count($this->transportChain->getEnabledTransports()) > 0) {
            $event->addAction(
                'sms.send_text_sms',
                [
                    'label'            => 'mautic.campaign.sms.send_text_sms',
                    'description'      => 'mautic.campaign.sms.send_text_sms.tooltip',
                    'batchEventName'   => SmsEvents::ON_CAMPAIGN_TRIGGER_BATCH_ACTION,
                    'formType'         => SmsSendType::class,
                    'formTypeOptions'  => ['update_select' => 'campaignevent_properties_sms'],
                    'formTheme'        => '@MauticSms/FormTheme/SmsSendList/smssend_list_row.html.twig',
                    'channel'          => 'sms',
                    'channelIdField'   => 'sms',
                ]
            );
        }
    }

    #[AsEventListener(
        event: SmsEvents::ON_CAMPAIGN_TRIGGER_BATCH_ACTION,
    )]
    public function onCampaignTriggerBatchAction(PendingEvent $event): void
    {
        $smsId = (int) $event->getEvent()->getProperties()['sms'];
        $sms   = $smsId ? $this->smsModel->getEntity($smsId) : null;

        if (!$sms instanceof Sms) {
            $event->passAllWithError($this->translator->trans('mautic.sms.campaign.failed.missing_entity'));

            return;
        }

        if (!$sms->isPublished()) {
            $event->passAllWithError($this->translator->trans('mautic.sms.campaign.failed.unpublished'));

            return;
        }

        $event->setChannel('sms', $sms->getId());
        $this->sendSmsInBatches($sms, $event);
    }

    private function sendSmsInBatches(Sms $sms, PendingEvent $event): void
    {
        $contacts = $event->getContacts()->toArray();
        $result   = $this->smsModel->sendSMS($sms, $contacts, ['channel' => ['campaign.event', $event->getEvent()->getId()]]);
        $this->processResponse($event, $result);
    }

    /**
     * @param array<int, mixed> $result
     */
    private function processResponse(PendingEvent $event, array $result): void
    {
        foreach ($event->getPending() as $log) {
            $contactResult = $result[$log->getLead()->getId()] ?? null;
            if (null === $contactResult) {
                continue;
            }

            $log->appendToMetadata($result);

            // Only results from the transport have a type, the others are skipped contacts, e.g. not contactable or queued
            if (false === $contactResult['sent'] && isset($contactResult['type'])) {
                $event->fail($log, $this->translator->trans($contactResult['status']));

                continue;
            }

            $event->pass($log);
        }

        $event->failRemainingPending($this->translator->trans('mautic.sms.campaign.failed.missing_entity'));
    }
}
