<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Entity;

use Mautic\EmailBundle\Entity\Email;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmailTest extends TestCase
{
    public function testArchiveTimestampDefaultsToNullAndDerivesState(): void
    {
        $email = new Email();

        $this->assertNull($email->getArchivedAt());
        $this->assertFalse($email->isArchived());

        $email->setIsPublished(false);
        $archivedAt = new \DateTimeImmutable('2026-12-22 08:00:00', new \DateTimeZone('UTC'));
        $this->assertSame($email, $email->setArchivedAt($archivedAt));
        $this->assertSame($archivedAt, $email->getArchivedAt());
        $this->assertTrue($email->isArchived());
        $this->assertFalse($email->getIsPublished());

        $email->setArchivedAt(null);
        $this->assertFalse($email->isArchived());
    }

    public function testPublishedEmailCannotBeArchived(): void
    {
        $email = new Email();
        $email->setIsPublished(true);
        $changes = $email->getChanges();

        try {
            $email->setArchivedAt(new \DateTimeImmutable());
            $this->fail('A published email must not receive an archive timestamp.');
        } catch (\LogicException) {
            $this->assertNull($email->getArchivedAt());
            $this->assertTrue($email->getIsPublished());
            $this->assertSame($changes, $email->getChanges());
        }
    }

    public function testPendingEmailWithStoredPublicationTrueCannotBeArchived(): void
    {
        $email = new Email();
        $email->setPublishUp(new \DateTime('+1 day'));

        $this->assertTrue($email->getIsPublished());
        $this->assertFalse($email->isPublished());
        $this->expectException(\LogicException::class);

        $email->setArchivedAt(new \DateTimeImmutable());
    }

    public function testArchivedEmailCannotBePublished(): void
    {
        $email = new Email();
        $email->setIsPublished(false);
        $archivedAt = new \DateTimeImmutable('2026-12-22 08:00:00', new \DateTimeZone('UTC'));
        $email->setArchivedAt($archivedAt);
        $changes = $email->getChanges();

        try {
            $email->setIsPublished(true);
            $this->fail('An archived email must not be published.');
        } catch (\LogicException) {
            $this->assertSame($archivedAt, $email->getArchivedAt());
            $this->assertFalse($email->getIsPublished());
            $this->assertSame($changes, $email->getChanges());
        }
    }

    public function testClearingArchiveTimestampAllowsLaterPublication(): void
    {
        $email = new Email();
        $email->setIsPublished(false);
        $email->setArchivedAt(new \DateTimeImmutable());

        $email->setArchivedAt(null);
        $email->setIsPublished(true);

        $this->assertFalse($email->isArchived());
        $this->assertTrue($email->getIsPublished());
    }

    public function testArchiveTimestampChangeIsTracked(): void
    {
        $email = new Email();
        $email->setIsPublished(false);
        $archivedAt = new \DateTimeImmutable('2026-12-22 08:00:00', new \DateTimeZone('UTC'));

        $email->setArchivedAt($archivedAt);
        $this->assertSame([null, $archivedAt->format(\DateTimeInterface::ATOM)], $email->getChanges()['archivedAt']);

        $email->setArchivedAt(null);
        $this->assertSame([$archivedAt->format(\DateTimeInterface::ATOM), null], $email->getChanges()['archivedAt']);
    }

    public function testArchiveTimestampDoesNotChangeExistingPublicationBehavior(): void
    {
        $email = new Email();
        $email->setIsPublished(true);
        $this->assertTrue($email->getIsPublished());
        $email->setIsPublished(false);
        $this->assertFalse($email->getIsPublished());
    }

    public function testCloneDoesNotInheritArchiveTimestamp(): void
    {
        $email = new Email();
        $email->setIsPublished(false);
        $email->setArchivedAt(new \DateTimeImmutable());

        $clone = clone $email;

        $this->assertFalse($clone->isArchived());
        $this->assertNull($clone->getArchivedAt());
    }

    public function testCloneResetPublishDates(): void
    {
        $email = new Email();
        $email->setPublishUp(new \DateTime());
        $email->setPublishDown(new \DateTime());
        $emailClone = clone $email;
        $this->assertNotInstanceOf(\DateTimeInterface::class, $emailClone->getPublishUp());
        $this->assertNotInstanceOf(\DateTimeInterface::class, $emailClone->getPublishDown());
    }

    /**
     * @return iterable<string, array{bool, bool, bool, bool}>
     */
    public static function trackingOfParentsProvider(): iterable
    {
        yield 'on everywhere' => [true, true, true, true];
        yield 'off on the email itself' => [false, true, true, false];
        yield 'off on the email it is a translation of' => [true, false, true, false];
        yield 'off on the email it is a variant of' => [true, true, false, false];
    }

    #[DataProvider('trackingOfParentsProvider')]
    public function testAllowsTrackingFollowsTheParents(bool $own, bool $translationParent, bool $variantParent, bool $expected): void
    {
        $email = new Email()->setTrackingEnabled($own);
        $email->setTranslationParent(new Email()->setTrackingEnabled($translationParent));
        $email->setVariantParent(new Email()->setTrackingEnabled($variantParent));

        $this->assertSame($expected, $email->allowsTracking());
        $this->assertSame($own, $email->getTrackingEnabled(), 'The email keeps its own choice.');
    }

    public function testAllowsTrackingFollowsTheParentOfItsParent(): void
    {
        $parent = new Email()->setTrackingEnabled(true);
        $parent->setVariantParent(new Email()->setTrackingEnabled(false));
        $email = new Email();
        $email->setTranslationParent($parent);

        $this->assertFalse($email->allowsTracking());
    }

    #[DataProvider('ownTrackingChoiceProvider')]
    public function testAllowsTrackingStopsWhenAnEmailIsItsOwnTranslationParent(bool $own): void
    {
        $email = new Email()->setTrackingEnabled($own);
        $email->setTranslationParent($email);

        $this->assertSame($own, $email->allowsTracking());
    }

    #[DataProvider('ownTrackingChoiceProvider')]
    public function testAllowsTrackingStopsWhenAnEmailIsItsOwnVariantParent(bool $own): void
    {
        $email = new Email()->setTrackingEnabled($own);
        $email->setVariantParent($email);

        $this->assertSame($own, $email->allowsTracking());
    }

    public function testAllowsTrackingStopsWhenTwoEmailsAreEachOthersParent(): void
    {
        $first  = new Email()->setTrackingEnabled(true);
        $second = new Email()->setTrackingEnabled(true);
        $first->setTranslationParent($second);
        $second->setVariantParent($first);

        $this->assertTrue($first->allowsTracking());

        $second->setTrackingEnabled(false);

        $this->assertFalse($first->allowsTracking());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function ownTrackingChoiceProvider(): iterable
    {
        yield 'tracking on' => [true];
        yield 'tracking off' => [false];
    }

    public function testCloneResetPlainText(): void
    {
        $email = new Email();
        $email->setPlainText('foo');
        $emailClone = clone $email;
        $this->assertNull($emailClone->getPlainText());
    }

    #[DataProvider('setIsDuplicateDataProvider')]
    public function testIsDuplicate(bool $isDuplicate): void
    {
        $email = new Email();
        $email->setIsDuplicate($isDuplicate);
        $this->assertIsBool($email->isDuplicate());
    }

    /**
     * @return iterable<array{bool}>
     */
    public static function setIsDuplicateDataProvider(): iterable
    {
        yield [true];
        yield [false];
    }

    public function testGetSettingsReturnsEmptyArrayByDefault(): void
    {
        $email = new Email();

        $this->assertSame([], $email->getSettings());
    }

    public function testSetSettings(): void
    {
        $email    = new Email();
        $settings = ['subject' => 'Welcome', 'reply_to' => 'reply@example.com'];

        $this->assertSame($email, $email->setSettings($settings));
        $this->assertSame($settings, $email->getSettings());
    }

    public function testMagicSetterStoresPrefixedSetting(): void
    {
        $email                       = new Email();
        $email->settings_subjectline = 'Welcome!'; // @phpstan-ignore property.notFound

        $this->assertSame('Welcome!', $email->getSettings()['subjectline']);
    }

    public function testMagicGetterReadsPrefixedSetting(): void
    {
        $email = new Email();
        $email->setSettings(['subjectline' => 'Welcome!']);

        $this->assertSame('Welcome!', $email->settings_subjectline); // @phpstan-ignore property.notFound
    }

    public function testMagicGetterReturnsNullForUnknownOrUnsupportedFields(): void
    {
        $email = new Email();
        $email->setSettings(['subjectline' => 'Welcome!']);

        $this->assertNull($email->settings_non_existent); // @phpstan-ignore property.notFound
        $this->assertNull($email->subjectline); // @phpstan-ignore property.notFound
    }

    public function testMagicSetterIgnoresUnsupportedFields(): void
    {
        $email = new Email();
        $email->setSettings(['subjectline' => 'Welcome!']);
        $email->subjectline = 'Ignored'; // @phpstan-ignore property.notFound

        $this->assertSame(['subjectline' => 'Welcome!'], $email->getSettings());
    }

    public function testUnscheduledSegmentEmailWithPendingContactsIsReadyToSend(): void
    {
        $email = new Email();
        $email->setEmailType('list');
        $email->setIsPublished(true);
        $email->setPendingCount(1);

        $this->assertSame('ready_to_send', $email->getSendingStatus());
    }

    public function testScheduledSegmentEmailInActivePeriodWithPendingContactsIsSending(): void
    {
        $email = new Email();
        $email->setEmailType('list');
        $email->setIsPublished(true);
        $email->setPublishUp(new \DateTime('2000-01-01 00:00:00', new \DateTimeZone('UTC')));
        $email->setPendingCount(1);

        $this->assertSame('sending', $email->getSendingStatus());
    }
}
