<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Controller;

use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\TrackingPreference;
use Mautic\LeadBundle\Form\Type\ContactFrequencyType;
use Mautic\LeadBundle\Helper\ContactTrackingPreferenceHelper;
use Mautic\LeadBundle\Model\LeadModel;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\Attribute\Required;

trait FrequencyRuleTrait
{
    /**
     * @var array<LeadList>
     */
    protected array $leadLists = [];

    /**
     * @var mixed[]|null
     */
    protected ?array $dncChannels = null;

    protected bool $isPublicView = false;

    private \Mautic\LeadBundle\Model\DoNotContact $doNotContactModel;

    private RequestStack $requestStack;

    private LeadModel $frequencyRuleLeadModel;

    private EmailModel $frequencyRuleEmailModel;

    private ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper;

    #[Required]
    public function autowireFrequencyRuleTrait(
        \Mautic\LeadBundle\Model\DoNotContact $doNotContactModel,
        RequestStack $requestStack,
        LeadModel $frequencyRuleLeadModel,
        EmailModel $frequencyRuleEmailModel,
        ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper,
    ): void {
        $this->doNotContactModel = $doNotContactModel;
        $this->requestStack = $requestStack;
        $this->frequencyRuleLeadModel = $frequencyRuleLeadModel;
        $this->frequencyRuleEmailModel = $frequencyRuleEmailModel;
        $this->contactTrackingPreferenceHelper = $contactTrackingPreferenceHelper;
    }

    /**
     * @return true|FormInterface
     */
    protected function getFrequencyRuleForm(Lead $lead, array &$viewParameters = [], &$data = null, bool $isPublic = false, $action = null, bool $isPreferenceCenter = false)
    {

        $leadChannels = $this->frequencyRuleLeadModel->getContactChannels($lead);
        $allChannels  = $this->frequencyRuleLeadModel->getPreferenceChannels();
        $leadLists    = $this->frequencyRuleLeadModel->getLists($lead, true, true, $isPublic, $isPreferenceCenter);

        $viewParameters = array_merge(
            $viewParameters,
            [
                'leadsLists'   => $leadLists,
                'channels'     => $allChannels,
                'leadChannels' => $leadChannels,
            ]
        );

        // find the email
        $currentChannelId = null;
        if (!empty($viewParameters['idHash'])) {
            if ($stat = $this->frequencyRuleEmailModel->getEmailStatus($viewParameters['idHash'])) {
                if ($email = $stat->getEmail()) {
                    $currentChannelId = $email->getId();
                }
            }
        }

        if (null == $data) {
            $data = $this->getFrequencyRuleFormData($lead, $allChannels, $leadChannels, $isPublic, null, $isPreferenceCenter);
        }
        /** @var FormInterface $form */
        $form = $this->formFactory->create(
            ContactFrequencyType::class,
            $data,
            [
                'action'                   => $action,
                'channels'                 => $allChannels,
                'public_view'              => $isPublic,
                'preference_center_only'   => $isPreferenceCenter,
                'allow_extra_fields'       => true,
            ]
        );

        $request = $this->requestStack->getCurrentRequest();
        \assert(null !== $request);
        $method = $request->getMethod();
        if ('GET' !== $method) {
            if (!$this->isFormCancelled($form)) {
                if ($this->isFormValid($form)) {
                    $this->persistFrequencyRuleFormData($lead, $form->getData(), $allChannels, $leadChannels, $currentChannelId);

                    return true;
                }
            }
        }

        return $form;
    }

    protected function getFrequencyRuleFormData(Lead $lead, ?array $allChannels = null, $leadChannels = null, bool $isPublic = false, $frequencyRules = null, bool $isPreferenceCenter = false): array
    {
        $data = [];

        $allChannels ??= $this->frequencyRuleLeadModel->getPreferenceChannels();

        $leadChannels ??= $this->frequencyRuleLeadModel->getContactChannels($lead);

        $frequencyRules ??= $this->frequencyRuleLeadModel->getFrequencyRules($lead);

        foreach ($allChannels as $channel) {
            if (isset($frequencyRules[$channel])) {
                $frequencyRule                                       = $frequencyRules[$channel];
                $data['lead_channels']['frequency_number_'.$channel] = $frequencyRule['frequency_number'];
                $data['lead_channels']['frequency_time_'.$channel]   = $frequencyRule['frequency_time'];
                if ($frequencyRule['pause_from_date']) {
                    $data['lead_channels']['contact_pause_start_date_'.$channel] = new \DateTime($frequencyRule['pause_from_date']);
                }

                if ($frequencyRule['pause_to_date']) {
                    $data['lead_channels']['contact_pause_end_date_'.$channel] = new \DateTime($frequencyRule['pause_to_date']);
                }

                if (!empty($frequencyRule['preferred_channel'])) {
                    $data['lead_channels']['preferred_channel'] = $channel;
                }
            }
        }

        $data['global_categories'] = $frequencyRules['global_categories'] ?? $this->frequencyRuleLeadModel->getSubscribedAndNewCategoryIds(
            $lead,
            ['global', 'email']
        );

        $this->leadLists    = $this->frequencyRuleLeadModel->getLists($lead, false, false, $isPublic, $isPreferenceCenter);
        $data['lead_lists'] = [];

        foreach ($this->leadLists as $leadList) {
            $data['lead_lists'][] = $leadList->getId();
        }

        $data['lead_channels']['subscribed_channels'] = $leadChannels;
        $this->isPublicView                           = $isPublic;

        if ($isPublic) {
            $data['allow_activity_tracking'] = (int) $this->contactTrackingPreferenceHelper->allowsActivityTracking($lead);
        }

        return $data;
    }

    /**
     * @param int                  $currentChannelId
     * @param array<string, mixed> $formData
     */
    protected function persistFrequencyRuleFormData(Lead $lead, array $formData, array $allChannels, array $leadChannels, $currentChannelId = null): void
    {

        $request = $this->requestStack->getCurrentRequest();
        \assert(null !== $request);
        // iF subscribed_channels are enabled in form, then touch DNC
        if (isset($request->request->all()['lead_contact_frequency_rules']['lead_channels'])) {
            foreach ($formData['lead_channels']['subscribed_channels'] as $contactChannel) {
                if (!isset($leadChannels[$contactChannel])) {
                    $contactable = $this->doNotContactModel->isContactable($lead, $contactChannel);
                    if (DoNotContact::UNSUBSCRIBED == $contactable || DoNotContact::MANUAL == $contactable) {
                        $this->doNotContactModel->removeDncForContact($lead->getId(), $contactChannel);
                    }
                }
            }
            $dncChannels = array_diff($allChannels, $formData['lead_channels']['subscribed_channels']);
            foreach ($dncChannels as $channel) {
                if ($currentChannelId) {
                    $channel = [$channel => $currentChannelId];
                }
                $this->doNotContactModel->addDncForContact($lead->getId(), $channel, ($this->isPublicView) ? DoNotContact::UNSUBSCRIBED : DoNotContact::MANUAL, 'user');
            }
        }
        $this->frequencyRuleLeadModel->setFrequencyRules($lead, $formData, $this->leadLists);

        // A page that doesn't show the choice doesn't submit it, so the contact's choice stays as it is
        if ($this->isPublicView && isset($formData['allow_activity_tracking'])) {
            $allowed = (bool) $formData['allow_activity_tracking'];
            if ($allowed !== $this->contactTrackingPreferenceHelper->allowsActivityTracking($lead)) {
                $this->contactTrackingPreferenceHelper->setActivityTracking($lead, $allowed, TrackingPreference::SOURCE_PREFERENCE_CENTRE);
            }
        }
    }
}
