<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\EventListener;

use Mautic\ConfigBundle\Event\ConfigBuilderEvent;
use Mautic\ConfigBundle\Event\ConfigEvent;
use Mautic\ConfigBundle\Event\ConfigPreSaveEvent;
use Mautic\ConfigBundle\Mapper\Helper\RestrictionHelper;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Form\Type\ConfigType;
use Mautic\EmailBundle\Helper\LocalizedConfigTextHelper;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class ConfigSubscriber
{
    public function __construct(
        private CoreParametersHelper $coreParametersHelper,
    ) {
    }

    #[AsEventListener(
        event: ConfigBuilderEvent::class,
    )]
    public function onConfigGenerate(ConfigBuilderEvent $event): void
    {
        $event->addForm([
            'bundle'     => 'EmailBundle',
            'formType'   => ConfigType::class,
            'formAlias'  => 'emailconfig',
            'formTheme'  => '@MauticEmail/FormTheme/Config/_config_emailconfig_widget.html.twig',
            'parameters' => $event->getParametersFromConfig('MauticEmailBundle'),
        ]);
    }

    #[AsEventListener(
        event: ConfigPreSaveEvent::class,
    )]
    public function onConfigBeforeSave(ConfigEvent $event): void
    {
        $data = $event->getConfig('emailconfig');

        // Get the original form data so that passwords aren't lost
        $monitoredEmail = $event->getOriginalNormData()['emailconfig']['parameters']['monitored_email'] ?? [];
        if (isset($data['monitored_email'])) {
            foreach ($data['monitored_email'] as $key => $monitor) {
                if (empty($monitor['password']) && !empty($monitoredEmail[$key]['password'])) {
                    $data['monitored_email'][$key]['password'] = $monitoredEmail[$key]['password'];
                }

                if ('general' != $key) {
                    if (empty($monitor['host']) || empty($monitor['address']) || empty($monitor['folder'])) {
                        // Reset to defaults
                        $data['monitored_email'][$key]['override_settings'] = 0;
                        $data['monitored_email'][$key]['address']           = null;
                        $data['monitored_email'][$key]['host']              = null;
                        $data['monitored_email'][$key]['user']              = null;
                        $data['monitored_email'][$key]['password']          = null;
                        $data['monitored_email'][$key]['encryption']        = '/ssl';
                        $data['monitored_email'][$key]['port']              = '993';
                    }
                }
            }
        }

        $submittedLocale = $event->getConfig('coreconfig')['locale'] ?? null;
        $locale          = is_string($submittedLocale) && '' !== $submittedLocale ? $submittedLocale : (string) $this->coreParametersHelper->get('locale');

        $restricted = RestrictionHelper::prepareRestrictions((array) $this->coreParametersHelper->get('mautic.security.restrictedConfigFields'));
        foreach (LocalizedConfigTextHelper::KEYS as $key) {
            $localizedKey = $key.LocalizedConfigTextHelper::SUFFIX;
            if (isset($restricted[$key]) || (isset($restricted[$localizedKey]) && !is_array($restricted[$localizedKey]))) {
                unset($data[$key], $data[$localizedKey]);
            } elseif (array_key_exists($localizedKey, $data) && null !== ($baseText = LocalizedConfigTextHelper::baseText($data[$localizedKey], $locale))) {
                $data[$key] = $baseText;
            }
        }

        $event->setConfig($data, 'emailconfig');
    }
}
