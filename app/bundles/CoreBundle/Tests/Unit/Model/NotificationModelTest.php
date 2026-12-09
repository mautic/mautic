<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Model;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Entity\NotificationRepository;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\Helper\UpdateHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Model\NotificationModel;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class NotificationModelTest extends TestCase
{
    public function testSetDisableUpdatesDropsCachedUpdateInformation(): void
    {
        $model = $this->createModel();
        $model->setDisableUpdates(false);

        $this->assertSame('7.1.0', $model->getUpdateInformation()['version'] ?? null);

        $model->setDisableUpdates(true);

        $this->assertSame([], $model->getUpdateInformation());
    }

    public function testSetDisableUpdatesReloadsUpdateInformationAfterDisabledRead(): void
    {
        $model = $this->createModel();
        $model->setDisableUpdates(true);

        $this->assertSame([], $model->getUpdateInformation());

        $model->setDisableUpdates(false);

        $this->assertSame('7.1.0', $model->getUpdateInformation()['version'] ?? null);
    }

    private function createModel(): NotificationModel
    {
        $role = new Role();
        $role->setIsAdmin(true);

        $user = new User();
        $user->setRole($role);

        $userHelper = $this->createStub(UserHelper::class);
        $userHelper->method('getUser')->willReturn($user);

        $updateHelper = $this->createStub(UpdateHelper::class);
        $updateHelper->method('fetchData')->willReturn(['version' => '7.1.0', 'message' => 'mautic.core.updater.update.available']);

        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack = new RequestStack([$request]);

        $model = new NotificationModel(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(CorePermissions::class),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(Translator::class),
            $userHelper,
            $this->createStub(LoggerInterface::class),
            $this->createStub(CoreParametersHelper::class),
        );
        $model->autowireNotificationModel(
            $this->createStub(PathsHelper::class),
            $updateHelper,
            $requestStack,
            $this->createStub(NotificationRepository::class),
        );

        return $model;
    }
}
