<?php

namespace Mautic\PluginBundle\EventListener;

use Mautic\IntegrationsBundle\Exception\IntegrationNotFoundException;
use Mautic\IntegrationsBundle\Exception\PushContactException;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use Mautic\IntegrationsBundle\Integration\Interfaces\PushContactInterface;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use Mautic\PluginBundle\Integration\AbstractIntegration;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Static methods must be used due to the Point triggers not being converted to Events yet
 * Once that happens, this can be converted to a standard method classes.
 */
trait PushToIntegrationTrait
{
    protected IntegrationHelper $integrationHelper;

    /**
     * Used by methodCalls to event subscribers.
     */
    #[Required]
    public function autowirePushToIntegrationTrait(
        IntegrationHelper $integrationHelper,
    ): void {
        $this->integrationHelper = $integrationHelper;
    }

    protected IntegrationsHelper $integrationsHelper;

    /**
     * Used by methodCalls to event subscribers.
     */
    #[Required]
    public function autowirePushContactIntegrations(
        IntegrationsHelper $integrationsHelper,
    ): void {
        $this->integrationsHelper = $integrationsHelper;
    }

    protected function pushToIntegration(array $config, Lead $lead, array &$errors = []): bool
    {
        return $this->pushIt($config, $lead, $errors);
    }

    /**
     * Used because the the Point trigger actions have not be converted to Events yet and thus must leverage a callback.
     *
     * @param array<string, mixed> $config
     */
    protected function pushIt(array $config, ?Lead $lead, array &$errors): bool
    {
        $integration             = (!empty($config['integration'])) ? $config['integration'] : null;
        $integrationCampaign     = (!empty($config['config']['campaigns'])) ? $config['config']['campaigns'] : null;
        $integrationMemberStatus = (!empty($config['campaign_member_status']['campaign_member_status']))
            ? $config['campaign_member_status']['campaign_member_status'] : null;
        $services = $this->integrationHelper->getIntegrationObjects($integration);
        $success  = true;

        foreach ($services as $service) {
            if ($service instanceof PushContactInterface) {
                if (!$this->pushContact($service, $lead, $config['config'] ?? [], $errors)) {
                    $success = false;
                }

                continue;
            }

            /** @var AbstractIntegration $service */
            $settings = $service->getIntegrationSettings();
            if (!$settings->isPublished()) {
                continue;
            }

            $personIds = null;
            if (method_exists($service, 'pushLead')) {
                if (!$personIds = $service->resetLastIntegrationError()->pushLead($lead, $config)) {
                    $success = false;
                    if ($error = $service->getLastIntegrationError()) {
                        $errors[] = $error;
                    }
                }
            }

            if ($success && $integrationCampaign && method_exists($service, 'pushLeadToCampaign')) {
                if (!$service->resetLastIntegrationError()->pushLeadToCampaign($lead, $integrationCampaign, $integrationMemberStatus)) {
                    $success = false;
                    if ($error = $service->getLastIntegrationError()) {
                        $errors[] = $error;
                    }
                }
            }
        }

        return $success;
    }

    /**
     * @param array<string, mixed> $config
     * @param string[]             $errors
     */
    private function pushContact(PushContactInterface $service, Lead $lead, array $config, array &$errors): bool
    {
        try {
            // Loads the integration's configuration with its API keys decrypted
            $integration = $this->integrationsHelper->getIntegration($service->getName());
        } catch (IntegrationNotFoundException) {
            return true;
        }

        if (!$integration instanceof PushContactInterface || !$integration->getIntegrationConfiguration()->isPublished()) {
            return true;
        }

        try {
            $integration->pushContact($lead, $config);
        } catch (PushContactException $pushContactException) {
            $errors[] = $pushContactException->getMessage();

            return false;
        }

        return true;
    }
}
