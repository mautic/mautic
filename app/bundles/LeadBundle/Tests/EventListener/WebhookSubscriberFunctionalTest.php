<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\EventListener;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\WebhookBundle\Entity\Event;
use Mautic\WebhookBundle\Entity\Webhook;
use Mautic\WebhookBundle\Entity\WebhookQueue;
use Mautic\WebhookBundle\Entity\WebhookQueueRepository;
use Mautic\WebhookBundle\Model\WebhookModel;

final class WebhookSubscriberFunctionalTest extends MauticMysqlTestCase
{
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
     * A segment rebuild that runs in several batches queues one webhook for every contact it adds and for every contact it removes.
     */
    public function testSegmentRebuildQueuesAWebhookForEveryContactOfEveryBatch(): void
    {
        /** @var ListModel $segmentModel */
        $segmentModel = self::getContainer()->get(ListModel::class);

        $this->createWebhook();

        $contactIds = [];
        foreach (['one', 'two', 'three', 'four', 'five'] as $name) {
            $contact = new Lead();
            $contact->setEmail($name.'@rebuild.example');
            $this->em->persist($contact);
            $this->em->flush();
            $contactIds[] = $contact->getId();
        }

        $segment = new LeadList();
        $segment->setName('Rebuilt segment');
        $segment->setPublicName('Rebuilt segment');
        $segment->setAlias('rebuilt-segment');
        $segment->setFilters([
            [
                'glue'     => 'and',
                'field'    => 'email',
                'object'   => 'lead',
                'type'     => 'email',
                'filter'   => 'rebuild.example',
                'display'  => null,
                'operator' => 'like',
            ],
        ]);
        $this->em->persist($segment);
        $this->em->flush();

        $this->assertSame(5, $segmentModel->rebuildListLeads($segment, 2));
        $this->assertSame(['added' => $contactIds], $this->findQueuedContactIdsByAction());

        $this->connection->executeStatement(
            sprintf('UPDATE %s SET email = REPLACE(email, ?, ?)', $this->em->getClassMetadata(Lead::class)->getTableName()),
            ['rebuild.example', 'left.example']
        );

        $this->assertSame(5, $segmentModel->rebuildListLeads($segment, 2));
        $this->assertSame(['added' => $contactIds, 'removed' => $contactIds], $this->findQueuedContactIdsByAction());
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
