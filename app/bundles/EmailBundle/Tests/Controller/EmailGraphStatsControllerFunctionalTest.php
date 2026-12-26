<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\StatsBundle\StatEvents;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelEvents;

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
     * Opens a real PHP session, because the session storage of the tests never locks. This needs a process without output.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testSessionIsNotLockedWhileTheStatsAreCounted(): void
    {
        $email           = $this->createAndPersistEmail('Email A');
        $eventDispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $sessionStatuses = [];
        $eventDispatcher->addListener(KernelEvents::CONTROLLER, static function (): void {
            session_start();
        });
        $eventDispatcher->addListener(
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
        $this->assertSame('Aug 21, 2022', $this->client->getRequest()->getSession()->get('mautic.daterange.form.from'));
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
