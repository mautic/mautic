<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Functional\Controller\Api;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CoreBundle\Helper\IntHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\LeadList;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class CampaignEventColumnLimitsTest extends MauticMysqlTestCase
{
    private const MAX_NAME_LENGTH = 191;

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('provideTooBigValues')]
    public function testEventWithAValueThatIsTooBigForItsColumnIsRejected(array $values, string $property): void
    {
        $this->createCampaign($values);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $errors = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['errors'];
        $this->assertSame([$property], array_column($errors, 'details'));
        $this->assertSame(0, $this->em->getRepository(Campaign::class)->count([]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideTooBigValues(): iterable
    {
        yield 'text' => [['name' => str_repeat('a', self::MAX_NAME_LENGTH + 1)], 'name'];
        yield 'number' => [['triggerMode' => 'interval', 'triggerInterval' => IntHelper::MAX_INTEGER_VALUE + 1, 'triggerIntervalUnit' => 'd'], 'triggerInterval'];
    }

    public function testEventWithTheLongestNameIsSaved(): void
    {
        $name = str_repeat('a', self::MAX_NAME_LENGTH);

        $this->createCampaign(['name' => $name]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertSame(1, $this->em->getRepository(Event::class)->count(['name' => $name]));
    }

    /**
     * @param array<string, mixed> $eventValues
     */
    private function createCampaign(array $eventValues): void
    {
        $segment = new LeadList();
        $segment->setName('Segment');
        $segment->setPublicName('Segment');
        $segment->setAlias('segment');
        $this->em->persist($segment);
        $this->em->flush();

        $this->client->jsonRequest(Request::METHOD_POST, '/api/campaigns/new', [
            'name'   => 'Campaign',
            'lists'  => [['id' => $segment->getId()]],
            'events' => [[
                'id'          => 'new1',
                'name'        => 'Event',
                'type'        => 'lead.changepoints',
                'eventType'   => 'action',
                'order'       => 1,
                'properties'  => ['points' => 1],
                'triggerMode' => 'immediate',
                ...$eventValues,
            ]],
            'canvasSettings' => ['nodes' => [['id' => 'new1', 'positionX' => '1', 'positionY' => '1']], 'connections' => []],
        ]);
    }
}
