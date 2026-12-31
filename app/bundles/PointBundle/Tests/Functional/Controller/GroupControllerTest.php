<?php

declare(strict_types=1);

namespace Mautic\PointBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PointBundle\Entity\Group;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

final class GroupControllerTest extends MauticMysqlTestCase
{
    public function testLiveSearchReturnsOnlyPointGroupResults(): void
    {
        $this->em->persist((new Group())->setName('Engagement'));
        $this->em->persist((new Group())->setName('Purchases'));
        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/s/points/groups');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorCount(1, '#page-list-wrapper #list-search');
        $this->assertSelectorCount(1, '#page-list-wrapper > .page-list');

        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/points/groups?tmpl=list&search=Engagement');

        $this->assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $results  = new Crawler($response['newContent']);

        $this->assertCount(0, $results->filter('#list-search, #page-list-wrapper, .page-list'));
        $this->assertSame(['Engagement'], $results->filter('#groupTable tbody td:nth-child(2) a')->each(static fn (Crawler $group): string => $group->text()));

        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/points/groups?tmpl=list&search=Unknown');

        $this->assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $results  = new Crawler($response['newContent']);

        $this->assertCount(0, $results->filter('#list-search, #page-list-wrapper, .page-list, #groupTable'));
        $this->assertSame('No Results Found', $results->filter('.alert-warning h4')->text());
    }
}
