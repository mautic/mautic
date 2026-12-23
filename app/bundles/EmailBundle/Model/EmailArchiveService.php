<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Model;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Model\AuditLogModel;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Exception\EmailArchiveDependencyException;
use Mautic\EmailBundle\Exception\EmailArchiveException;
use Mautic\EmailBundle\Exception\EmailArchiveStaleConfirmationException;

final readonly class EmailArchiveService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private CorePermissions $permissions,
        private AuditLogModel $auditLogModel,
        private EmailCampaignDependencyLookup $campaignDependencyLookup,
    ) {
    }

    /**
     * Return true when the persisted lifecycle state changed.
     */
    public function archive(int $emailId, EmailArchiveConfirmation $confirmation): bool
    {
        return $this->transition($emailId, true, $confirmation);
    }

    /**
     * Advisory confirmation requirement. This method does not change email state.
     */
    public function requiredArchiveConfirmation(int $emailId): EmailArchiveConfirmation
    {
        $email = $this->entityManager->find(Email::class, $emailId);
        if (!$email instanceof Email) {
            throw new EmailArchiveException('Email not found.');
        }

        $this->assertCanTransition($email);

        if (!$email->isArchived() && $this->campaignDependencyLookup->hasPublishedCampaignReference($emailId)) {
            throw new EmailArchiveDependencyException();
        }

        return $email->getIsPublished() ? EmailArchiveConfirmation::UNPUBLISH : EmailArchiveConfirmation::STANDARD;
    }

    /**
     * Return true when the persisted lifecycle state changed.
     */
    public function restore(int $emailId): bool
    {
        return $this->transition($emailId, false);
    }

    private function transition(int $emailId, bool $archive, ?EmailArchiveConfirmation $confirmation = null): bool
    {
        try {
            return $this->entityManager->getConnection()->transactional(function () use ($emailId, $archive, $confirmation): bool {
                $email = $this->entityManager->find(Email::class, $emailId, LockMode::PESSIMISTIC_WRITE);
                if (!$email instanceof Email) {
                    throw new EmailArchiveException('Email not found.');
                }
                $this->entityManager->refresh($email, LockMode::PESSIMISTIC_WRITE);

                $this->assertCanTransition($email);

                if ($archive === $email->isArchived()) {
                    return false;
                }

                if ($archive && $email->getIsPublished() && EmailArchiveConfirmation::UNPUBLISH !== $confirmation) {
                    throw new EmailArchiveStaleConfirmationException('Publishing changed; confirm automatic unpublication before archiving.');
                }

                if ($archive && $this->campaignDependencyLookup->hasPublishedCampaignReference($emailId)) {
                    throw new EmailArchiveDependencyException();
                }

                $wasPublished = $email->getIsPublished();
                $previousArchive = $email->getArchivedAt();
                if ($archive) {
                    $email->setIsPublished(false);
                    $email->setArchivedAt(new \DateTimeImmutable());
                } else {
                    $email->setArchivedAt(null);
                }

                $this->entityManager->persist($email);
                $this->entityManager->flush();

                $details = ['archivedAt' => [$previousArchive?->format(\DateTimeInterface::ATOM), $email->getArchivedAt()?->format(\DateTimeInterface::ATOM)]];
                if ($wasPublished !== $email->getIsPublished()) {
                    $details['isPublished'] = [$wasPublished, $email->getIsPublished()];
                }

                $this->auditLogModel->writeToLog([
                    'bundle'   => 'email',
                    'object'   => 'email',
                    'objectId' => $emailId,
                    'action'   => $archive ? 'archive' : 'restore',
                    'details'  => $details,
                ]);

                return true;
            });
        } catch (\Throwable $exception) {
            // A rolled-back transition must not remain pending in Doctrine's unit of work.
            $this->entityManager->clear();
            throw $exception;
        }
    }

    private function assertCanTransition(Email $email): void
    {
        if (!$this->permissions->hasEntityAccess('email:archive:own', 'email:archive:other', $email->getCreatedBy())) {
            throw new EmailArchiveException('Archive permission denied.');
        }

        if ($email->getVariantParent() instanceof Email || $email->getTranslationParent() instanceof Email || $this->hasChildren($email)) {
            throw new EmailArchiveException('Email variants and translations are not supported by this archive pilot.');
        }

        if ($email->isArchived() && $email->getIsPublished()) {
            throw new EmailArchiveException('Email archive state is inconsistent.');
        }
    }

    private function hasChildren(Email $email): bool
    {
        return null !== $this->entityManager->createQueryBuilder()
            ->select('child.id')
            ->from(Email::class, 'child')
            ->where('child.variantParent = :email OR child.translationParent = :email')
            ->setParameter('email', $email)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
