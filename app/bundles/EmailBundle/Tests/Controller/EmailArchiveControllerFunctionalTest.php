<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\EmailRepository;
use Mautic\EmailBundle\Tests\Functional\Fixtures\EmailFixturesHelper;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use Mautic\UserBundle\Model\RoleModel;
use Symfony\Component\HttpFoundation\Request;

final class EmailArchiveControllerFunctionalTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams['email_archive_actions_enabled'] = 'testActionsAreDisabledWithoutExplicitEnablement' !== $this->name();
        parent::setUp();
    }

    public function testActionsAreDisabledWithoutExplicitEnablement(): void
    {
        $email = new EmailFixturesHelper($this->em)->createEmail('Gated archive', 'Gated archive', isPublished: false);
        $this->em->flush();
        $list = $this->client->request(Request::METHOD_GET, '/s/emails?search=');
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $list->filter("#row_email_{$email->getId()} a[href*='/archive/']"));
        $this->client->request(Request::METHOD_GET, "/s/emails/archive/{$email->getId()}");
        $this->assertResponseStatusCodeSame(404);
    }

    public function testPublishedArchiveAndRestoreUseConfirmedPostAndUpdateViews(): void
    {
        $email = new EmailFixturesHelper($this->em)->createEmail('Archive flow', 'Archive flow', isPublished: true);
        $this->em->flush();
        $id = $email->getId();

        $list = $this->client->request(Request::METHOD_GET, '/s/emails?search=');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $list->filter("#row_email_{$id} a[href*='/archive/']"));
        $this->assertSame('Archive published email?', $list->filter("#row_email_{$id} a[href*='/archive/']")->attr('data-header'));

        $modal = $this->client->request(Request::METHOD_GET, "/s/emails/archive/{$id}?return=list");
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('If you proceed, this email will be unpublished and then archived.', $modal->text());
        $this->assertSame('unpublish', $modal->filter('input[name="confirmation"]')->attr('value'));
        $this->assertCount(1, $modal->filter('button[type="button"]'));
        $token = $modal->filter('input[name="_token"]')->attr('value');

        $this->em->refresh($email);
        $this->assertNull($email->getArchivedAt());
        $archiveResult = $this->client->request(Request::METHOD_POST, "/s/emails/archive/{$id}?return=list", [
            'confirmed' => 'yes', 'confirmation' => 'unpublish', '_token' => $token,
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $archiveResult->filter("#row_email_{$id}"));
        $this->em->refresh($email);
        $this->assertTrue($email->isArchived());
        $this->assertFalse($email->getIsPublished());
        $archivedAt = $email->getArchivedAt();
        $this->client->request(Request::METHOD_POST, "/s/emails/archive/{$id}?return=list", [
            'confirmed' => 'yes', 'confirmation' => 'unpublish', '_token' => $token,
        ]);
        $this->assertResponseIsSuccessful();
        $this->em->refresh($email);
        $this->assertEquals($archivedAt, $email->getArchivedAt());

        $archivedList = $this->client->request(Request::METHOD_GET, '/s/emails?search=is%3Aarchived');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $archivedList->filter("#row_email_{$id} a[href*='/restore/']"));
        $this->assertCount(0, $archivedList->filter("#row_email_{$id} a[href*='/archive/']"));

        $detail = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$id}");
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $detail->filter("a[href*='/restore/{$id}']"));
        $this->assertCount(0, $detail->filter("a[href*='/edit/{$id}'], a[href*='/clone/{$id}'], a[href*='/delete/{$id}']"));

        $modal = $this->client->request(Request::METHOD_GET, "/s/emails/restore/{$id}?return=detail");
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('restored in an unpublished state', $modal->text());
        $token = $modal->filter('input[name="_token"]')->attr('value');
        $this->client->request(Request::METHOD_POST, "/s/emails/restore/{$id}?return=detail", [
            'confirmed' => 'yes', 'confirmation' => 'restore', '_token' => $token,
        ]);
        $this->assertResponseIsSuccessful();
        $this->em->refresh($email);
        $this->assertFalse($email->isArchived());
        $this->assertFalse($email->getIsPublished());
    }

    public function testUnpublishedArchiveRequiresConfirmationAndRejectsStalePublication(): void
    {
        $email = new EmailFixturesHelper($this->em)->createEmail('Stale archive', 'Stale archive', isPublished: false);
        $this->em->flush();
        $id    = $email->getId();
        $modal = $this->client->request(Request::METHOD_GET, "/s/emails/archive/{$id}");
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('This email will be moved to the archive.', $modal->text());
        $this->assertSame('standard', $modal->filter('input[name="confirmation"]')->attr('value'));
        $token = $modal->filter('input[name="_token"]')->attr('value');

        $this->client->request(Request::METHOD_POST, "/s/emails/archive/{$id}", [
            'confirmed' => 'yes', 'confirmation' => 'standard', '_token' => 'invalid',
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->em->refresh($email);
        $this->assertNull($email->getArchivedAt());

        $email = $this->em->find(Email::class, $email->getId());
        $this->assertInstanceOf(Email::class, $email);
        $email->setIsPublished(true);
        $this->em->persist($email);
        $this->em->flush();
        $this->client->request(Request::METHOD_POST, "/s/emails/archive/{$id}", [
            'confirmed' => 'yes', 'confirmation' => 'standard', '_token' => $token,
        ]);
        $this->assertResponseIsSuccessful();
        $reloaded = $this->em->find(Email::class, $id);
        $this->assertInstanceOf(\Mautic\EmailBundle\Entity\Email::class, $reloaded);
        $this->assertNull($reloaded->getArchivedAt());
        $this->assertTrue($reloaded->getIsPublished());
    }

    public function testArchivedEmailCannotBeEditedOrSentThroughDetailActions(): void
    {
        $email = new EmailFixturesHelper($this->em)->createEmail('Read only archive', 'Read only archive', isPublished: false);
        $email->setArchivedAt(new \DateTimeImmutable());
        $this->em->persist($email);
        $this->em->flush();
        $id = $email->getId();

        foreach (["/s/emails/edit/{$id}", "/s/emails/send/{$id}", "/s/emails/sendExample/{$id}", "/s/emails/scheduleSend/{$id}"] as $path) {
            $this->client->request(Request::METHOD_GET, $path);
            $this->assertResponseStatusCodeSame(403);
        }
        $this->client->request(Request::METHOD_GET, "/s/emails/clone/{$id}");
        $this->assertResponseStatusCodeSame(403);
        $this->client->request(Request::METHOD_POST, "/s/emails/delete/{$id}");
        $this->assertResponseStatusCodeSame(403);
    }

    public function testBulkArchivePreviewsAndRechecksWithPartialSuccess(): void
    {
        $published = new EmailFixturesHelper($this->em)->createEmail('Bulk published', 'Bulk published', isPublished: true);
        $unpublished = new EmailFixturesHelper($this->em)->createEmail('Bulk unpublished', 'Bulk unpublished', isPublished: false);
        $alreadyArchived = new EmailFixturesHelper($this->em)->createEmail('Bulk archived', 'Bulk archived', isPublished: false);
        $alreadyArchived->setArchivedAt(new \DateTimeImmutable());
        $this->em->persist($alreadyArchived);
        $this->em->flush();
        $ids = json_encode([$published->getId(), $unpublished->getId(), $alreadyArchived->getId()], JSON_THROW_ON_ERROR);

        $list = $this->client->request(Request::METHOD_GET, '/s/emails?search=');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $list->filter('[data-mautic-batch-archive]'));

        $preview = $this->client->request(Request::METHOD_GET, '/s/emails/batchArchive?ids='.urlencode($ids));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('2 eligible, 1 blocked', $preview->text());
        $this->assertStringContainsString('Will be unpublished before archiving', $preview->text());
        $token = $preview->filter('input[name="_token"]')->attr('value');
        $publishedIds = $preview->filter('input[name="published_ids"]')->attr('value');
        $this->em->refresh($published);
        $this->assertNull($published->getArchivedAt());

        $this->client->request(Request::METHOD_POST, '/s/emails/batchArchive', [
            'ids' => $ids, 'published_ids' => $publishedIds, 'confirmed' => 'yes', 'unpublish' => 'yes', '_token' => 'invalid',
        ]);
        $this->assertResponseStatusCodeSame(403);

        $result = $this->client->request(Request::METHOD_POST, '/s/emails/batchArchive', [
            'ids' => $ids, 'published_ids' => $publishedIds, 'confirmed' => 'yes', 'unpublish' => 'yes', '_token' => $token,
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $result->filter("#row_email_{$published->getId()}"));
        $this->em->refresh($published);
        $this->em->refresh($unpublished);
        $this->assertTrue($published->isArchived());
        $this->assertFalse($published->getIsPublished());
        $this->assertTrue($unpublished->isArchived());
    }

    public function testArchivedEmailRejectsLegacyApiSendEditAndDelete(): void
    {
        $email = new EmailFixturesHelper($this->em)->createEmail('Archived API guard', 'Archived API guard', isPublished: false);
        $email->setArchivedAt(new \DateTimeImmutable());
        $this->em->persist($email);
        $this->em->flush();
        $id = $email->getId();

        $this->client->request(Request::METHOD_POST, "/api/emails/{$id}/contact/1/send");
        $this->assertResponseStatusCodeSame(403);
        $this->client->request(Request::METHOD_PATCH, "/api/emails/{$id}/edit", ['subject' => 'Changed']);
        $this->assertResponseStatusCodeSame(403);
        $this->client->request(Request::METHOD_DELETE, "/api/emails/{$id}/delete");
        $this->assertResponseStatusCodeSame(403);
        $this->em->refresh($email);
        $this->assertTrue($email->isArchived());
    }

    public function testArchivedEmailRejectsApiPlatformWrites(): void
    {
        $email = new EmailFixturesHelper($this->em)->createEmail('Archived API v2 guard', 'Archived API v2 guard', isPublished: false);
        $email->setArchivedAt(new \DateTimeImmutable());
        $this->em->persist($email);
        $this->em->flush();
        $id = $email->getId();

        $this->client->request(Request::METHOD_PATCH, "/api/v2/emails/{$id}", [], [], [
            'CONTENT_TYPE' => 'application/merge-patch+json',
            'HTTP_ACCEPT' => 'application/ld+json',
        ], json_encode(['name' => 'Changed'], JSON_THROW_ON_ERROR));
        $this->assertResponseStatusCodeSame(403);
        $this->client->request(Request::METHOD_PUT, "/api/v2/emails/{$id}", [], [], [
            'CONTENT_TYPE' => 'application/ld+json',
            'HTTP_ACCEPT' => 'application/ld+json',
        ], json_encode(['name' => 'Changed'], JSON_THROW_ON_ERROR));
        $this->assertResponseStatusCodeSame(403);
        $this->client->request(Request::METHOD_DELETE, "/api/v2/emails/{$id}", [], [], [
            'HTTP_ACCEPT' => 'application/ld+json',
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->em->refresh($email);
        $this->assertSame('Archived API v2 guard', $email->getName());
        $this->assertTrue($email->isArchived());
    }

    public function testBulkArchiveRejectsNewlyPublishedEmailAfterReview(): void
    {
        $email = new EmailFixturesHelper($this->em)->createEmail('Bulk stale', 'Bulk stale', isPublished: false);
        $this->em->flush();
        $ids = json_encode([$email->getId()], JSON_THROW_ON_ERROR);
        $preview = $this->client->request(Request::METHOD_GET, '/s/emails/batchArchive?ids='.urlencode($ids));
        $this->assertResponseIsSuccessful();
        $token = $preview->filter('input[name="_token"]')->attr('value');
        $publishedIds = $preview->filter('input[name="published_ids"]')->attr('value');
        $this->assertSame('[]', $publishedIds);

        $email = $this->em->find(Email::class, $email->getId());
        $this->assertInstanceOf(Email::class, $email);
        $email->setIsPublished(true);
        $this->em->persist($email);
        $this->em->flush();
        $this->client->request(Request::METHOD_POST, '/s/emails/batchArchive', [
            'ids' => $ids, 'published_ids' => $publishedIds, 'confirmed' => 'yes', '_token' => $token,
        ]);
        $this->assertResponseIsSuccessful();
        $email = $this->em->find(Email::class, $email->getId());
        $this->assertInstanceOf(Email::class, $email);
        $this->assertTrue($email->getIsPublished());
        $this->assertNull($email->getArchivedAt());
    }

    public function testOperationalEmailLookupExcludesArchivedEmails(): void
    {
        $active = new EmailFixturesHelper($this->em)->createEmail('Active lookup', 'Active lookup', isPublished: false);
        $archived = new EmailFixturesHelper($this->em)->createEmail('Archived lookup', 'Archived lookup', isPublished: false);
        $archived->setArchivedAt(new \DateTimeImmutable());
        $this->em->persist($archived);
        $this->em->flush();

        $repository = $this->getService(EmailRepository::class);
        $ids = array_column($repository->getEmailList(viewOther: true), 'id');
        $this->assertContains($active->getId(), $ids);
        $this->assertNotContains($archived->getId(), $ids);
    }

    public function testArchiveActionsRequireArchivePermission(): void
    {
        $user = $this->getService(UserRepository::class)->findOneBy(['username' => 'sales']);
        $this->assertInstanceOf(User::class, $user);
        $this->getService(RoleModel::class)->setRolePermissions($user->getRole(), ['email:emails' => ['viewown']]);
        $this->em->persist($user->getRole());
        $this->em->flush();
        $email = new EmailFixturesHelper($this->em)->createEmail('Restricted action', 'Restricted action', isPublished: false);
        $email->setCreatedBy($user);
        $this->em->flush();
        $this->loginUser($user);
        $this->client->setServerParameter('PHP_AUTH_USER', $user->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', 'Maut1cR0cks!');

        $list = $this->client->request(Request::METHOD_GET, '/s/emails?search=');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $list->filter("#row_email_{$email->getId()}"));
        $this->assertCount(0, $list->filter("#row_email_{$email->getId()} a[href*='/archive/']"));
        $this->client->request(Request::METHOD_GET, "/s/emails/archive/{$email->getId()}");
        $this->assertResponseStatusCodeSame(403);
        $this->client->request(Request::METHOD_POST, "/s/emails/archive/{$email->getId()}", [
            'confirmed' => 'yes', 'confirmation' => 'standard', '_token' => 'invalid',
        ]);
        $this->assertResponseStatusCodeSame(403);

        $ids = json_encode([$email->getId()], JSON_THROW_ON_ERROR);
        $preview = $this->client->request(Request::METHOD_GET, '/s/emails/batchArchive?ids='.urlencode($ids));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('0 eligible, 1 blocked', $preview->text());
        $this->assertStringNotContainsString('Restricted action', $preview->text());
        $token = $preview->filter('input[name="_token"]')->attr('value');
        $this->client->request(Request::METHOD_POST, '/s/emails/batchArchive', [
            'ids' => $ids, 'confirmed' => 'yes', '_token' => $token,
        ]);
        $this->assertResponseIsSuccessful();
        $this->em->refresh($email);
        $this->assertNull($email->getArchivedAt());
    }

    public function testArchivedReadPathsRetainExistingOwnershipScope(): void
    {
        $owner = $this->getService(UserRepository::class)->findOneBy(['username' => 'sales']);
        $other = $this->getService(UserRepository::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $owner);
        $this->assertInstanceOf(User::class, $other);
        $this->getService(RoleModel::class)->setRolePermissions($owner->getRole(), [
            'email:emails' => ['viewown'],
            'api:access'   => ['full'],
        ]);
        $this->em->persist($owner->getRole());

        $owned = new EmailFixturesHelper($this->em)->createEmail('Owned archived', 'Owned archived', isPublished: false);
        $owned->setCreatedBy($owner);
        $owned->setArchivedAt(new \DateTimeImmutable());
        $foreign = new EmailFixturesHelper($this->em)->createEmail('Foreign archived', 'Foreign archived', isPublished: false);
        $foreign->setCreatedBy($other);
        $foreign->setArchivedAt(new \DateTimeImmutable());
        $this->em->persist($owned);
        $this->em->persist($foreign);
        $this->em->flush();

        $this->loginUser($owner);
        $this->client->setServerParameter('PHP_AUTH_USER', $owner->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', 'Maut1cR0cks!');

        $list = $this->client->request(Request::METHOD_GET, '/s/emails?search=is%3Aarchived');
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $list->filter("#row_email_{$owned->getId()}"));
        $this->assertCount(0, $list->filter("#row_email_{$foreign->getId()}"));

        $this->client->request(Request::METHOD_GET, "/s/emails/view/{$owned->getId()}");
        $this->assertResponseIsSuccessful();
        $this->client->request(Request::METHOD_GET, "/s/emails/view/{$foreign->getId()}");
        $this->assertResponseStatusCodeSame(403);

        $this->client->request(Request::METHOD_GET, '/api/v2/emails?page=1&itemsPerPage=10');
        $this->assertResponseIsSuccessful();
        $data = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $data['totalItems']);
        $this->assertSame($owned->getId(), $data['member'][0]['id']);
        $this->client->request(Request::METHOD_GET, "/api/v2/emails/{$foreign->getId()}", [], [], ['HTTP_ACCEPT' => 'application/ld+json']);
        $this->assertResponseStatusCodeSame(403);
    }
}
