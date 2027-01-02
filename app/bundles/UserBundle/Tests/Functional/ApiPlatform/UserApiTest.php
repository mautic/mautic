<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Functional\ApiPlatform;

use ApiPlatform\Validator\Exception\ValidationException;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that the User API endpoints properly handle password as write-only field.
 *
 * The password field should:
 * - Accept values when creating/updating users (write-only via user:write group)
 * - NEVER be returned in API responses (not in user:read group)
 * - Be hashed before storage in the database
 *
 * This ensures that password hashes are never exposed through the API,
 * which is critical for security.
 */
final class UserApiTest extends MauticMysqlTestCase
{
    protected function beforeBeginTransaction(): void
    {
        $this->resetAutoincrement([
            'users',
            'roles',
        ]);
    }

    /**
     * Test that password hash is not exposed in API GET responses.
     */
    public function testPasswordHashNotExposedInGet(): void
    {
        // Use the default admin user that exists in the database
        $adminUser = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $adminUser, 'Admin user should exist');

        $userId = $adminUser->getId();

        // Test GET - password should not be in response
        $this->client->request('GET', "/api/v2/users/{$userId}");
        $this->assertResponseIsSuccessful();

        $responseData = json_decode($this->client->getResponse()->getContent(), true);

        // Assert password is not in the response
        $this->assertArrayNotHasKey('password', $responseData);
        $this->assertArrayHasKey('id', $responseData);
        $this->assertArrayHasKey('username', $responseData);
        $this->assertSame('admin', $responseData['username']);
    }

    /**
     * Test that password is not exposed in GET collection endpoint.
     */
    public function testPasswordNotExposedInCollection(): void
    {
        // Test GET collection
        $this->client->request('GET', '/api/v2/users');
        $this->assertResponseIsSuccessful();

        $responseData = json_decode($this->client->getResponse()->getContent(), true);

        // ApiPlatform uses 'member' for collection items
        $this->assertArrayHasKey('member', $responseData);
        $this->assertIsArray($responseData['member']);
        $this->assertNotEmpty($responseData['member'], 'Should have at least one user');

        // Check each user in the collection
        foreach ($responseData['member'] as $userData) {
            $this->assertArrayNotHasKey('password', $userData, 'Password should not be exposed in collection');
            $this->assertArrayHasKey('username', $userData);
        }
    }

    /**
     * @param array<string, ?string> $passwordData
     */
    #[DataProvider('provideMissingPasswords')]
    public function testPatchWithoutAPasswordKeepsThePassword(array $passwordData): void
    {
        $user     = $this->getAdminUser();
        $password = $user->getPassword();

        $this->assertSame([], $this->getErrorsOfUserRequest(Request::METHOD_PATCH, '/api/v2/users/'.$user->getId(), ['position' => 'Changed'] + $passwordData));

        $savedUser = $this->getAdminUser();
        $this->assertSame('Changed', $savedUser->getPosition());
        $this->assertSame($password, $savedUser->getPassword());
    }

    /**
     * @param array<string, ?string> $passwordData
     */
    #[DataProvider('provideMissingPasswords')]
    public function testNewUserNeedsAPassword(array $passwordData): void
    {
        $errors = $this->getErrorsOfUserRequest(Request::METHOD_POST, '/api/v2/users', [
            'username'  => 'no.password',
            'firstName' => 'No',
            'lastName'  => 'Password',
            'email'     => 'no.password@example.com',
            'role'      => '/api/v2/roles/'.$this->getAdminUser()->getRole()?->getId(),
        ] + $passwordData);

        $this->assertSame(['plainPassword: Password cannot be blank.'], $errors);
        $this->assertNotInstanceOf(User::class, $this->em->getRepository(User::class)->findOneBy(['username' => 'no.password']));
    }

    /**
     * @return iterable<string, array{array<string, ?string>}>
     */
    public static function provideMissingPasswords(): iterable
    {
        yield 'left out' => [[]];
        yield 'null' => [['plainPassword' => null]];
    }

    #[DataProvider('provideWrongPasswords')]
    public function testPatchWithAWrongPasswordIsRejected(string $wrongPassword): void
    {
        $user     = $this->getAdminUser();
        $password = $user->getPassword();

        $errors = $this->getErrorsOfUserRequest(Request::METHOD_PATCH, '/api/v2/users/'.$user->getId(), ['position' => 'Rejected', 'plainPassword' => $wrongPassword]);

        $this->assertNotSame([], $errors);
        $savedUser = $this->getAdminUser();
        $this->assertNotSame('Rejected', $savedUser->getPosition());
        $this->assertSame($password, $savedUser->getPassword());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideWrongPasswords(): iterable
    {
        yield 'empty' => [''];
        yield 'weak' => ['11111111'];
    }

    /**
     * Sends a user to the API and returns the errors of the validation.
     *
     * @param array<string, ?string> $userData
     *
     * @return string[]
     */
    private function getErrorsOfUserRequest(string $method, string $path, array $userData): array
    {
        $contentType = Request::METHOD_PATCH === $method ? 'application/merge-patch+json' : 'application/ld+json';
        $this->client->catchExceptions(false);

        try {
            $this->client->request($method, $path, [], [], ['CONTENT_TYPE' => $contentType], json_encode($userData, JSON_THROW_ON_ERROR));
        } catch (ValidationException $exception) {
            return explode("\n", $exception->getMessage());
        } finally {
            $this->em->clear();
        }

        $this->assertResponseIsSuccessful();

        return [];
    }

    private function getAdminUser(): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);

        return $user;
    }
}
