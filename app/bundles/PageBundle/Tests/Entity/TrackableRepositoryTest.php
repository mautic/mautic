<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Entity;

use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\PageBundle\Entity\Trackable;
use Mautic\PageBundle\Entity\TrackableRepository;
use PHPUnit\Framework\TestCase;

final class TrackableRepositoryTest extends TestCase
{
    public function testCreationLockIsTakenOnThePrimaryDatabase(): void
    {
        $isConnectedToPrimary = false;

        $connection = $this->createMock(PrimaryReadReplicaConnection::class);
        $connection->expects($this->once())
            ->method('ensureConnectedToPrimary')
            ->willReturnCallback(function () use (&$isConnectedToPrimary): bool {
                $isConnectedToPrimary = true;

                return true;
            });
        $connection->expects($this->once())
            ->method('fetchOne')
            ->willReturnCallback(function () use (&$isConnectedToPrimary): string {
                return $isConnectedToPrimary ? '1' : '0';
            });

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(Trackable::class));

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        $this->assertTrue((new TrackableRepository($registry))->lockCreation('email', 1));
    }
}
