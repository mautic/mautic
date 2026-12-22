<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CoreBundle\Entity\AuditLogRepository;
use Mautic\CoreBundle\Test\Attribute\ResetDatabase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Exception\EmailArchiveDependencyException;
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
    public function testPublishedCampaignWithNoContactsBlocksArchiveWithoutChangingHistory(): void
    {
        $email = $this->createEmail($this->getAdminId(), true);
        [$campaign, $event] = $this->createCampaignEmailEvent($email->getId(), 'email.send', true);
        $this->createCampaignEmailEvent($email->getId(), 'email.send', true, false, $campaign);
        $service = $this->getService(EmailArchiveService::class);

        try {
            $service->archive($email->getId(), EmailArchiveConfirmation::UNPUBLISH);
            $this->fail('A published campaign must block archive even with zero contacts.');
        } catch (EmailArchiveDependencyException $exception) {
            $this->assertSame('campaign', $exception->getDependencyType());
            $this->assertStringNotContainsString((string) $campaign->getId(), $exception->getMessage());
            $this->assertStringNotContainsString($campaign->getName(), $exception->getMessage());
        }

        $this->em->clear();
        $reloaded = $this->em->find(Email::class, $email->getId());
        $this->assertTrue($reloaded->getIsPublished());
        $this->assertNull($reloaded->getArchivedAt());
        $this->assertInstanceOf(Event::class, $this->em->find(Event::class, $event->getId()));
        $this->assertSame([], $this->auditLogs($email->getId()));
    }

    public function testNestedSendToUserReferenceBlocksArchive(): void
    {
        $email = $this->createEmail($this->getAdminId(), false);
        $this->createCampaignEmailEvent($email->getId(), 'email.send.to.user', true);

        $this->expectException(EmailArchiveDependencyException::class);
        $this->getService(EmailArchiveService::class)->requiredArchiveConfirmation($email->getId());
    }

    public function testDependencyFailureDoesNotDiscloseCampaignDetailsToEmailArchiver(): void
    {
        $user = $this->createUserWithPermissions('dependencyarchiver', 'dependencyarchiver@example.test', 'Maut1cR0cks!', [
            'email:archive' => ['own'],
        ]);
        $email = $this->createEmail($user->getId(), false);
        [$campaign] = $this->createCampaignEmailEvent($email->getId(), 'email.send', true);
        $this->assumeUser($user);

        try {
            $this->getService(EmailArchiveService::class)->requiredArchiveConfirmation($email->getId());
            $this->fail('Expected a campaign dependency failure.');
        } catch (EmailArchiveDependencyException $exception) {
            $this->assertSame('campaign', $exception->getDependencyType());
            $this->assertStringNotContainsString($campaign->getName(), $exception->getMessage());
            $this->assertStringNotContainsString((string) $campaign->getId(), $exception->getMessage());
        }
    }

    public function testStoredPublishedScheduledCampaignBlocksArchive(): void
    {
        $email = $this->createEmail($this->getAdminId(), false);
        [$campaign] = $this->createCampaignEmailEvent($email->getId(), 'email.send', true);
        $campaign->setPublishUp(new \DateTime('+1 day'));
        $this->em->persist($campaign);
        $this->em->flush();
        $this->assertFalse($campaign->isPublished());
        $this->assertTrue($campaign->getIsPublished());

        $this->expectException(EmailArchiveDependencyException::class);
        $this->getService(EmailArchiveService::class)->archive($email->getId(), EmailArchiveConfirmation::STANDARD);
    }

    public function testUnpublishedDeletedAndUnrelatedCampaignReferencesDoNotBlockArchive(): void
    {
        $email = $this->createEmail($this->getAdminId(), false);
        $otherEmail = $this->createEmail($this->getAdminId(), false);
        [$unpublishedCampaign, $historicalEvent] = $this->createCampaignEmailEvent($email->getId(), 'email.send', false);
        $this->createCampaignEmailEvent($email->getId(), 'email.send.to.user', false);
        $this->createCampaignEmailEvent($email->getId(), 'email.send', true, true);
        $this->createCampaignEmailEvent($otherEmail->getId(), 'email.send', true);

        $this->assertTrue($this->getService(EmailArchiveService::class)->archive($email->getId(), EmailArchiveConfirmation::STANDARD));
        $this->em->refresh($email);
        $this->assertTrue($email->isArchived());
        $this->assertFalse($email->getIsPublished());
        $this->em->refresh($historicalEvent);
        $this->em->refresh($unpublishedCampaign);
        $this->assertSame((string) $email->getId(), $historicalEvent->getChannelId());
        $this->assertFalse($unpublishedCampaign->getIsPublished());
    }

    public function testLegacyPropertyReferenceWithoutChannelIdBlocksArchive(): void
    {
        $email = $this->createEmail($this->getAdminId(), false);
        $this->createCampaignEmailEvent($email->getId(), 'email.send', true, false, null, false);

        $this->expectException(EmailArchiveDependencyException::class);
        $this->getService(EmailArchiveService::class)->archive($email->getId(), EmailArchiveConfirmation::STANDARD);
    }

    #[ResetDatabase]
    public function testEmailRowLockDoesNotBlockConcurrentCampaignPublicationOrReferenceEdit(): void
    {
        $email = $this->createEmail($this->getAdminId(), false);
        $otherEmail = $this->createEmail($this->getAdminId(), false);
        [$campaign, $event] = $this->createCampaignEmailEvent($otherEmail->getId(), 'email.send', false);

        $first = DriverManager::getConnection($this->connection->getParams());
        $second = DriverManager::getConnection($this->connection->getParams());
        $this->assertSame($first->fetchOne('SELECT DATABASE()'), $second->fetchOne('SELECT DATABASE()'));

        $first->beginTransaction();
        $second->beginTransaction();
        try {
            $first->fetchOne('SELECT id FROM '.MAUTIC_TABLE_PREFIX.'emails WHERE id = ? FOR UPDATE', [$email->getId()]);
            $this->assertSame(1, $second->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX.'campaigns SET is_published = 1 WHERE id = ?', [$campaign->getId()]));
            $this->assertSame(1, $second->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX.'campaign_events SET channel_id = ? WHERE id = ?', [(string) $email->getId(), $event->getId()]));
            $second->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                $second->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX.'emails SET is_published = 1 WHERE id = ?', [$email->getId()]);
                $this->fail('A second connection should wait on the locked email row.');
            } catch (LockWaitTimeoutException) {
                $this->addToAssertionCount(1);
            }
        } finally {
            $second->rollBack();
            $first->rollBack();
            $second->close();
            $first->close();
        }
    }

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

    /**
     * @return array{Campaign, Event}
     */
    private function createCampaignEmailEvent(int $emailId, string $type, bool $published, bool $deleted = false, ?Campaign $campaign = null, bool $setChannelId = true): array
    {
        $campaign ??= new Campaign();
        $campaign->setName('Private campaign fixture');
        $campaign->setIsPublished($published);
        $this->em->persist($campaign);

        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName('Email action fixture');
        $event->setType($type);
        $event->setEventType('action');
        $event->setChannel('email');
        if ($setChannelId && 'email.send' === $type) {
            $event->setChannelId($emailId);
        }
        $event->setProperties('email.send' === $type ? ['email' => $emailId] : ['useremail' => ['email' => $emailId]]);
        if ($deleted) {
            $event->setDeleted();
        }
        $this->em->persist($event);
        $this->em->flush();

        return [$campaign, $event];
    }
}
