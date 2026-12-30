<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional\State;

use ApiPlatform\Metadata\Put;
use Mautic\ApiBundle\State\PutProcessor;
use Mautic\ChannelBundle\Entity\Channel;
use Mautic\ChannelBundle\Entity\Message;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\DynamicContentBundle\Entity\DynamicContent;
use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\PageBundle\Entity\Page;
use Mautic\PointBundle\Entity\Group;
use Mautic\PointBundle\Entity\Trigger;
use Mautic\ProjectBundle\Entity\Project;
use Mautic\WebhookBundle\Entity\Webhook;
use Mautic\WebhookBundle\Entity\WebhookQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

final class PutProcessorTest extends MauticMysqlTestCase
{
    /**
     * A PUT clears a description that it leaves out, but not what Mautic fills or what the API can't write.
     */
    public function testPutKeepsWhatMauticFills(): void
    {
        $project = new Project();
        $project->setName('Launch');

        $page = $this->createPage();
        $page->setMetaDescription('Old description');
        $page->setRevision(7);
        $page->setDateAdded(new \DateTime('2026-01-02 03:04:05'));
        $page->setCreatedBy(2);
        $page->setCreatedByUser('Sales User');
        $page->setDateModified(new \DateTime('2026-02-03 04:05:06'));
        $page->setModifiedBy(2);
        $page->setModifiedByUser('Sales User');
        $page->addProject($project);
        $this->saveAndClear($project, $page);
        $uuid = $page->getUuid();
        $this->assertNotNull($uuid);

        $this->sendPut('/api/v2/pages/'.$page->getId(), ['title' => 'New title', 'alias' => 'page']);

        $storedPage = $this->em->find(Page::class, $page->getId());
        $this->assertInstanceOf(Page::class, $storedPage);
        $this->assertSame('New title', $storedPage->getTitle());
        $this->assertNull($storedPage->getMetaDescription());
        $this->assertSame(100, $storedPage->getHits());
        $this->assertSame(50, $storedPage->getUniqueHits());
        $this->assertSame(7, $storedPage->getRevision());
        $this->assertSame($uuid, $storedPage->getUuid());
        $this->assertSame('2026-01-02 03:04:05', $storedPage->getDateAdded()?->format('Y-m-d H:i:s'));
        $this->assertSame(2, $storedPage->getCreatedBy());
        $this->assertSame('Sales User', $storedPage->getCreatedByUser());
        $this->assertInstanceOf(\DateTimeInterface::class, $storedPage->getDateModified());
        $this->assertNotNull($storedPage->getModifiedBy());
        $this->assertNotNull($storedPage->getModifiedByUser());
        $this->assertCount(1, $storedPage->getProjects());
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('provideResetHits')]
    public function testPutSetsACounterThatTheRequestHolds(string $format, array $body): void
    {
        $page = $this->createPage();
        $this->saveAndClear($page);

        $this->sendPut('/api/v2/pages/'.$page->getId(), $body, $format);

        $storedPage = $this->em->find(Page::class, $page->getId());
        $this->assertInstanceOf(Page::class, $storedPage);
        $this->assertSame(0, $storedPage->getHits());
        $this->assertSame(50, $storedPage->getUniqueHits());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideResetHits(): iterable
    {
        $fields = ['title' => 'Page', 'alias' => 'page', 'hits' => 0];

        yield 'JSON' => ['application/json', $fields];
        yield 'JSON-LD' => ['application/ld+json', $fields];
        yield 'JSON:API' => ['application/vnd.api+json', ['data' => ['type' => 'Page', 'attributes' => $fields]]];
    }

    public function testPutReplacesTheSegmentsOfAnEmail(): void
    {
        $oldSegment = $this->createSegment('old');
        $newSegment = $this->createSegment('new');

        $email = new Email();
        $email->setName('Email');
        $email->setSubject('Subject');
        $email->setSentCount(100);
        $email->addList($oldSegment);
        $this->saveAndClear($oldSegment, $newSegment, $email);

        $this->sendPut('/api/v2/emails/'.$email->getId(), [
            'name'    => 'New name',
            'subject' => 'Subject',
            'lists'   => ['/api/v2/segments/'.$newSegment->getId()],
        ]);

        $storedEmail = $this->em->find(Email::class, $email->getId());
        $this->assertInstanceOf(Email::class, $storedEmail);
        $this->assertSame('New name', $storedEmail->getName());
        $this->assertSame(100, $storedEmail->getSentCount());
        $this->assertSame([$newSegment->getId()], $storedEmail->getLists()->map(static fn (LeadList $segment): int => (int) $segment->getId())->getValues());
    }

    public function testPutReplacesTheTagsOfAContact(): void
    {
        $oldTag  = new Tag('old');
        $newTag  = new Tag('new');
        $contact = new Lead();
        $contact->setFirstname('Ada');
        $contact->setPoints(100);
        $contact->addTag($oldTag);
        $this->saveAndClear($oldTag, $newTag, $contact);

        $this->sendPut('/api/v2/contacts/'.$contact->getId(), [
            'firstname' => 'Grace',
            'tags'      => ['new' => '/api/v2/tags/'.$newTag->getId()],
        ]);

        $storedContact = $this->em->find(Lead::class, $contact->getId());
        $this->assertInstanceOf(Lead::class, $storedContact);
        $this->assertSame('Grace', $storedContact->getFirstname());
        $this->assertSame(100, $storedContact->getPoints());
        $this->assertSame(['new'], $storedContact->getTags()->map(static fn (Tag $tag): string => (string) $tag->getTag())->getValues());
    }

    public function testPutRejectsAChannelOfAnotherMessage(): void
    {
        $message = new Message();
        $message->setName('Message');
        $otherChannel = new Channel();
        $otherMessage = $this->createMessage('Other message', $otherChannel);
        $this->saveAndClear($message, $otherMessage);

        $this->client->request(
            'PUT',
            '/api/v2/messages/'.$message->getId(),
            [],
            [],
            ['CONTENT_TYPE' => 'application/ld+json', 'HTTP_ACCEPT' => 'application/ld+json'],
            json_encode(['name' => 'New name', 'channels' => ['email' => '/api/v2/channels/'.$otherChannel->getId()]], JSON_THROW_ON_ERROR)
        );

        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->em->clear();
        $this->assertSame($otherMessage->getId(), $this->em->find(Channel::class, $otherChannel->getId())?->getMessage()->getId());
        $this->assertSame('Message', $this->em->find(Message::class, $message->getId())?->getName());
    }

    public function testPutKeepsTheChannelsThatTheRequestHolds(): void
    {
        $channel = new Channel();
        $message = $this->createMessage('Message', $channel);
        $this->saveAndClear($message);

        $this->sendPut('/api/v2/messages/'.$message->getId(), [
            'name'     => 'New name',
            'channels' => ['email' => '/api/v2/channels/'.$channel->getId()],
        ]);

        $storedChannel = $this->em->find(Channel::class, $channel->getId());
        $this->assertInstanceOf(Channel::class, $storedChannel);
        $this->assertSame($message->getId(), $storedChannel->getMessage()->getId());
        $this->assertSame('New name', $storedChannel->getMessage()->getName());
    }

    public function testPutReplacesTheTriggersOfAWebhookAndKeepsItsSecret(): void
    {
        $webhook = new Webhook();
        $webhook->setName('Webhook');
        $webhook->setWebhookUrl('https://example.com/webhook');
        $webhook->setSecret('stored-secret');
        $webhook->addTrigger('mautic.lead_post_save_new');
        $this->saveAndClear($webhook);

        $this->sendPut('/api/v2/webhooks/'.$webhook->getId(), [
            'name'       => 'New name',
            'webhookUrl' => 'https://example.com/webhook',
            'triggers'   => ['mautic.lead_post_delete'],
        ]);

        $storedWebhook = $this->em->find(Webhook::class, $webhook->getId());
        $this->assertInstanceOf(Webhook::class, $storedWebhook);
        $this->assertSame('New name', $storedWebhook->getName());
        $this->assertSame('stored-secret', $storedWebhook->getSecret());
        $this->assertSame(['mautic.lead_post_delete'], $storedWebhook->getEvents()->getKeys());
    }

    /**
     * The database deletes the queued deliveries of a trigger together with it.
     */
    public function testPutKeepsTheQueuedDeliveriesOfATriggerThatTheRequestHolds(): void
    {
        $webhook = new Webhook();
        $webhook->setName('Webhook');
        $webhook->setWebhookUrl('https://example.com/webhook');
        $webhook->setSecret('stored-secret');
        $webhook->addTrigger('mautic.lead_post_save_new');
        $webhook->addTrigger('mautic.lead_post_delete');

        $deliveries = [];
        foreach ($webhook->getEvents() as $event) {
            $delivery = new WebhookQueue();
            $delivery->setWebhook($webhook);
            $delivery->setEvent($event);
            $delivery->setDateAdded(new \DateTime());
            $delivery->setPayload('{}');
            $deliveries[$event->getEventType()] = $delivery;
        }
        $this->saveAndClear($webhook, ...array_values($deliveries));

        $this->sendPut('/api/v2/webhooks/'.$webhook->getId(), [
            'name'       => 'Webhook',
            'webhookUrl' => 'https://example.com/webhook',
            'triggers'   => ['mautic.lead_post_save_new', 'mautic.lead_post_save_update'],
        ]);

        $storedWebhook = $this->em->find(Webhook::class, $webhook->getId());
        $this->assertInstanceOf(Webhook::class, $storedWebhook);
        $this->assertEqualsCanonicalizing(['mautic.lead_post_save_new', 'mautic.lead_post_save_update'], $storedWebhook->getEvents()->getKeys());
        $this->assertInstanceOf(WebhookQueue::class, $this->em->find(WebhookQueue::class, $deliveries['mautic.lead_post_save_new']->getId()));
        $this->assertNotInstanceOf(WebhookQueue::class, $this->em->find(WebhookQueue::class, $deliveries['mautic.lead_post_delete']->getId()));
    }

    public function testPutKeepsAValueWhenTheSetterDoesNotTakeNull(): void
    {
        $group = new Group();
        $group->setName('Group');

        $trigger = new Trigger();
        $trigger->setName('Trigger');
        $trigger->setGroup($group);
        $this->saveAndClear($group, $trigger);

        $this->sendPut('/api/v2/triggers/'.$trigger->getId(), ['name' => 'New name']);

        $storedTrigger = $this->em->find(Trigger::class, $trigger->getId());
        $this->assertInstanceOf(Trigger::class, $storedTrigger);
        $this->assertSame('New name', $storedTrigger->getName());
        $this->assertSame($group->getId(), $storedTrigger->getGroup()?->getId());
    }

    /**
     * A processor that runs before can fill a field that the API can't write.
     */
    public function testPutSavesAValueThatAnotherProcessorSet(): void
    {
        $dynamicContent = new DynamicContent();
        $dynamicContent->setName('Dynamic content');
        $dynamicContent->setSentCount(100);
        $dynamicContent->setCreatedByUser('Sales User');
        $this->saveAndClear($dynamicContent);

        $incoming = new DynamicContent();
        $incoming->setName('New name');
        $incoming->setSentCount(5);

        $operation = new Put(
            normalizationContext: ['groups' => ['dynamicContent:read']],
            denormalizationContext: ['groups' => ['dynamicContent:write']],
        );
        self::getContainer()->get(PutProcessor::class)->process($incoming, $operation, ['id' => $dynamicContent->getId()]);
        $this->em->clear();

        $storedDynamicContent = $this->em->find(DynamicContent::class, $dynamicContent->getId());
        $this->assertInstanceOf(DynamicContent::class, $storedDynamicContent);
        $this->assertSame('New name', $storedDynamicContent->getName());
        $this->assertSame(5, $storedDynamicContent->getSentCount());
        $this->assertSame('Sales User', $storedDynamicContent->getCreatedByUser());
    }

    private function createPage(): Page
    {
        $page = new Page();
        $page->setTitle('Page');
        $page->setAlias('page');
        $page->setHits(100);
        $page->setUniqueHits(50);

        return $page;
    }

    private function createMessage(string $name, Channel $emailChannel): Message
    {
        $emailChannel->setChannel('email');

        $message = new Message();
        $message->setName($name);
        $message->addChannel($emailChannel);

        return $message;
    }

    private function createSegment(string $name): LeadList
    {
        $segment = new LeadList();
        $segment->setName($name);
        $segment->setPublicName($name);
        $segment->setAlias($name);

        return $segment;
    }

    /**
     * Save the entities and forget them, so that the request and the checks read the database.
     */
    private function saveAndClear(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->em->persist($entity);
        }

        $this->em->flush();
        $this->em->clear();
    }

    /**
     * @param array<string, mixed> $body
     */
    private function sendPut(string $uri, array $body, string $format = 'application/ld+json'): void
    {
        $this->client->request(
            'PUT',
            $uri,
            [],
            [],
            ['CONTENT_TYPE' => $format, 'HTTP_ACCEPT' => $format],
            json_encode($body, JSON_THROW_ON_ERROR)
        );

        $this->assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $this->em->clear();
    }
}
