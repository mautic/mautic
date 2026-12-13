<?php

declare(strict_types=1);

namespace Mautic\InstallBundle\Configurator\Step;

use Mautic\CoreBundle\Configurator\Step\StepInterface;
use Mautic\InstallBundle\Configurator\Form\UserStepType;

final class UserStep implements StepInterface
{
    /**
     * User's first name.
     */
    public ?string $firstname = null;

    /**
     * User's last name.
     */
    public ?string $lastname = null;

    /**
     * User's e-mail address.
     */
    public ?string $email = null;

    /**
     * User's username.
     */
    public ?string $username = null;

    /**
     * User's password.
     */
    public ?string $password = null;

    public function getFormType(): string
    {
        return UserStepType::class;
    }

    public function checkRequirements(): array
    {
        return [];
    }

    public function checkOptionalSettings(): array
    {
        return [];
    }

    public function getTemplate(): string
    {
        return '@MauticInstall/Install/user.html.twig';
    }

    public function update(StepInterface $data): array
    {
        return [];
    }
}
