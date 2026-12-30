<?php

declare(strict_types=1);

namespace Mautic\PointBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PointBundle\Entity\Point;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class PointActionUrlHitFormTest extends MauticMysqlTestCase
{
    public function testUrlHitActionFormLoadsWithoutProperties(): void
    {
        $this->client->xmlHttpRequest(
            Request::METHOD_POST,
            '/s/ajax?action=point:getActionForm',
            ['actionType' => 'url.hit'],
            [],
            $this->createAjaxHeaders()
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_OK);

        $content = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertIsArray($content);
        $this->assertSame(1, $content['success'] ?? null);

        $html = (string) ($content['html'] ?? '');
        $this->assertStringContainsString('id="point_properties_page_url"', $html);
        $this->assertStringContainsString('id="point_properties_accumulative_time"', $html);
    }

    public function testEditingUrlHitActionKeepsExistingProperties(): void
    {
        $point = new Point();
        $point->setName('Visit pricing');
        $point->setType('url.hit');
        $point->setDelta(10);
        $point->setProperties([
            'page_url'                => 'https://example.com/pricing',
            'page_hits'               => 2,
            'accumulative_time'       => 60,
            'accumulative_time_unit'  => 'i',
            'returns_within'          => null,
            'returns_within_unit'     => 'H',
            'returns_after'           => null,
            'returns_after_unit'      => 'H',
        ]);
        $this->em->persist($point);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/points/edit/'.$point->getId());
        $this->assertResponseIsSuccessful();
        $this->assertSame('https://example.com/pricing', $crawler->filter('#point_properties_page_url')->attr('value'));
        $this->assertSame('1', $crawler->filter('#point_properties_accumulative_time')->attr('value'));
        $this->assertSame('i', $crawler->filter('#point_properties_accumulative_time_unit')->attr('value'));

        $form = $crawler->selectButton('Save')->form();
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $saved = $this->em->find(Point::class, $point->getId());
        $this->assertInstanceOf(Point::class, $saved);
        $this->assertSame('https://example.com/pricing', $saved->getProperties()['page_url'] ?? null);
        $this->assertSame(60, (int) ($saved->getProperties()['accumulative_time'] ?? 0));
        $this->assertSame('i', $saved->getProperties()['accumulative_time_unit'] ?? null);
    }
}
