<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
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
        $email = (new EmailFixturesHelper($this->em))->createEmail('Gated archive', 'Gated archive', isPublished: false);
        $this->em->flush();
        $list = $this->client->request(Request::METHOD_GET, '/s/emails?search=');
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $list->filter("#row_email_{$email->getId()} a[href*='/archive/']"));
        $this->client->request(Request::METHOD_GET, "/s/emails/archive/{$email->getId()}");
        $this->assertResponseStatusCodeSame(404);
    }

    public function testPublishedArchiveAndRestoreUseConfirmedPostAndUpdateViews(): void
    {
        $email = (new EmailFixturesHelper($this->em))->createEmail('Archive flow', 'Archive flow', isPublished: true);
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
        $email = (new EmailFixturesHelper($this->em))->createEmail('Stale archive', 'Stale archive', isPublished: false);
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

        $email->setIsPublished(true);
        $this->em->persist($email);
        $this->em->flush();
        $this->client->request(Request::METHOD_POST, "/s/emails/archive/{$id}", [
            'confirmed' => 'yes', 'confirmation' => 'standard', '_token' => $token,
        ]);
        $this->assertResponseIsSuccessful();
        $reloaded = $this->em->find(Email::class, $id);
        $this->assertNull($reloaded->getArchivedAt());
        $this->assertTrue($reloaded->getIsPublished());
    }

    public function testArchivedEmailCannotBeEditedOrSentThroughDetailActions(): void
    {
        $email = (new EmailFixturesHelper($this->em))->createEmail('Read only archive', 'Read only archive', isPublished: false);
        $email->setArchivedAt(new \DateTimeImmutable());
        $this->em->flush();
        $id = $email->getId();

        foreach (["/s/emails/edit/{$id}", "/s/emails/send/{$id}", "/s/emails/sendExample/{$id}", "/s/emails/scheduleSend/{$id}"] as $path) {
            $this->client->request(Request::METHOD_GET, $path);
            $this->assertResponseStatusCodeSame(403);
        }
    }

    public function testArchiveActionsRequireArchivePermission(): void
    {
        $user = $this->getService(UserRepository::class)->findOneBy(['username' => 'sales']);
        $this->assertInstanceOf(User::class, $user);
        $this->getService(RoleModel::class)->setRolePermissions($user->getRole(), ['email:emails' => ['viewown']]);
        $this->em->persist($user->getRole());
        $this->em->flush();
        $email = (new EmailFixturesHelper($this->em))->createEmail('Restricted action', 'Restricted action', isPublished: false);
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
    }
}
