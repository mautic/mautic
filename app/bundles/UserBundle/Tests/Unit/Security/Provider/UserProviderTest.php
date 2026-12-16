<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Tests\Unit\Security\Provider;

use Mautic\CoreBundle\Event\EntityPostSave;
use Mautic\CoreBundle\Event\EntityPreSave;
use Mautic\UserBundle\Entity\PermissionRepository;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use Mautic\UserBundle\Security\Provider\UserProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UserProviderTest extends TestCase
{
    public function testCreateUserPersistsNewIdentityWithPasswordAndSaveEvents(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects($this->never())->method('createQueryBuilder');
        $persistedUser = null;
        $repository->method('saveNewUser')->willReturnCallback(static function (User $user) use (&$persistedUser): void {
            $persistedUser = clone $user;
        });
        $hasher = $this->createStub(UserPasswordHasherInterface::class);
        $hasher->method('hashPassword')->willReturn('hashed-password');
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(EntityPreSave::class, static function (EntityPreSave $event): void {
            $user = $event->getEntity();
            if ($user instanceof User) {
                $user->setTimezone('Europe/Prague');
            }
        });
        $savedEvent = null;
        $dispatcher->addListener(EntityPostSave::class, static function (EntityPostSave $event) use (&$savedEvent): void {
            $savedEvent = $event;
        });

        $provider = new UserProvider($repository, $this->createStub(PermissionRepository::class), $dispatcher, $hasher, $this->createStub(TranslatorInterface::class));
        $user = $this->newUser();
        $result = $provider->createUser($user);

        $this->assertSame($user, $result);
        $this->assertInstanceOf(User::class, $persistedUser);
        $this->assertSame('new@example.com', $persistedUser->getEmail());
        $this->assertSame('hashed-password', $persistedUser->getPassword());
        $this->assertSame('Europe/Prague', $persistedUser->getTimezone());
        $this->assertInstanceOf(EntityPostSave::class, $savedEvent);
        $this->assertTrue($savedEvent->isNew());
        $this->assertSame($user, $savedEvent->getEntity());
    }

    public function testPostSaveListenerSeesChangesReadByPreSaveListener(): void
    {
        $hasher = $this->createStub(UserPasswordHasherInterface::class);
        $hasher->method('hashPassword')->willReturn('hashed-password');
        $dispatcher = new EventDispatcher();
        $preSaveChanges = null;
        $dispatcher->addListener(EntityPreSave::class, static function (EntityPreSave $event) use (&$preSaveChanges): void {
            $preSaveChanges = $event->getChanges();
        });
        $postSaveChanges = null;
        $dispatcher->addListener(EntityPostSave::class, static function (EntityPostSave $event) use (&$postSaveChanges): void {
            $postSaveChanges = $event->getChanges();
        });

        $provider = new UserProvider($this->createStub(UserRepository::class), $this->createStub(PermissionRepository::class), $dispatcher, $hasher, $this->createStub(TranslatorInterface::class));
        $provider->createUser($this->newUser());

        $this->assertIsArray($preSaveChanges);
        $this->assertNotEmpty($preSaveChanges);
        $this->assertSame($preSaveChanges, $postSaveChanges);
    }

    public function testCreateUserStillValidatesRequiredFields(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects($this->never())->method('saveNewUser');
        $provider = new UserProvider($repository, $this->createStub(PermissionRepository::class), new EventDispatcher(), $this->createStub(UserPasswordHasherInterface::class), $this->createStub(TranslatorInterface::class));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessageIsOrContains('mautic.integration.sso.error.no_role');
        $provider->createUser(new User());
    }

    public function testCreateUserRejectsPersistedAccount(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects($this->never())->method('saveNewUser');
        $provider = new UserProvider($repository, $this->createStub(PermissionRepository::class), new EventDispatcher(), $this->createStub(UserPasswordHasherInterface::class), $this->createStub(TranslatorInterface::class));
        $user = $this->newUser();
        new \ReflectionProperty(User::class, 'id')->setValue($user, 42);

        $this->expectException(\InvalidArgumentException::class);
        $provider->createUser($user);
    }

    public function testSaveUserStillResolvesExistingAccountForAuthenticationPlugins(): void
    {
        $repository = $this->createStub(UserRepository::class);
        $provider = $this->getMockBuilder(UserProvider::class)
            ->setConstructorArgs([$repository, $this->createStub(PermissionRepository::class), new EventDispatcher(), $this->createStub(UserPasswordHasherInterface::class), $this->createStub(TranslatorInterface::class)])
            ->onlyMethods(['loadUserByIdentifier'])
            ->getMock();
        $existingUser = $this->newUser();
        $existingUser->setPassword('existing-password');
        new \ReflectionProperty(User::class, 'id')->setValue($existingUser, 42);
        $provider->expects($this->once())->method('loadUserByIdentifier')->willReturn($existingUser);

        $result = $provider->saveUser($this->newUser());

        $this->assertSame($existingUser, $result);
        $this->assertSame('existing-password', $result->getPassword());
    }

    private function newUser(): User
    {
        $user = new User();
        $user->setUsername('new-user');
        $user->setEmail('new@example.com');
        $user->setFirstName('New');
        $user->setLastName('User');
        $user->setRole(new Role());

        return $user;
    }
}
