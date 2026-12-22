<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Mautic\CoreBundle\Entity\AuditLogRepository;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Exception\EmailArchiveException;
use Mautic\EmailBundle\Model\EmailArchiveConfirmation;
use Mautic\EmailBundle\Model\EmailArchiveService;
use Mautic\LeadBundle\Tests\Functional\ApiPlatform\OwnershipScopedApiAuthorizationTestBase;
use Mautic\UserBundle\Entity\PermissionRepository;
use Mautic\UserBundle\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class EmailArchiveServiceFunctionalTest extends OwnershipScopedApiAuthorizationTestBase
{
    public function testPublishedEmailArchivesAndRestoresWithoutPublicationPermission(): void
    {
        $user = $this->createUserWithPermissions('archiver', 'archiver@example.test', 'Maut1cR0cks!', [
            'email:archive' => ['own'],
        ]);
        $email = $this->createEmail($user->getId(), true);
        $this->assumeUser($user);

        $service = $this->getService(EmailArchiveService::class);
        $this->assertSame(EmailArchiveConfirmation::UNPUBLISH, $service->requiredArchiveConfirmation($email->getId()));
        $this->assertTrue($service->archive($email->getId(), EmailArchiveConfirmation::UNPUBLISH));
        $this->em->refresh($email);
        $archivedAt = $email->getArchivedAt();
        $this->assertInstanceOf(\DateTimeImmutable::class, $archivedAt);
        $this->assertFalse($email->getIsPublished());

        $this->assertFalse($service->archive($email->getId(), EmailArchiveConfirmation::UNPUBLISH));
        $this->em->refresh($email);
        $this->assertEquals($archivedAt, $email->getArchivedAt());

        $this->assertTrue($service->restore($email->getId()));
        $this->em->refresh($email);
        $this->assertNull($email->getArchivedAt());
        $this->assertFalse($email->getIsPublished());
        $this->assertFalse($service->restore($email->getId()));

        $this->assertSame(['archive', 'restore'], array_column($this->auditLogs($email->getId()), 'action'));

        $email->setIsPublished(true);
        $this->em->persist($email);
        $this->em->flush();
        $this->em->refresh($email);
        $this->assertTrue($email->getIsPublished());
    }

    public function testUnpublishedEmailArchivesAndRestores(): void
    {
        $email = $this->createEmail($this->getAdminId(), false);
        $service = $this->getService(EmailArchiveService::class);

        $this->assertSame(EmailArchiveConfirmation::STANDARD, $service->requiredArchiveConfirmation($email->getId()));
        $this->em->refresh($email);
        $this->assertFalse($email->getIsPublished());
        $this->assertNull($email->getArchivedAt());
        $this->assertSame([], $this->auditLogs($email->getId()));
        $this->assertTrue($service->archive($email->getId(), EmailArchiveConfirmation::STANDARD));
        $this->em->refresh($email);
        $this->assertTrue($email->isArchived());
        $this->assertFalse($email->getIsPublished());

        $this->assertTrue($service->restore($email->getId()));
        $this->em->refresh($email);
        $this->assertFalse($email->isArchived());
        $this->assertFalse($email->getIsPublished());
    }

    public function testConfirmationPreparationDoesNotChangeEmailOrAudit(): void
    {
        $email = $this->createEmail($this->getAdminId(), true);
        $service = $this->getService(EmailArchiveService::class);

        $this->assertSame(EmailArchiveConfirmation::UNPUBLISH, $service->requiredArchiveConfirmation($email->getId()));
        $this->em->refresh($email);
        $this->assertTrue($email->getIsPublished());
        $this->assertNull($email->getArchivedAt());
        $this->assertSame([], $this->auditLogs($email->getId()));
    }

    public function testPublishedEmailRequiresUnpublicationAcknowledgement(): void
    {
        $email = $this->createEmail($this->getAdminId(), true);

        try {
            $this->getService(EmailArchiveService::class)->archive($email->getId(), EmailArchiveConfirmation::STANDARD);
            $this->fail('A standard confirmation cannot unpublish a published email.');
        } catch (EmailArchiveException) {
            $email = $this->em->find(Email::class, $email->getId());
            $this->assertTrue($email->getIsPublished());
            $this->assertNull($email->getArchivedAt());
            $this->assertSame([], $this->auditLogs($email->getId()));
        }
    }

    public function testStaleStandardConfirmationRequiresRenewedAcknowledgement(): void
    {
        $email = $this->createEmail($this->getAdminId(), false);
        $service = $this->getService(EmailArchiveService::class);
        $confirmation = $service->requiredArchiveConfirmation($email->getId());
        $this->assertSame(EmailArchiveConfirmation::STANDARD, $confirmation);

        $email->setIsPublished(true);
        $this->em->persist($email);
        $this->em->flush();

        try {
            $service->archive($email->getId(), $confirmation);
            $this->fail('A stale standard confirmation must not unpublish the email.');
        } catch (EmailArchiveException) {
            $email = $this->em->find(Email::class, $email->getId());
            $this->assertTrue($email->getIsPublished());
            $this->assertNull($email->getArchivedAt());
            $this->assertSame([], $this->auditLogs($email->getId()));
        }
    }

    public function testOwnPermissionDoesNotAuthorizeOtherEmail(): void
    {
        $user = $this->createUserWithPermissions('ownonly', 'ownonly@example.test', 'Maut1cR0cks!', [
            'email:archive' => ['own'],
        ]);
        $email = $this->createEmail($this->getAdminId(), true);
        $this->assumeUser($user);

        $this->expectException(EmailArchiveException::class);
        $this->getService(EmailArchiveService::class)->archive($email->getId(), EmailArchiveConfirmation::UNPUBLISH);
    }

    public function testOtherPermissionAuthorizesOtherEmail(): void
    {
        $user = $this->createUserWithPermissions('otheronly', 'otheronly@example.test', 'Maut1cR0cks!', [
            'email:archive' => ['other'],
        ]);
        $email = $this->createEmail($this->getAdminId(), true);
        $this->assumeUser($user);

        $this->assertTrue($this->getService(EmailArchiveService::class)->archive($email->getId(), EmailArchiveConfirmation::UNPUBLISH));
        $this->em->refresh($email);
        $this->assertTrue($email->isArchived());
        $this->assertTrue($this->getService(EmailArchiveService::class)->restore($email->getId()));
        $this->em->refresh($email);
        $this->assertFalse($email->getIsPublished());
    }

    public function testExistingEmailFullPermissionDoesNotAuthorizeArchive(): void
    {
        $user = $this->createUserWithPermissions('emailfull', 'emailfull@example.test', 'Maut1cR0cks!', [
            'email:emails' => ['full'],
        ]);
        $email = $this->createEmail($user->getId(), true);
        $this->assumeUser($user);

        $this->expectException(EmailArchiveException::class);
        $this->getService(EmailArchiveService::class)->archive($email->getId(), EmailArchiveConfirmation::UNPUBLISH);
    }

    public function testEmailEditPermissionDoesNotAuthorizeRestore(): void
    {
        $email = $this->createEmail($this->getAdminId(), false);
        $email->setArchivedAt(new \DateTimeImmutable());
        $this->em->persist($email);
        $this->em->flush();
        $user = $this->createUserWithPermissions('editoronly', 'editoronly@example.test', 'Maut1cR0cks!', [
            'email:emails' => ['editother'],
        ]);
        $this->assumeUser($user);

        $this->expectException(EmailArchiveException::class);
        $this->getService(EmailArchiveService::class)->restore($email->getId());
    }

    public function testRelationshipRejectsArchiveWithoutChangingRows(): void
    {
        $parent = $this->createEmail($this->getAdminId(), true);
        $child = $this->createEmail($this->getAdminId(), true);
        $child->setTranslationParent($parent);
        $this->em->persist($child);
        $this->em->flush();

        try {
            $this->getService(EmailArchiveService::class)->archive($parent->getId(), EmailArchiveConfirmation::UNPUBLISH);
            $this->fail('Expected a relationship failure.');
        } catch (EmailArchiveException) {
            $this->em->clear();
            $this->em->flush();
            $parent = $this->em->find(Email::class, $parent->getId());
            $child = $this->em->find(Email::class, $child->getId());
            $this->assertTrue($parent->getIsPublished());
            $this->assertTrue($child->getIsPublished());
            $this->assertFalse($parent->isArchived());
            $this->assertFalse($child->isArchived());
            $this->assertSame([], $this->auditLogs($parent->getId()));
        }

        $this->expectException(EmailArchiveException::class);
        $this->getService(EmailArchiveService::class)->archive($child->getId(), EmailArchiveConfirmation::UNPUBLISH);
    }

    public function testVariantAndChildRestoreAreRejected(): void
    {
        $parent = $this->createEmail($this->getAdminId(), false);
        $variant = $this->createEmail($this->getAdminId(), false);
        $variant->setVariantParent($parent);
        $this->em->persist($variant);
        $this->em->flush();

        $service = $this->getService(EmailArchiveService::class);
        foreach ([[$parent->getId(), true], [$variant->getId(), true], [$variant->getId(), false]] as [$id, $archive]) {
            try {
                $archive ? $service->archive($id, EmailArchiveConfirmation::STANDARD) : $service->restore($id);
                $this->fail('A related email must be rejected.');
            } catch (EmailArchiveException) {
                $this->assertFalse($this->em->find(Email::class, $id)->isArchived());
            }
        }
    }

    public function testAuditFailureRollsBackPersistedStateAndClosesUnitOfWork(): void
    {
        $email = $this->createEmail($this->getAdminId(), true);
        $emailId = $email->getId();
        $this->connection->executeStatement('CREATE TEMPORARY TABLE '.MAUTIC_TABLE_PREFIX.'audit_log (id INT NOT NULL)');

        try {
            $this->getService(EmailArchiveService::class)->archive($emailId, EmailArchiveConfirmation::UNPUBLISH);
            $this->fail('Expected a database failure.');
        } catch (\Doctrine\DBAL\Exception) {
            $this->assertFalse($this->em->isOpen());
        } finally {
            $this->connection->executeStatement('DROP TEMPORARY TABLE '.MAUTIC_TABLE_PREFIX.'audit_log');
        }

        $row = $this->connection->fetchAssociative('SELECT name, is_published, archived_at FROM '.MAUTIC_TABLE_PREFIX.'emails WHERE id = ?', [$emailId]);
        $this->assertSame('Archive service fixture', $row['name']);
        $this->assertSame(1, (int) $row['is_published']);
        $this->assertNull($row['archived_at']);
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'audit_log WHERE object_id = ?', [$emailId]));
    }

    /**
     * @return list<array{action: string}>
     */
    private function auditLogs(int $emailId): array
    {
        return $this->getService(AuditLogRepository::class)->createQueryBuilder('log')
            ->select('log.action')
            ->where('log.bundle = :bundle AND log.object = :object AND log.objectId = :id')
            ->setParameter('bundle', 'email')
            ->setParameter('object', 'email')
            ->setParameter('id', $emailId)
            ->orderBy('log.id', 'ASC')
            ->getQuery()->getArrayResult();
    }

    private function getAdminId(): int
    {
        return $this->getService(\Mautic\UserBundle\Entity\UserRepository::class)->findOneBy(['username' => 'admin'])->getId();
    }

    private function assumeUser(User $user): void
    {
        $user->setActivePermissions($this->getService(PermissionRepository::class)->getPermissionsByRole($user->getRole()));
        $this->getService(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'mautic', $user->getRoles()));
    }

    private function createEmail(int $ownerId, bool $published): Email
    {
        $email = new Email();
        $email->setName('Archive service fixture');
        $email->setSubject('Archive service fixture');
        $email->setEmailType('template');
        $email->setCreatedBy($ownerId);
        $email->setIsPublished($published);
        $this->em->persist($email);
        $this->em->flush();

        return $email;
    }
}
