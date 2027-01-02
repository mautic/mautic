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
use Mautic\UserBundle\Entity\Permission;
use Mautic\UserBundle\Entity\Role;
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

    /**
     * @return iterable<string, array{array<string, string[]>}>
     */
    public static function provideChildren(): iterable
    {
        yield 'the request leaves them out' => [[]];
        yield 'the request sends empty lists' => [['translationChildren' => [], 'variantChildren' => []]];
        yield 'the request sends another email' => [['translationChildren' => ['other'], 'variantChildren' => ['other']]];
    }

    /**
     * A translation and a variant name their parent themselves. The response has to show the same children as the database.
     *
     * @param array<string, string[]> $children
     */
    #[DataProvider('provideChildren')]
    public function testPutLeavesTheTranslationsAndVariantsOfAnEmail(array $children): void
    {
        $emails = [];
        foreach (['parent', 'translation', 'variant', 'otherParent', 'other'] as $name) {
            $emails[$name] = new Email();
            $emails[$name]->setName($name);
            $emails[$name]->setSubject('Subject');
        }
        $emails['translation']->setTranslationParent($emails['parent']);
        $emails['variant']->setVariantParent($emails['parent']);
        $emails['other']->setTranslationParent($emails['otherParent']);
        $emails['other']->setVariantParent($emails['otherParent']);
        $emails['other']->setVariantSettings(['weight' => 10]);
        $this->saveAndClear(...array_values($emails));

        $address   = '/api/v2/emails/'.$emails['parent']->getId();
        $addresses = array_map(static fn (Email $email): string => '/api/v2/emails/'.$email->getId(), $emails);
        $this->sendPut($address, ['name' => 'New name', 'subject' => 'Subject'] + array_map(
            static fn (array $names): array => array_map(static fn (string $name): string => $addresses[$name], $names),
            $children
        ));
        $putResponse = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->client->request('GET', $address, [], [], ['HTTP_ACCEPT' => 'application/ld+json']);
        $getResponse = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        foreach (['translationChildren' => 'translation', 'variantChildren' => 'variant'] as $field => $name) {
            $this->assertCount(1, $putResponse[$field]);
            $this->assertSame($getResponse[$field], $putResponse[$field]);
            $this->assertStringContainsString($addresses[$name].'"', json_encode($putResponse[$field], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }

        $this->em->clear();
        $otherEmail = $this->em->find(Email::class, $emails['other']->getId());
        $this->assertInstanceOf(Email::class, $otherEmail);
        $this->assertSame($emails['otherParent']->getId(), $otherEmail->getTranslationParent()?->getId());
        $this->assertSame($emails['otherParent']->getId(), $otherEmail->getVariantParent()?->getId());
        $this->assertSame('New name', $this->em->find(Email::class, $emails['parent']->getId())?->getName());
    }

    /**
     * A PUT saves only its own record. The response must not show a new title that the translation did not get.
     */
    public function testPutShowsTheStoredTitleOfATranslation(): void
    {
        $page = new Page();
        $page->setTitle('Page');
        $page->setAlias('page');
        $translation = new Page();
        $translation->setTitle('Translation');
        $translation->setAlias('translation');
        $translation->setTranslationParent($page);
        $this->saveAndClear($page, $translation);

        $this->sendPut('/api/v2/pages/'.$page->getId(), [
            'title'               => 'New title',
            'alias'               => 'page',
            'translationChildren' => [['@id' => '/api/v2/pages/'.$translation->getId(), 'title' => 'New translation title']],
        ]);

        $response = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('New title', $response['title']);
        $this->assertSame(['Translation'], array_column($response['translationChildren'], 'title'));
        $this->assertSame('Translation', $this->em->find(Page::class, $translation->getId())?->getTitle());
    }

    /**
     * A new name must not delete the permissions of a role. A request that holds permissions still replaces them.
     *
     * The raw permissions always list the permissions that the role holds.
     *
     * @param array<string, mixed>    $body
     * @param array<string, string[]> $expectedRawPermissions
     */
    #[DataProvider('provideRoles')]
    public function testPutOfARoleKeepsThePermissionsThatItLeavesOut(string $format, array $body, array $expectedRawPermissions): void
    {
        $role            = new Role();
        $emailPermission = $this->createPermission('email', 'emails');
        $role->setName('Role');
        $role->setRawPermissions(['email:emails' => ['viewown'], 'page:pages' => ['viewown']]);
        $role->addPermission($emailPermission);
        $role->addPermission($this->createPermission('page', 'pages'));
        $this->saveAndClear($role);

        array_walk_recursive($body, static function (string &$value) use ($emailPermission): void {
            $value = 'email permission' === $value ? '/api/v2/permissions/'.$emailPermission->getId() : $value;
        });
        $this->sendPut('/api/v2/roles/'.$role->getId(), $body, $format);

        $storedRole = $this->em->find(Role::class, $role->getId());
        $this->assertInstanceOf(Role::class, $storedRole);
        $this->assertSame('New name', $storedRole->getName());
        $this->assertSame(array_keys($expectedRawPermissions), $storedRole->getPermissions()->map(static fn (Permission $permission): string => $permission->getBundle().':'.$permission->getName())->getValues());
        $this->assertSame($expectedRawPermissions, $storedRole->getRawPermissions());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, string[]>}>
     */
    public static function provideRoles(): iterable
    {
        $name              = ['name' => 'New name'];
        $permissions       = ['permissions' => ['data' => [['type' => 'Permission', 'id' => 'email permission']]]];
        $emailPermission   = ['email:emails' => ['viewown']];
        $storedPermissions = $emailPermission + ['page:pages' => ['viewown']];
        $rawPermissions    = ['rawPermissions' => ['page:pages' => ['full']]];

        yield 'JSON-LD without permissions' => ['application/ld+json', $name, $storedPermissions];
        yield 'JSON-LD with one permission' => ['application/ld+json', $name + ['permissions' => ['email permission']], $emailPermission];
        yield 'JSON-LD with an empty list' => ['application/ld+json', $name + ['permissions' => []], []];
        yield 'JSON-LD with only raw permissions' => ['application/ld+json', $name + $rawPermissions, $storedPermissions];
        yield 'JSON-LD with one permission and other raw permissions' => ['application/ld+json', $name + ['permissions' => ['email permission']] + $rawPermissions, $emailPermission];
        yield 'JSON:API without permissions' => ['application/vnd.api+json', ['data' => ['type' => 'Role', 'attributes' => $name]], $storedPermissions];
        yield 'JSON:API with one permission' => ['application/vnd.api+json', ['data' => ['type' => 'Role', 'attributes' => $name, 'relationships' => $permissions]], $emailPermission];
    }

    /**
     * A PUT writes the raw permissions of a role from its permissions, so its documentation must not offer them as a field to send.
     */
    public function testDocumentationOffersNoRawPermissionsForAPut(): void
    {
        $this->client->request('GET', '/api/v2/docs', [], [], ['HTTP_ACCEPT' => 'application/vnd.openapi+json']);
        $this->assertResponseIsSuccessful();
        $documentation = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $fieldsByMethod = [];
        foreach (['post' => '/api/v2/roles', 'put' => '/api/v2/roles/{id}', 'patch' => '/api/v2/roles/{id}'] as $method => $path) {
            $schema                  = current($documentation['paths'][$path][$method]['requestBody']['content'])['schema'];
            $fieldsByMethod[$method] = array_keys($documentation['components']['schemas'][basename($schema['$ref'])]['properties']);
        }

        $fieldsOfAPut = ['name', 'description', 'isAdmin', 'permissions', 'uuid'];
        $this->assertEqualsCanonicalizing($fieldsOfAPut, $fieldsByMethod['put']);
        $this->assertEqualsCanonicalizing([...$fieldsOfAPut, 'rawPermissions'], $fieldsByMethod['post']);
        $this->assertEqualsCanonicalizing([...$fieldsOfAPut, 'rawPermissions'], $fieldsByMethod['patch']);
        $this->assertStringContainsString('send permissions', (string) $documentation['paths']['/api/v2/roles/{id}']['put']['description']);
    }

    /**
     * A role can hold a permission of a plugin that is gone. Mautic has no names for its levels, so the raw permissions leave it out.
     */
    public function testPutOfARoleWithThePermissionOfARemovedPlugin(): void
    {
        $permissions = [$this->createPermission('removedplugin', 'items'), $this->createPermission('email', 'emails')];
        $role        = new Role();
        $role->setName('Role');
        $role->setRawPermissions([]);
        $role->addPermission($permissions[0]);
        $role->addPermission($permissions[1]);
        $this->saveAndClear($role);

        $this->sendPut('/api/v2/roles/'.$role->getId(), [
            'name'        => 'New name',
            'permissions' => array_map(static fn (Permission $permission): string => '/api/v2/permissions/'.$permission->getId(), $permissions),
        ]);

        $storedRole = $this->em->find(Role::class, $role->getId());
        $this->assertInstanceOf(Role::class, $storedRole);
        $this->assertCount(2, $storedRole->getPermissions());
        $this->assertSame(['email:emails' => ['viewown']], $storedRole->getRawPermissions());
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

    private function createPermission(string $bundle, string $name): Permission
    {
        $permission = new Permission();
        $permission->setBundle($bundle);
        $permission->setName($name);
        $permission->setBitwise(2);

        return $permission;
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
