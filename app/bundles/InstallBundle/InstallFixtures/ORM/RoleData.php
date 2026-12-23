<?php

declare(strict_types=1);

namespace Mautic\InstallBundle\InstallFixtures\ORM;

use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\OrderedFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Mautic\UserBundle\Entity\Role;
use Symfony\Contracts\Translation\TranslatorInterface;

final class RoleData extends Fixture implements OrderedFixtureInterface, FixtureGroupInterface
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array{string, string}
     */
    public static function getGroups(): array
    {
        return ['group_install', 'group_mautic_install_data'];
    }

    public function load(ObjectManager $manager): void
    {
        if ($this->hasReference('admin-role', Role::class)) {
            return;
        }

        $role = new Role();
        $role->setName($this->translator->trans('mautic.user.role.admin.name', [], 'fixtures'));
        $role->setDescription($this->translator->trans('mautic.user.role.admin.description', [], 'fixtures'));
        $role->setIsAdmin(true);
        $manager->persist($role);
        $manager->flush();

        $this->addReference('admin-role', $role);
    }

    public function getOrder(): int
    {
        return 1;
    }
}
