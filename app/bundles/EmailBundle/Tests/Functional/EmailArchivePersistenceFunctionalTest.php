<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;

final class EmailArchivePersistenceFunctionalTest extends MauticMysqlTestCase
{
    public function testArchiveTimestampPersistsWithoutChangingExistingEmailDataOrTranslation(): void
    {
        $parent = new Email();
        $parent->setName('Archive persistence parent');
        $parent->setSubject('Original subject');
        $parent->setEmailType('template');
        $parent->setIsPublished(false);
        $this->em->persist($parent);

        $translation = new Email();
        $translation->setName('Archive persistence translation');
        $translation->setSubject('Translated subject');
        $translation->setEmailType('template');
        $translation->setTranslationParent($parent);
        $this->em->persist($translation);
        $this->em->flush();

        $parentId      = $parent->getId();
        $translationId = $translation->getId();
        $this->em->clear();

        $parent = $this->em->find(Email::class, $parentId);
        $this->assertInstanceOf(Email::class, $parent);
        $this->assertNull($parent->getArchivedAt());
        $this->assertFalse($parent->isArchived());

        $archivedAt = new \DateTimeImmutable('2026-12-22 08:00:00', new \DateTimeZone('UTC'));
        $parent->setArchivedAt($archivedAt);
        $this->em->persist($parent);
        $this->em->flush();
        $this->em->clear();

        $parent      = $this->em->find(Email::class, $parentId);
        $translation = $this->em->find(Email::class, $translationId);
        $this->assertInstanceOf(Email::class, $parent);
        $this->assertInstanceOf(Email::class, $translation);
        $this->assertSame($archivedAt->format('Y-m-d H:i:s'), $parent->getArchivedAt()?->format('Y-m-d H:i:s'));
        $this->assertTrue($parent->isArchived());
        $this->assertFalse($parent->getIsPublished());
        $this->assertSame('Archive persistence parent', $parent->getName());
        $this->assertSame('Original subject', $parent->getSubject());
        $this->assertSame($parentId, $parent->getId());
        $this->assertSame($parentId, $translation->getTranslationParent()?->getId());
        $this->assertSame($translationId, $translation->getId());
        $this->assertFalse($translation->isArchived());

        try {
            $parent->setIsPublished(true);
            $this->fail('A hydrated archived email must not be published.');
        } catch (\LogicException) {
            $this->assertFalse($parent->getIsPublished());
        }

        $parent->setArchivedAt(null);
        $this->em->persist($parent);
        $this->em->flush();
        $this->em->clear();

        $parent = $this->em->find(Email::class, $parentId);
        $this->assertInstanceOf(Email::class, $parent);
        $this->assertNull($parent->getArchivedAt());
        $this->assertFalse($parent->isArchived());

        $parent->setIsPublished(true);
        $this->em->persist($parent);
        $this->em->flush();
        $this->em->clear();

        $parent = $this->em->find(Email::class, $parentId);
        $this->assertInstanceOf(Email::class, $parent);
        $this->assertTrue($parent->getIsPublished());
        $this->assertNull($parent->getArchivedAt());
    }
}
