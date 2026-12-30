<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\EventListener;

use GuzzleHttp\Psr7\Response;
use Mautic\CoreBundle\Test\Guzzle\ClientMockTrait;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Event\ListChangeEvent;
use Mautic\LeadBundle\EventListener\WebhookSubscriber;
use Mautic\LeadBundle\LeadEvents;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\WebhookBundle\Entity\Event;
use Mautic\WebhookBundle\Entity\EventRepository;
use Mautic\WebhookBundle\Entity\Log;
use Mautic\WebhookBundle\Entity\Webhook;
use Mautic\WebhookBundle\Entity\WebhookQueue;
use Mautic\WebhookBundle\Entity\WebhookQueueRepository;
use Mautic\WebhookBundle\Model\WebhookModel;
use Mautic\WebhookBundle\WebhookEvents;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class WebhookSubscriberFunctionalTest extends MauticMysqlTestCase
{
    use ClientMockTrait;

    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpSymfony(
            $this->configParams +
            [
                'queue_mode' => WebhookModel::COMMAND_PROCESS,
            ]
        );
        $this->truncateTables('leads', 'webhooks', 'webhook_queue', 'webhook_events');
    }

    public function testOnSegmentChange(): void
    {
        $contactRepository = $this->em->getRepository(Lead::class);
        $this->assertInstanceOf(LeadRepository::class, $contactRepository);

        /** @var ListModel $segmentModel */
        $segmentModel = self::getContainer()->get(ListModel::class);
        $this->assertInstanceOf(ListModel::class, $segmentModel);

        $webhookQueueRepository = $this->em->getRepository(WebhookQueue::class);
        $this->assertInstanceOf(WebhookQueueRepository::class, $webhookQueueRepository);

        $webhook = $this->createWebhook();

        $segment = new LeadList();
        $segment->setName('Some segment');
        $segmentModel->saveEntity($segment);

        $contacts = [new Lead()];
        $contactRepository->saveEntities($contacts);

        $this->assertFalse($webhookQueueRepository->exists($webhook->getId()));

        $segmentModel->addLead($contacts[0], $segment);

        $this->assertTrue($webhookQueueRepository->exists($webhook->getId()));

        $queueWebhook   = $webhookQueueRepository->getEntity(1);
        $decodedPayload = json_decode($queueWebhook->getPayload(), true);
        $this->assertEquals('added', $decodedPayload['action']);
    }

    /**
     * The published webhooks are read when the change is queued, so the change of one contact needs no lookup before that.
     */
    public function testSegmentChangeOfOneContactLooksUpTheWebhooksOnce(): void
    {
        $eventRepository         = self::getContainer()->get(EventRepository::class);
        $countingEventRepository = $this->createMock(EventRepository::class);
        $countingEventRepository->expects($this->once())
            ->method('getEntitiesByEventType')
            ->with(LeadEvents::LEAD_LIST_CHANGE)
            ->willReturnCallback($eventRepository->getEntitiesByEventType(...));
        self::getContainer()->set(EventRepository::class, $countingEventRepository);

        $this->createWebhook();
        $contactIds = $this->createContactIds(['one@lookup.example']);
        $segment    = $this->createSegmentFilteredByEmail('lookup.example');

        self::getContainer()->get(ListModel::class)->addLead($this->em->find(Lead::class, $contactIds[0]), $segment);

        $this->assertSame(['added' => $contactIds], $this->findQueuedContactIdsByAction());
    }

    /**
     * A segment rebuild that runs in several batches queues one webhook for every contact it adds and for every contact it removes.
     */
    public function testSegmentRebuildQueuesAWebhookForEveryContactOfEveryBatch(): void
    {
        /** @var ListModel $segmentModel */
        $segmentModel = self::getContainer()->get(ListModel::class);

        $this->createWebhook();

        $contactIds = $this->createContactIds(['one@rebuild.example', 'two@rebuild.example', 'three@rebuild.example', 'four@rebuild.example', 'five@rebuild.example']);
        $segment    = $this->createSegmentFilteredByEmail('rebuild.example');

        $this->assertSame(5, $segmentModel->rebuildListLeads($segment, 2));
        $this->assertSame(['added' => $contactIds], $this->findQueuedContactIdsByAction());

        $segment->setFilters($this->createEmailFilter('nobody.example'));

        $this->assertSame(5, $segmentModel->rebuildListLeads($segment, 2));
        $this->assertSame(['added' => $contactIds, 'removed' => $contactIds], $this->findQueuedContactIdsByAction());
    }

    /**
     * A user unpublishes one of two webhooks while a batch runs. The rest of the batch is queued for the other webhook only.
     */
    public function testWebhookUnpublishedDuringASegmentRebuildIsNotQueuedAgain(): void
    {
        /** @var ListModel $segmentModel */
        $segmentModel = self::getContainer()->get(ListModel::class);

        $unpublishedWebhook = $this->createWebhook();
        $publishedWebhook   = $this->createWebhook();
        $webhookTable       = $this->em->getClassMetadata(Webhook::class)->getTableName();

        $this->createContactIds(['one@unpublish.example', 'two@unpublish.example', 'three@unpublish.example']);
        $segment = $this->createSegmentFilteredByEmail('unpublish.example');

        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            WebhookEvents::WEBHOOK_QUEUE_ON_ADD,
            fn (): int|string => $this->connection->update($webhookTable, ['is_published' => 0], ['id' => $unpublishedWebhook->getId()])
        );

        $this->assertSame(3, $segmentModel->rebuildListLeads($segment));

        $webhookQueueRepository = $this->em->getRepository(WebhookQueue::class);
        $this->assertSame(1, $webhookQueueRepository->count(['webhook' => $unpublishedWebhook]));
        $this->assertSame(3, $webhookQueueRepository->count(['webhook' => $publishedWebhook]));
    }

    /**
     * A webhook whose endpoint answers 410 Gone during a segment rebuild is stopped and not called again for the rest of the batch, while the other webhook is called for every contact.
     */
    public function testSegmentRebuildStopsCallingAWebhookWhoseEndpointIsGone(): void
    {
        $this->setUpSymfony($this->configParams + ['queue_mode' => WebhookModel::IMMEDIATE_PROCESS]);

        /** @var ListModel $segmentModel */
        $segmentModel = self::getContainer()->get(ListModel::class);

        $goneWebhook = $this->createWebhook();
        $goneWebhook->setWebhookUrl('https://8.8.8.8/status/410');
        $goneWebhook->setUnHealthySince(new \DateTimeImmutable('-1 hour'));
        $liveWebhook = $this->createWebhook();
        $liveWebhook->setWebhookUrl('https://8.8.8.8/post');
        $this->em->flush();

        $contactIds = $this->createContactIds(['one@gone.example', 'two@gone.example', 'three@gone.example']);
        $segment    = $this->createSegmentFilteredByEmail('gone.example');

        $responseForRequest = static fn (RequestInterface $request): Response => new Response('/status/410' === $request->getUri()->getPath() ? 410 : 200);
        $this->getClientMockHandler()->append(...array_fill(0, 2 * count($contactIds), $responseForRequest));

        $this->assertSame(3, $segmentModel->rebuildListLeads($segment));

        $this->em->refresh($goneWebhook);

        $this->assertFalse($goneWebhook->getIsPublished());
        $this->assertSame([410], $this->findLoggedStatusCodes($goneWebhook));
        $this->assertSame([200, 200, 200], $this->findLoggedStatusCodes($liveWebhook));
    }

    /**
     * A contact deleted before its segment batch reaches the webhooks is skipped, and the other contacts of the batch are queued.
     */
    public function testOnSegmentBatchChangeSkipsADeletedContact(): void
    {
        $webhook        = $this->createWebhook();
        $segment        = new LeadList();
        $liveContact    = new Lead();
        $deletedContact = new Lead();
        $segment->setName('Webhook race segment');
        $segment->setPublicName('Webhook race segment');
        $segment->setAlias('webhook-race-segment');
        $this->em->persist($segment);
        $this->em->persist($liveContact);
        $this->em->persist($deletedContact);
        $this->em->flush();
        $segmentId        = (int) $segment->getId();
        $liveContactId    = $liveContact->getId();
        $deletedContactId = $deletedContact->getId();
        $this->em->clear();
        $this->connection->delete($this->em->getClassMetadata(Lead::class)->getTableName(), ['id' => $deletedContactId]);

        self::getContainer()->get(WebhookSubscriber::class)->onSegmentBatchChange(
            new ListChangeEvent([['id' => $liveContactId], ['id' => $deletedContactId]], $this->em->find(LeadList::class, $segmentId), true)
        );

        $queuedContactIds = array_map(
            fn (WebhookQueue $queuedWebhook): int => (int) json_decode((string) $queuedWebhook->getPayload(), true)['contact']['id'],
            $this->em->getRepository(WebhookQueue::class)->findBy(['webhook' => $webhook->getId()])
        );
        $this->assertSame([$liveContactId], $queuedContactIds);
    }

    /**
     * Returns the IDs of new contacts, one for each email address.
     *
     * @param string[] $emails
     *
     * @return int[]
     */
    private function createContactIds(array $emails): array
    {
        $contacts = [];
        foreach ($emails as $email) {
            $contact = new Lead();
            $contact->setEmail($email);
            $this->em->persist($contact);
            $contacts[] = $contact;
        }
        $this->em->flush();

        return array_map(static fn (Lead $contact): int => $contact->getId(), $contacts);
    }

    /**
     * Returns a new segment of the contacts whose email address contains the given text.
     */
    private function createSegmentFilteredByEmail(string $emailText): LeadList
    {
        $segment = new LeadList();
        $segment->setName('Rebuilt segment');
        $segment->setPublicName('Rebuilt segment');
        $segment->setAlias('rebuilt-segment');
        $segment->setFilters($this->createEmailFilter($emailText));
        $this->em->persist($segment);
        $this->em->flush();

        return $segment;
    }

    /**
     * Returns the segment filters for the contacts whose email address contains the given text.
     *
     * @return array<int, array<string, string|null>>
     */
    private function createEmailFilter(string $emailText): array
    {
        return [
            [
                'glue'     => 'and',
                'field'    => 'email',
                'object'   => 'lead',
                'type'     => 'email',
                'filter'   => $emailText,
                'display'  => null,
                'operator' => 'like',
            ],
        ];
    }

    /**
     * Returns the status codes logged for the webhook, oldest first.
     *
     * @return int[]
     */
    private function findLoggedStatusCodes(Webhook $webhook): array
    {
        return array_map(
            static fn (Log $log): int => (int) $log->getStatusCode(),
            $this->em->getRepository(Log::class)->findBy(['webhook' => $webhook], ['id' => 'ASC'])
        );
    }

    /**
     * Returns the contact IDs of the queued webhooks, sorted, grouped by the segment action of their payload.
     *
     * @return array<string, int[]>
     */
    private function findQueuedContactIdsByAction(): array
    {
        $contactIdsByAction = [];
        foreach ($this->em->getRepository(WebhookQueue::class)->findAll() as $queuedWebhook) {
            $payload                                  = json_decode((string) $queuedWebhook->getPayload(), true);
            $contactIdsByAction[$payload['action']][] = (int) $payload['contact']['id'];
        }

        foreach (array_keys($contactIdsByAction) as $action) {
            sort($contactIdsByAction[$action]);
        }

        return $contactIdsByAction;
    }

    private function createWebhook(): Webhook
    {
        $webhook = new Webhook();
        $event   = new Event();

        $event->setEventType('mautic.lead_list_change');
        $event->setWebhook($webhook);

        $webhook->addEvent($event);
        $webhook->setName('Webhook from a functional test');
        $webhook->setWebhookUrl('https:://whatever.url');
        $webhook->setSecret('any_secret_will_do');
        $webhook->isPublished(true);
        $webhook->setCreatedBy(1);

        $this->em->persist($event);
        $this->em->persist($webhook);
        $this->em->flush();

        return $webhook;
    }
}
