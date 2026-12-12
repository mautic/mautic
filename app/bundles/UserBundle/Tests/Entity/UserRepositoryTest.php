<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Entity;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UserRepositoryTest extends TestCase
{
    private function getRepository(): UserRepository
    {
        $classMetadata       = $this->createStub(ClassMetadata::class);
        $classMetadata->name = User::class;

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn($classMetadata);

        $managerRegistry = $this->createStub(ManagerRegistry::class);
        $managerRegistry->method('getManagerForClass')->willReturn($entityManager);

        $repository = new UserRepository($managerRegistry);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(fn (string $id): string => match ($id) {
            'mautic.user.user.searchcommand.neverloggedin' => 'is:never_logged_in',
            default                                       => $id,
        });
        $repository->autowireCommonRepository($translator);

        return $repository;
    }

    public function testSearchCommandsContainNeverLoggedInFilter(): void
    {
        $this->assertContains('mautic.user.user.searchcommand.neverloggedin', $this->getRepository()->getSearchCommands());
    }
}
