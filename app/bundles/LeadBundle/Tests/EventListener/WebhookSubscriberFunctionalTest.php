<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\EventListener;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Event\ListChangeEvent;
use Mautic\LeadBundle\EventListener\WebhookSubscriber;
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
