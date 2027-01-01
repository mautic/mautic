<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadListRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

final class ListControllerRebuildIntervalTest extends MauticMysqlTestCase
{
    public function testTheFormSavesShowsAndClearsTheInterval(): void
    {
        $segmentId = $this->createSegment(null)->getId();

        $this->submitInterval($segmentId, '30');
        $this->assertSame(30, $this->getStoredInterval($segmentId));

        $crawler = $this->client->request(Request::METHOD_GET, "/s/segments/edit/{$segmentId}");
        $this->assertSame('30', $crawler->filter('#leadlist_rebuildIntervalMinutes')->attr('value'));

        $this->submitInterval($segmentId, '');
        $this->assertNull($this->getStoredInterval($segmentId));
    }

    #[DataProvider('intervalOutOfRangeProvider')]
    public function testTheFormRejectsAnIntervalOutOfRange(string $interval): void
    {
        $segmentId = $this->createSegment(60)->getId();

        $crawler = $this->submitInterval($segmentId, $interval);

        $this->assertStringContainsString('Use a rebuild interval from 15 to 1440 minutes, or leave it empty.', $crawler->text());
        $this->assertSame(60, $this->getStoredInterval($segmentId));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function intervalOutOfRangeProvider(): iterable
    {
        yield 'below the shortest' => ['14'];
        yield 'above the longest' => ['1441'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-30'];
    }

    private function createSegment(?int $intervalMinutes): LeadList
    {
        $segment = new LeadList();
        $segment->setName('Segment with interval');
        $segment->setPublicName('Segment with interval');
        $segment->setAlias('segment-with-interval');
        $segment->setRebuildIntervalMinutes($intervalMinutes);
        $this->em->persist($segment);
        $this->em->flush();
        $this->em->clear();

        return $segment;
    }

    private function submitInterval(int $segmentId, string $interval): Crawler
    {
        $crawler = $this->client->request(Request::METHOD_GET, "/s/segments/edit/{$segmentId}");
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('leadlist_buttons_apply')->form();
        $form['leadlist[rebuildIntervalMinutes]']->setValue($interval);

        return $this->client->submit($form);
    }

    private function getStoredInterval(int $segmentId): ?int
    {
        $this->em->clear();
        $segment = $this->getService(LeadListRepository::class)->getEntity($segmentId);
        $this->assertInstanceOf(LeadList::class, $segment);

        return $segment->getRebuildIntervalMinutes();
    }
}
