<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\EventListener;

use Mautic\ConfigBundle\Event\ConfigBuilderEvent;
use Mautic\CoreBundle\Form\Type\ConfigPrivacyType;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final class ConfigPrivacySubscriber
{
    #[AsEventListener(
        event: ConfigBuilderEvent::class,
    )]
    public function onConfigGenerate(ConfigBuilderEvent $event): void
    {
        $coreParameters = $event->getParametersFromConfig('MauticCoreBundle');

        $event->addForm(
            [
                'bundle'     => 'CoreBundle',
                'formAlias'  => 'privacyconfig',
                'formType'   => ConfigPrivacyType::class,
                'formTheme'  => '@MauticCore/FormTheme/Config/_config_privacyconfig_widget.html.twig',
                'parameters' => [
                    'gravatar_enabled'               => $coreParameters['gravatar_enabled'] ?? false,
                    'respect_global_privacy_control' => $coreParameters['respect_global_privacy_control'] ?? true,
                    'respect_do_not_track'           => $coreParameters['respect_do_not_track'] ?? true,
                ],
            ]
        );
    }
}
