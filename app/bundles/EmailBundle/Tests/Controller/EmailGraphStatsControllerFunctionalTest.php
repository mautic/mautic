<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Controller;

use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\StatsBundle\StatEvents;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorageFactory;

final class EmailGraphStatsControllerFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    public function testTemplateViewAction(): void
    {
        $email = $this->createAndPersistEmail('Email A');

        $this->client->request(Request::METHOD_GET, "/s/emails-graph-stats/{$email->getId()}/0/2022-08-21/2022-09-21");
        self::assertResponseIsSuccessful();
    }

    /**
     * The date range of the chart is stored before the session is closed, so the next page still has it.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testSessionIsNotLockedWhileTheStatsAreCounted(): void
    {
        $this->loginWithNativeSession();
        $email           = $this->createAndPersistEmail('Email A');
        $sessionStatuses = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            StatEvents::AGGREGATE_STAT_REQUEST,
            static function () use (&$sessionStatuses): void {
                $sessionStatuses[] = session_status();
            },
            1
        );

        $this->client->request(Request::METHOD_GET, "/s/emails-graph-stats/{$email->getId()}/0/2022-08-21/2022-09-21");

        self::assertResponseIsSuccessful();
        $this->assertNotEmpty($sessionStatuses, 'The stats should be counted');
        $this->assertNotContains(PHP_SESSION_ACTIVE, $sessionStatuses);

        $this->client->request(Request::METHOD_GET, '/s/emails');
        $this->assertSame('/s/emails', $this->client->getRequest()->getPathInfo());
        $this->assertSame('Aug 21, 2022', $this->client->getRequest()->getSession()->get('mautic.daterange.form.from'));
    }

    /**
     * The pending contacts of a segment email are counted right after the email is loaded.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testSessionIsNotLockedWhileThePendingContactsAreCounted(): void
    {
        $this->loginWithNativeSession();
        $email = $this->createAndPersistEmail('Email B', $this->createSegment('segment-B', []));
        $this->em->clear();
        $sessionReader = new class() {
            /**
             * @var int[]
             */
            public array $sessionStatuses = [];

            public function postLoad(PostLoadEventArgs $eventArgs): void
            {
                if ($eventArgs->getObject() instanceof Email) {
                    $this->sessionStatuses[] = session_status();
                }
            }
        };
        $this->em->getEventManager()->addEventListener(Events::postLoad, $sessionReader);

        $this->client->request(Request::METHOD_GET, "/s/emails-graph-stats/{$email->getId()}/0/2022-08-21/2022-09-21");

        self::assertResponseIsSuccessful();
        $this->assertNotEmpty($sessionReader->sessionStatuses, 'The email should be loaded');
        $this->assertNotContains(PHP_SESSION_ACTIVE, $sessionReader->sessionStatuses);
    }

    /**
     * A logout in another tab deletes the stored session. The end of the chart request must not store the user again.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testLogoutWhileTheStatsAreCountedStaysInEffect(): void
    {
        $sessionFile = $this->loginWithNativeSession();
        $this->assertFileExists($sessionFile);
        $email = $this->createAndPersistEmail('Email A');
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            StatEvents::AGGREGATE_STAT_REQUEST,
            static function () use ($sessionFile): void {
                (new Filesystem())->remove($sessionFile);
            },
            1
        );

        $this->client->request(Request::METHOD_GET, "/s/emails-graph-stats/{$email->getId()}/0/2022-08-21/2022-09-21");

        self::assertResponseIsSuccessful();
        $this->assertFileDoesNotExist($sessionFile);

        $this->client->request(Request::METHOD_GET, '/s/emails');
        $this->assertSame('/s/login', $this->client->getRequest()->getPathInfo());
    }

    public function testSegmentViewAction(): void
    {
        $segment = $this->createSegment('segment-B', []);
        $email   = $this->createAndPersistEmail('Email B', $segment);

        $this->client->request(Request::METHOD_GET, "/s/emails-graph-stats/{$email->getId()}/0/2022-08-21/2022-09-21");
        self::assertResponseIsSuccessful();
    }

    public function testSegmentEmailWithoutSegmentShowsNoDataInBothCharts(): void
    {
        $email = $this->createEmail('Email C');
        $email->setEmailType('list');
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails-graph-stats/{$email->getId()}/0/2022-08-21/2022-09-21");

        self::assertResponseIsSuccessful();
        $this->assertCount(2, $crawler->filter('.chart-no-data'));
    }

    /**
     * Signs the user in with a session of PHP itself, because the session storage of the tests never locks. This needs a process without output.
     *
     * @return string the file of the session
     */
    private function loginWithNativeSession(): string
    {
        $savePath = self::getContainer()->getParameter('kernel.cache_dir').'/native-sessions';
        ReflectionHelper::setValue(
            self::getContainer()->get(SessionFactoryInterface::class),
            'storageFactory',
            new NativeSessionStorageFactory([], new NativeFileSessionHandler($savePath))
        );

        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);

        return $savePath.'/sess_'.session_id();
    }

    private function createAndPersistEmail(string $name, ?LeadList $segment = null): Email
    {
        $email = $this->createEmail($name);
        if (null !== $segment) {
            $email->setEmailType('list');
            $email->addList($segment);
        }
        $this->em->persist($email);
        $this->em->flush();

        return $email;
    }
}
