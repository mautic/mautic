<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatDevice;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Entity\LeadList;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EmailGraphStatsControllerFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    public function testTemplateViewAction(): void
    {
        $email = $this->createAndPersistEmail('Email A');

        $this->client->request(Request::METHOD_GET, "/s/emails-graph-stats/{$email->getId()}/0/2022-08-21/2022-09-21");
        self::assertResponseIsSuccessful();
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

    public function testDeviceChartOfTemplateEmailShowsEachCountUnderItsDevice(): void
    {
        $email = $this->createAndPersistEmail('Email D');
        $this->createOpensOnDevice($email, '', 3);
        $this->createOpensOnDevice($email, 'desktop', 1);
        $this->createOpensOnDevice($email, 'smartphone', 2);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails-graph-stats/{$email->getId()}/0/2022-08-21/2022-09-21");

        $this->assertResponseIsSuccessful();
        $chart        = json_decode($crawler->filter('canvas.horizontal-bar-chart')->text(), true, 512, JSON_THROW_ON_ERROR);
        $unknownLabel = self::getContainer()->get(TranslatorInterface::class)->trans('mautic.core.unknown');
        $this->assertEquals(
            ['desktop' => 1, 'smartphone' => 2, $unknownLabel => 3],
            array_combine($chart['labels'], $chart['datasets'][0]['data'])
        );
    }

    /**
     * Saves emails that contacts opened on a device of the given type. An empty type is a device that Mautic does not know.
     */
    private function createOpensOnDevice(Email $email, string $deviceType, int $opens): void
    {
        for ($open = 1; $open <= $opens; ++$open) {
            $contact = $this->createLead('Contact');

            $stat = new Stat();
            $stat->setEmail($email);
            $stat->setLead($contact);
            $stat->setEmailAddress('contact@example.com');
            $stat->setDateSent(new \DateTime('2022-09-01 10:00:00'));
            $stat->setIsRead(true);
            $stat->setDateRead(new \DateTime('2022-09-01 11:00:00'));
            $this->em->persist($stat);

            $device = new LeadDevice();
            $device->setLead($contact);
            $device->setDevice($deviceType);
            $device->setDateAdded(new \DateTime('2022-09-01 11:00:00'));
            $this->em->persist($device);

            $statDevice = new StatDevice();
            $statDevice->setStat($stat);
            $statDevice->setDevice($device);
            $statDevice->setDateOpened(new \DateTime('2022-09-01 11:00:00'));
            $this->em->persist($statDevice);
        }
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
