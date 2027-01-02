<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Functional\Controller\Api;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CoreBundle\Helper\IntHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Validator\ColumnLimits;
use Mautic\LeadBundle\Entity\LeadList;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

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
        $this->assertSame([$property], array_column($this->getResponseData()['errors'], 'details'));
        $this->assertSame([], $this->getStoredNames(Campaign::class));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideTooBigValues(): iterable
    {
        yield 'text' => [['name' => str_repeat('a', self::MAX_NAME_LENGTH + 1)], 'name'];
        yield 'number' => [['triggerMode' => 'interval', 'triggerInterval' => IntHelper::MAX_INTEGER_VALUE + 1, 'triggerIntervalUnit' => 'd'], 'triggerInterval'];
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('provideTooBigValues')]
    public function testEditWithAValueThatIsTooBigForItsColumnSavesNothing(array $values, string $property): void
    {
        $this->createCampaign();
        $campaignId = $this->getResponseData()['campaign']['id'];
        $eventId    = $this->em->getRepository(Event::class)->findOneBy(['name' => 'Event'])?->getId();

        $this->sendCampaign(Request::METHOD_PUT, "/api/campaigns/{$campaignId}/edit", 'New name', [
            ['id' => 'new1', 'name' => 'New event'],
            ['id' => (string) $eventId, 'name' => 'New event name', ...$values],
        ]);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame([$property], array_column($this->getResponseData()['errors'], 'details'));
        $this->assertSame(['Campaign'], $this->getStoredNames(Campaign::class));
        $this->assertSame(['Event'], $this->getStoredNames(Event::class));
    }

    /**
     * @param string[] $invalidProperties
     */
    #[DataProvider('provideEventIds')]
    public function testEventIdIsCheckedAsAnUnsignedNumber(int $id, array $invalidProperties): void
    {
        $event = new Event();
        $event->setName('Event');
        $this->em->getClassMetadata(Event::class)->setFieldValue($event, 'id', $id);

        $violations = self::getContainer()->get(ValidatorInterface::class)->validate($event, new ColumnLimits());

        $this->assertSame($invalidProperties, array_map(static fn (ConstraintViolationInterface $violation): string => $violation->getPropertyPath(), iterator_to_array($violations)));
    }

    /**
     * @return iterable<string, array{int, string[]}>
     */
    public static function provideEventIds(): iterable
    {
        yield 'above the signed limit' => [IntHelper::MAX_INTEGER_VALUE + 1, []];
        yield 'at the unsigned limit' => [IntHelper::MAX_UNSIGNED_INTEGER_VALUE, []];
        yield 'above the unsigned limit' => [IntHelper::MAX_UNSIGNED_INTEGER_VALUE + 1, ['id']];
        yield 'negative' => [-1, ['id']];
    }

    public function testEventWithTheLongestNameIsSaved(): void
    {
        $name = str_repeat('a', self::MAX_NAME_LENGTH);

        $this->createCampaign(['name' => $name]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertSame([$name], $this->getStoredNames(Event::class));
    }

    public function testEditSavesItsEventsAndDeletesTheOthers(): void
    {
        $this->createCampaign();
        $campaignId = $this->getResponseData()['campaign']['id'];
        $eventId    = $this->em->getRepository(Event::class)->findOneBy(['name' => 'Event'])?->getId();
        $newName    = str_repeat('b', self::MAX_NAME_LENGTH);

        $this->sendCampaign(Request::METHOD_PUT, "/api/campaigns/{$campaignId}/edit", 'New name', [['id' => (string) $eventId, 'name' => $newName]]);

        $this->assertResponseIsSuccessful();
        $this->assertSame(['New name'], $this->getStoredNames(Campaign::class));
        $this->assertSame([$newName], $this->getStoredNames(Event::class));

        $this->em->clear();
        $this->sendCampaign(Request::METHOD_PUT, "/api/campaigns/{$campaignId}/edit", 'New name', [['id' => 'new1', 'name' => 'Second event']]);

        $this->assertResponseIsSuccessful();
        $this->assertSame([$newName, 'Second event'], $this->getStoredNames(Event::class));
        $this->assertSame(0, $this->em->getRepository(Event::class)->count(['name' => $newName, 'deleted' => null]));
        $this->assertSame(1, $this->em->getRepository(Event::class)->count(['name' => 'Second event', 'deleted' => null]));
    }

    /**
     * @param array<string, mixed> $eventValues
     */
    private function createCampaign(array $eventValues = []): void
    {
        $segment = new LeadList();
        $segment->setName('Segment');
        $segment->setPublicName('Segment');
        $segment->setAlias('segment');
        $this->em->persist($segment);
        $this->em->flush();

        $this->sendCampaign(Request::METHOD_POST, '/api/campaigns/new', 'Campaign', [['id' => 'new1', ...$eventValues]]);
        $this->em->clear();
    }

    /**
     * @param array<array<string, mixed>> $events
     */
    private function sendCampaign(string $method, string $url, string $campaignName, array $events): void
    {
        $this->client->jsonRequest($method, $url, [
            'name'   => $campaignName,
            'lists'  => [['id' => $this->em->getRepository(LeadList::class)->findOneBy(['alias' => 'segment'])?->getId()]],
            'events' => array_map(static fn (array $event): array => [
                'name'        => 'Event',
                'type'        => 'lead.changepoints',
                'eventType'   => 'action',
                'order'       => 1,
                'properties'  => ['points' => 1],
                'triggerMode' => 'immediate',
                ...$event,
            ], $events),
            'canvasSettings' => [
                'nodes'       => array_map(static fn (array $event): array => ['id' => $event['id'], 'positionX' => '1', 'positionY' => '1'], $events),
                'connections' => array_map(static fn (array $event): array => ['sourceId' => 'lists', 'targetId' => $event['id'], 'anchors' => ['source' => 'leadsource', 'target' => 'top']], $events),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function getResponseData(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param class-string<Campaign|Event> $entityClass
     *
     * @return string[]
     */
    private function getStoredNames(string $entityClass): array
    {
        return $this->em->createQueryBuilder()->select('entity.name')->from($entityClass, 'entity')->getQuery()->getSingleColumnResult();
    }
}
