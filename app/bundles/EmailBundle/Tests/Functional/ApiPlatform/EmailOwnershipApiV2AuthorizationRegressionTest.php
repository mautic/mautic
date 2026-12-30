<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional\ApiPlatform;

use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Tests\Functional\ApiPlatform\OwnershipScopedApiAuthorizationTestBase;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class EmailOwnershipApiV2AuthorizationRegressionTest extends OwnershipScopedApiAuthorizationTestBase
{
    public function testViewOwnCollectionCannotSeeForeignEmailOnApiV2(): void
    {
        $creatorUser     = $this->createUserWithPermissions(
            username: 'creator.user',
            email: 'creator.user@example.test',
            password: 'Maut1cR0cks!',
            permissions: [
                'email:emails' => ['viewother', 'editother', 'deleteother'],
                'api:access'   => ['full'],
            ]
        );
        $restrictedUser = $this->createUserWithPermissions(
            username: 'restricted.user',
            email: 'restricted.user@example.test',
            password: 'Maut1cR0cks!',
            permissions: [
                'email:emails' => ['viewown', 'editown', 'deleteown'],
                'api:access'   => ['full'],
            ]
        );

        $restrictedUserEmail = new Email();
        $restrictedUserEmail->setName('Restricted User Email');
        $restrictedUserEmail->setSubject('Restricted Subject');
        $restrictedUserEmail->setCreatedBy($restrictedUser);

        $creatorUserEmail = new Email();
        $creatorUserEmail->setName('Creator User Email');
        $creatorUserEmail->setSubject('Creator Subject');
        $creatorUserEmail->setCreatedBy($creatorUser);

        $this->em->persist($restrictedUserEmail);
        $this->em->persist($creatorUserEmail);
        $this->em->flush();
        $this->em->clear();

        $restrictedUser = $this->em->getRepository(User::class)->findOneBy(['username' => 'restricted.user']);
        $this->assertInstanceOf(User::class, $restrictedUser);
        $this->loginUser($restrictedUser);
        $this->client->setServerParameter('PHP_AUTH_USER', $restrictedUser->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', 'Maut1cR0cks!');

        $this->client->request('GET', '/api/v2/emails?page=1&itemsPerPage=10');
        $response = $this->client->getResponse();

        self::assertResponseIsSuccessful();

        $data = json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $emails = $data['member'];
        $this->assertCount(1, $emails, 'Expected exactly 1 email');
        $this->assertSame($restrictedUserEmail->getId(), $emails[0]['id']);
        $this->assertSame('Restricted User Email', $emails[0]['name']);
    }

    public function testViewOwnCollectionReportsOwnedTotalAcrossPagesOnApiV2(): void
    {
        $creatorUser     = $this->createUserWithPermissions(
            username: 'creator.user',
            email: 'creator.user@example.test',
            password: 'Maut1cR0cks!',
            permissions: [
                'email:emails' => ['viewother', 'editother', 'deleteother'],
                'api:access'   => ['full'],
            ]
        );
        $restrictedUser = $this->createUserWithPermissions(
            username: 'restricted.user',
            email: 'restricted.user@example.test',
            password: 'Maut1cR0cks!',
            permissions: [
                'email:emails' => ['viewown', 'editown', 'deleteown'],
                'api:access'   => ['full'],
            ]
        );

        // Create 4 emails created by restricted user
        for ($i = 1; $i <= 4; ++$i) {
            $email = new Email();
            $email->setName(sprintf('Restricted User Email %d', $i));
            $email->setSubject(sprintf('Restricted Subject %d', $i));
            $email->setCreatedBy($restrictedUser);
            $this->em->persist($email);
        }

        // Create 12 emails created by creator user (not visible to restricted user)
        for ($i = 1; $i <= 12; ++$i) {
            $email = new Email();
            $email->setName(sprintf('Creator User Email %d', $i));
            $email->setSubject(sprintf('Creator Subject %d', $i));
            $email->setCreatedBy($creatorUser);
            $this->em->persist($email);
        }

        $this->em->flush();
        $this->em->clear();

        $restrictedUser = $this->em->getRepository(User::class)->findOneBy(['username' => 'restricted.user']);
        $this->assertInstanceOf(User::class, $restrictedUser);
        $this->loginUser($restrictedUser);
        $this->client->setServerParameter('PHP_AUTH_USER', $restrictedUser->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', 'Maut1cR0cks!');

        // Request page 1 with all items on one page first
        $this->client->request('GET', '/api/v2/emails?page=1&itemsPerPage=10');
        $response = $this->client->getResponse();

        self::assertResponseIsSuccessful();

        $page1Data = json_decode($response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertArrayHasKey('member', $page1Data);
        $this->assertArrayHasKey('totalItems', $page1Data);
        $this->assertSame(4, $page1Data['totalItems'], 'Should report totalItems 4 owned emails');
        $this->assertCount(4, $page1Data['member'], 'Should return all 4 owned emails on single page');

        // Verify all items belong to restricted user
        foreach ($page1Data['member'] as $email) {
            $this->assertStringStartsWith('Restricted User Email', $email['name']);
        }
    }

    /**
     * Test that a request may add a new variant only with the right to create emails.
     *
     * @param string[] $permissions
     */
    #[DataProvider('provideRightsForANewVariant')]
    public function testNewVariantNeedsTheCreateRightOnApiV2(array $permissions, int $statusCode, int $variantCount): void
    {
        $restrictedUser = $this->createUserWithPermissions(
            username: 'restricted.user',
            email: 'restricted.user@example.test',
            password: 'Maut1cR0cks!',
            permissions: [
                'email:emails' => $permissions,
                'api:access'   => ['full'],
            ]
        );

        $email = new Email();
        $email->setName('Email');
        $email->setSubject('Subject');
        $email->setCreatedBy($restrictedUser);
        $this->em->persist($email);
        $this->em->flush();
        $this->em->clear();

        $restrictedUser = $this->em->getRepository(User::class)->findOneBy(['username' => 'restricted.user']);
        $this->assertInstanceOf(User::class, $restrictedUser);
        $this->loginUser($restrictedUser);
        $this->client->setServerParameter('PHP_AUTH_USER', $restrictedUser->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', 'Maut1cR0cks!');

        $address = '/api/v2/emails/'.$email->getId();
        $variant = ['name' => 'Variant', 'subject' => 'Subject', 'variantParent' => $address, 'variantSettings' => ['weight' => 20]];
        $this->client->request('PATCH', $address, [], [], ['CONTENT_TYPE' => 'application/merge-patch+json'], json_encode(['variantChildren' => [$variant]], \JSON_THROW_ON_ERROR));

        self::assertResponseStatusCodeSame($statusCode, (string) $this->client->getResponse()->getContent());
        $this->assertSame($variantCount, $this->em->getRepository(Email::class)->count(['variantParent' => $email->getId()]));
    }

    /**
     * Provide the rights of the user, the expected status and the expected number of variants.
     *
     * @return iterable<string, array{string[], int, int}>
     */
    public static function provideRightsForANewVariant(): iterable
    {
        yield 'without the right to create' => [['viewown', 'editown'], Response::HTTP_FORBIDDEN, 0];
        yield 'with the right to create' => [['viewown', 'editown', 'create'], Response::HTTP_OK, 1];
    }
}
