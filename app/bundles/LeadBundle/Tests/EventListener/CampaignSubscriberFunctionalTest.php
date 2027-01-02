<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\EventListener;

use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\OptimisticLockException;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\Lead as CampaignLead;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\CampaignExecutionEvent;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\DataObject\LeadManipulator;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\CompanyChangeLog;
use Mautic\LeadBundle\Entity\CompanyLead;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Entity\TagRepository;
use Mautic\LeadBundle\LeadEvents;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Segment\OperatorOptions;
use Mautic\LeadBundle\Tests\Traits\LeadFieldTestTrait;
use Mautic\PointBundle\Entity\Group;
use Mautic\PointBundle\Entity\GroupContactScore;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;

final class CampaignSubscriberFunctionalTest extends MauticMysqlTestCase
{
    use LeadFieldTestTrait;

    private LeadRepository $contactRepository;

    /**
     * @var array<int, array<string, int|string>>
     */
    private array $contacts = [
        [
            'email'     => 'contact1@email.com',
            'firstname' => 'Isaac',
            'lastname'  => 'Asimov',
        ],
        [
            'email'     => 'contact2@email.com',
            'firstname' => 'Robert A.',
            'lastname'  => 'Heinlein',
            'points'    => 0,
        ],
        [
            'email'     => 'contact3@email.com',
            'firstname' => 'Arthur C.',
            'lastname'  => 'Clarke',
            'points'    => 1,
        ],
    ];

    /**
     * @var array<int, array<string, int|string>>
     */
    private array $stages = [
        [
            'name'        => 'novice',
            'weight'      => 1,
            'description' => 'This is the first stage',
            'isPublished' => 1,
        ],
        [
            'name'        => 'advanced beginner',
            'weight'      => 2,
            'description' => 'This is the second stage',
            'isPublished' => 1,
        ],
    ];

    protected function setUp(): void
    {
        // These tests create custom fields, which issues DDL and cannot be rolled back.
        $createsCustomFields = [
            'testUpdatesContactCampaignActionWithBooleanFields',
            'testUpdatesContactCampaignActionWithNumericZero',
        ];

        $this->useCleanupRollback = !in_array($this->name(), $createsCustomFields, true);

        parent::setUp();

        $this->contactRepository = self::getContainer()->get(LeadRepository::class);
    }

    protected function beforeBeginTransaction(): void
    {
        $this->truncateTables('leads', 'stages', 'campaigns', 'campaign_events');
    }

    public function testUpdateLeadAction(): void
    {
        $contacts = $this->createContacts();

        $campaign   = $this->createCampaign();

        $this->createCampaignLeads($contacts, $campaign);

        $segment = $this->createSegment();

        $listLeads = [];
        foreach ($contacts as $key => $contact) {
            if (0 === $key % 2) {
                $this->addContactToSegment($segment, $contact);
                $listLeads[] = $contact->getId();
            }
        }

        $parentEvent  = $this->createEvent($campaign,
            'Check if contact is in segment',
            'lead.segments',
            'condition',
            [
                'segments' => [$segment->getId()],
            ]
        );

        $expectedPoints = 10;

        $childEvent = $this->createEvent($campaign,
            'Update points',
            'lead.updatelead',
            'action',
            [
                'points' => $expectedPoints,
            ]
        );
        $childEvent->setDecisionPath('yes');
        $childEvent->setParent($parentEvent);

        $this->em->persist($childEvent);

        $this->em->persist($childEvent);
        $this->em->flush();

        $this->em->clear();

        // Execute the campaign.
        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        $prefix = self::getContainer()->getParameter('mautic.db_table_prefix');

        foreach ($listLeads as $contactId) {
            $points = $this->connection->fetchOne("SELECT points FROM {$prefix}leads WHERE id = :id", ['id' => $contactId]);
            $this->assertEquals($expectedPoints, $points);
        }
    }

    public function testUpdateLeadActionWhenContactHasTag(): void
    {
        $contacts = $this->createContacts();

        $campaign = $this->createCampaign();

        $this->createCampaignLeads($contacts, $campaign);

        $tag = new Tag();
        $tag->setTag('Tag One');
        $this->em->persist($tag);
        $this->em->flush();

        $parentEvent  = $this->createEvent($campaign,
            'Check if contact has tag',
            'lead.tags',
            'condition',
            [
                'tags' => [$tag->getTag()],
            ]
        );

        $expectedPoints = 10;

        $childEvent = $this->createEvent($campaign,
            'Update points',
            'lead.updatelead',
            'action',
            [
                'points' => $expectedPoints,
            ]
        );
        $childEvent->setDecisionPath('yes');
        $childEvent->setParent($parentEvent);

        $this->em->persist($childEvent);
        $this->em->flush();

        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);

        foreach ($contacts as $contact) {
            $model->setTags($contact, [$tag->getId()]);
        }

        $this->em->clear();

        // Execute the campaign.
        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        $this->em->clear();

        $prefix = self::getContainer()->getParameter('mautic.db_table_prefix');

        foreach ($contacts as $contact) {
            $points = $this->connection->fetchOne("SELECT points FROM {$prefix}leads WHERE id = :id", ['id' => $contact->getId()]);
            $this->assertEquals($expectedPoints, $points);
        }
    }

    #[DataProvider('numericTagConditionFormats')]
    public function testTagConditionRuntimeDistinguishesNamesFromLegacyIds(string $format): void
    {
        $legacy = new Tag('issue-17561-runtime-legacy');
        $this->em->persist($legacy);
        $this->em->flush();
        $legacyId = (string) $legacy->getId();
        $numeric = new Tag($legacyId);
        $this->em->persist($numeric);
        $this->em->flush();

        $legacyContact = $this->createContact('legacy-tag@example.com');
        $numericContact = $this->createContact('numeric-tag@example.com');
        $leadModel = self::getContainer()->get(LeadModel::class);
        $leadModel->setTags($legacyContact, [$legacy->getId()]);
        $leadModel->setTags($numericContact, [$numeric->getId()]);
        $legacyContactId = $legacyContact->getId();
        $numericContactId = $numericContact->getId();
        $this->em->clear();

        $properties = ['tags' => [$legacyId]];
        if ('nested' === $format) {
            $properties = ['properties' => $properties];
        } elseif ('unmarked' !== $format) {
            $properties['tags_format'] = $format;
        }
        $namesFormat = in_array($format, ['unmarked', TagRepository::CAMPAIGN_TAG_NAMES], true);
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        foreach ([$legacyContactId => !$namesFormat, $numericContactId => $namesFormat] as $contactId => $expected) {
            $contact = $this->em->find(Lead::class, $contactId);
            $this->assertInstanceOf(Lead::class, $contact);
            $this->assertSame(
                [$contactId === $legacyContactId ? $legacy->getTag() : $numeric->getTag()],
                array_values($contact->getTags()->map(static fn (Tag $tag): string => $tag->getTag())->toArray())
            );
            $execution = new CampaignExecutionEvent([
                'lead'            => $contact,
                'event'           => ['type' => 'lead.tags', 'eventType' => 'condition', 'properties' => $properties],
                'eventDetails'    => [],
                'systemTriggered' => true,
                'eventSettings'   => [],
            ], false);
            $dispatcher->dispatch($execution, LeadEvents::ON_CAMPAIGN_TRIGGER_CONDITION);
            $this->assertSame($expected, $execution->getResult());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function numericTagConditionFormats(): iterable
    {
        yield 'explicit names' => [TagRepository::CAMPAIGN_TAG_NAMES];
        yield 'historical numeric names' => ['unmarked'];
        yield 'explicit IDs' => [TagRepository::CAMPAIGN_TAG_IDS];
        yield 'legacy nested IDs' => ['nested'];
    }

    public function testLeadFieldStageValueCondition(): void
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $applicationTester = new ApplicationTester($application);

        $contacts   = $this->createContacts();
        $stageIds   = $this->createStages();
        $this->addStageToContacts($contacts, $stageIds[0]);
        $campaign   = $this->createCampaignWithStageConditionEvent($contacts);

        // Force Doctrine to re-fetch the entities otherwise the campaign won't know about any events.
        $this->em->clear();

        // Execute the campaign.
        $exitCode = $applicationTester->run(
            [
                'command'       => 'mautic:campaigns:trigger',
                '--campaign-id' => $campaign->getId(),
            ]
        );

        $this->assertSame(0, $exitCode, $applicationTester->getDisplay());
    }

    public function testIsContactInOneOfStages(): void
    {
        $contacts = $this->createContacts();
        $stageIds = $this->createStages();
        $this->addStageToContacts($contacts, $stageIds[0]);

        $args = [
            'event' => [
                'type'       => 'lead.stages',
                'properties' => [
                    'type'   => 'lead.stages',
                    'stages' => [0 => '1'],
                ],
            ],
            'eventDetails'    => [],
            'systemTriggered' => true,
            'eventSettings'   => [],
        ];

        foreach ($contacts as $contact) {
            $args['lead'] = $this->contactRepository->getEntity($contact->getId());

            $event      = new CampaignExecutionEvent($args, true);
            $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
            $result     = $dispatcher->dispatch(
                $event,
                LeadEvents::ON_CAMPAIGN_TRIGGER_CONDITION
            );

            $this->assertTrue($event->getResult());
        }
    }

    public function testLeadPointEvents(): void
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $applicationTester = new ApplicationTester($application);

        $contacts   = $this->createContacts();
        $campaign   = $this->createCampaignWithPointEvents($contacts);

        // Force Doctrine to re-fetch the entities otherwise the campaign won't know about any events.
        $this->em->clear();

        // Execute the campaign.
        $exitCode = $applicationTester->run(
            [
                'command'       => 'mautic:campaigns:trigger',
                '--campaign-id' => $campaign->getId(),
            ]
        );

        $this->assertSame(0, $exitCode, $applicationTester->getDisplay());

        /** @var Lead $contactA */
        $contactA = $this->contactRepository->getEntity($contacts[0]->getId());
        /** @var Lead $contactB */
        $contactB = $this->contactRepository->getEntity($contacts[1]->getId());
        /** @var Lead $contactC */
        $contactC = $this->contactRepository->getEntity($contacts[2]->getId());

        $this->assertEquals(0, $contactA->getPoints());
        $this->assertEquals(0, $contactB->getPoints());
        $this->assertEquals(2, $contactC->getPoints());
    }

    public function testLeadGroupPointEvents(): void
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $applicationTester = new ApplicationTester($application);

        $groupA    = $this->createGroup('A');
        $this->em->flush();

        $contacts = $this->createContacts();

        /** @var Lead $contactB */
        $contactB = $contacts[1];
        $this->addGroupContactScore($contactB, $groupA, 0);
        $this->em->persist($contactB);

        /** @var Lead $contactC */
        $contactC = $contacts[2];
        $this->addGroupContactScore($contactC, $groupA, 1);
        $this->em->persist($contactC);
        $this->em->flush();

        $campaign   = $this->createCampaignWithPointEvents($contacts, $groupA->getId());

        // Force Doctrine to re-fetch the entities otherwise the campaign won't know about any events.
        $this->em->clear();

        // Execute the campaign.
        $exitCode = $applicationTester->run(
            [
                'command'       => 'mautic:campaigns:trigger',
                '--campaign-id' => $campaign->getId(),
            ]
        );

        $this->assertSame(0, $exitCode, $applicationTester->getDisplay());

        /** @var Lead $contactA */
        $contactA = $this->contactRepository->getEntity($contacts[0]->getId());
        /** @var Lead $contactB */
        $contactB = $this->contactRepository->getEntity($contacts[1]->getId());
        /** @var Lead $contactC */
        $contactC = $this->contactRepository->getEntity($contacts[2]->getId());

        // point update action with selected group shouldn't update contact main points
        $this->assertEquals(0, $contactA->getPoints());
        $this->assertEquals(0, $contactB->getPoints());
        $this->assertEquals(1, $contactC->getPoints());

        $contactAGroupScores = $contactA->getGroupScores();
        $contactBGroupScores = $contactB->getGroupScores();
        $contactCGroupScores = $contactC->getGroupScores();

        $this->assertEmpty($contactAGroupScores);
        $this->assertNotEmpty($contactBGroupScores);
        $this->assertNotEmpty($contactCGroupScores);

        $this->assertEquals(0, $contactA->getPoints());
        $this->assertEquals(0, $contactBGroupScores->first()->getScore());
        $this->assertEquals(2, $contactCGroupScores->first()->getScore());
    }

    public function testUpdateLeadActionWithTokensInTextCustomField(): void
    {
        $application = new Application(self::$kernel);
        $application->setAutoExit(false);

        $contacts = $this->createContacts();

        $contact = $contacts[0];
        $contact->setAddress1('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaadddd');
        $this->em->persist($contact);
        $this->em->flush();

        $campaign   = $this->createCampaignWithTokens($contacts);

        $this->em->clear();

        $exitCode = $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        $this->assertSame(0, $exitCode->getStatusCode());

        $this->em->clear();

        $today = new \DateTime('today');

        /** @var Lead $contact */
        $contact = $this->contactRepository->getEntity($contacts[0]->getId());

        $positionValue = $contact->getFieldValue('position');
        $cityValue     = $contact->getFieldValue('city');
        $address1Value = $contact->getAddress1();

        $this->assertNotNull($positionValue, 'Position value should not be null');
        $this->assertNotNull($cityValue, 'City value should not be null');

        $this->assertEquals($today->format('Y-m-d H:i:s'), $positionValue);

        $expectedCityValue = 'Hello '.$today->format('Y-m-d H:i:s').' '.$this->contacts[0]['firstname'];
        $this->assertEquals($expectedCityValue, $cityValue);

        $this->assertEquals('abcdaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', $address1Value, 'Shortening too long messages did not work properly');
    }

    public function testUpdatesContactCampaignActionWithNumericZero(): void
    {
        $this->createField([
            'alias'      => 'quota',
            'label'      => 'Quota',
            'type'       => 'number',
            'properties' => ['roundmode' => 4, 'scale' => 0],
        ]);

        $contact   = $this->createContact('test_zero_'.uniqid().'@example.com');
        $contactId = $contact->getId();

        /** @var LeadModel $leadModel */
        $leadModel = $this->getContainer()->get(LeadModel::class);
        $leadModel->setFieldValues($contact, ['quota' => 5]);
        $leadModel->saveEntity($contact);
        $this->assertEquals(5, $contact->getFieldValue('quota'), 'Precondition: quota starts at 5.');

        $campaign = new Campaign();
        $campaign->setName('Test Numeric Zero Campaign');
        $this->em->persist($campaign);

        $this->addContactToCampaign($campaign, $contact);

        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName('Update contact quota');
        $event->setType('lead.updatelead');
        $event->setEventType('action');
        $event->setTriggerMode('immediate');
        $event->setProperties(['quota' => 0]);

        $campaign->addEvent(1, $event);
        $this->em->persist($campaign);
        $this->em->flush();

        $this->em->clear();

        $exitCode = $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);
        $this->assertSame(0, $exitCode->getStatusCode());

        $updated = $this->contactRepository->getEntity($contactId);
        $this->assertInstanceOf(Lead::class, $updated);

        $quota = $updated->getFieldValue('quota');
        $this->assertNotNull($quota, 'Quota must still be set, not blanked.');
        $this->assertEquals(0, $quota, 'A campaign action must be able to set a number field to 0.');
    }

    public function testUpdatesContactCampaignActionWithBooleanFields(): void
    {
        $this->createField([
            'alias' => 'bool1',
            'label' => 'Bool 1',
            'type'  => 'boolean',
        ]);
        $this->createField([
            'alias' => 'bool2',
            'label' => 'Bool 2',
            'type'  => 'boolean',
        ]);
        $this->createField([
            'alias' => 'bool3',
            'label' => 'Bool 3',
            'type'  => 'boolean',
        ]);

        $lead1      = $this->createContact('test_null_'.uniqid().'@example.com');
        $contactId1 = $lead1->getId();

        $lead2      = $this->createContact('test_false_'.uniqid().'@example.com');
        $contactId2 = $lead2->getId();

        $lead3      = $this->createContact('test_true_'.uniqid().'@example.com');
        $contactId3 = $lead3->getId();

        /** @var LeadModel $leadModel */
        $leadModel = $this->getContainer()->get(LeadModel::class);

        $leadModel->setFieldValues($lead1, [
            'bool1' => null,
            'bool2' => null,
            'bool3' => null,
        ]);
        $leadModel->saveEntity($lead1);

        $leadModel->setFieldValues($lead2, [
            'bool1' => false,
            'bool2' => false,
            'bool3' => false,
        ]);
        $leadModel->saveEntity($lead2);

        $leadModel->setFieldValues($lead3, [
            'bool1' => true,
            'bool2' => true,
            'bool3' => true,
        ]);
        $leadModel->saveEntity($lead3);

        $campaign = new Campaign();
        $campaign->setName('Test Bool Campaign');
        $this->em->persist($campaign);

        $this->addContactToCampaign($campaign, $lead1);
        $this->addContactToCampaign($campaign, $lead2);
        $this->addContactToCampaign($campaign, $lead3);

        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName('Update contact bools');
        $event->setType('lead.updatelead');
        $event->setEventType('action');
        $event->setTriggerMode('immediate');
        $event->setProperties([
            'bool1' => '', // No change
            'bool2' => 0,  // No
            'bool3' => 1,  // Yes
        ]);

        $campaign->addEvent(1, $event);
        $this->em->persist($campaign);
        $this->em->flush();

        $this->em->clear();

        $exitCode = $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);
        $this->assertSame(0, $exitCode->getStatusCode());

        $lead1 = $this->contactRepository->getEntity($contactId1);
        $lead2 = $this->contactRepository->getEntity($contactId2);
        $lead3 = $this->contactRepository->getEntity($contactId3);
        $this->assertInstanceOf(Lead::class, $lead1);

        $result1 = [
            $lead1->getFieldValue('bool1'),
            $lead1->getFieldValue('bool2'),
            $lead1->getFieldValue('bool3'),
        ];
        $this->assertInstanceOf(Lead::class, $lead2);
        $result2 = [
            $lead2->getFieldValue('bool1'),
            $lead2->getFieldValue('bool2'),
            $lead2->getFieldValue('bool3'),
        ];
        $this->assertInstanceOf(Lead::class, $lead3);
        $result3 = [
            $lead3->getFieldValue('bool1'),
            $lead3->getFieldValue('bool2'),
            $lead3->getFieldValue('bool3'),
        ];

        $this->assertNull($result1[0], 'Expected bool1 to remain null for contact 1');
        $this->assertEquals(false, $result1[1], 'Failed to update bool2 from null to false for contact 1');
        $this->assertEquals(true, $result1[2], 'Failed to update bool3 from null to true for contact 1');

        $this->assertEquals(false, $result2[0], 'Expected bool1 to remain false for contact 2');
        $this->assertEquals(false, $result2[1], 'Expected bool2 to remain false for contact 2');
        $this->assertEquals(true, $result2[2], 'Failed to update bool3 from false to true for contact 2');

        $this->assertEquals(true, $result3[0], 'Expected bool1 to remain true for contact 3');
        $this->assertEquals(false, $result3[1], 'Failed to update bool2 from true to false for contact 3');
        $this->assertEquals(true, $result3[2], 'Expected bool3 to remain true for contact 3');
    }

    /**
     * @return Lead[]
     */
    private function createContacts(): array
    {
        return [$this->createContact('contact1@email.com', 'Isaac', 'Asimov'), $this->createContact('contact2@email.com', 'Robert A.', 'Heinlein'), $this->createContact('contact3@email.com', 'Arthur C.', 'Clarke', 1)];
    }

    /**
     * @return array<int, mixed>
     */
    private function createStages(): array
    {
        foreach ($this->stages as $key => $stage) {
            $this->client->request('POST', '/api/stages/new', $stage);
            $clientResponse = $this->client->getResponse();
            $response       = json_decode($clientResponse->getContent(), true);

            $this->assertEquals(Response::HTTP_CREATED, $clientResponse->getStatusCode(), $clientResponse->getContent());

            $stages[$key] = $response['stage']['id'];
        }

        return $stages ?? [];
    }

    /**
     * @param Lead[] $contacts
     */
    private function addStageToContacts(array $contacts, int $stageId): void
    {
        foreach ($contacts as $contact) {
            $this->client->request('POST', "/api/stages/{$stageId}/contact/{$contact->getId()}/add");
            $clientResponse = $this->client->getResponse();

            $this->assertEquals(Response::HTTP_OK, $clientResponse->getStatusCode(), $clientResponse->getContent());
        }
    }

    /**
     * @throws ORMException
     * @throws OptimisticLockException
     */
    private function createCampaign(): Campaign
    {
        $campaign = new Campaign();
        $campaign->setName('Test Update contact');

        $this->em->persist($campaign);
        $this->em->flush();

        return $campaign;
    }

    /**
     * @param Lead[] $contacts
     */
    private function createCampaignLeads(array $contacts, Campaign $campaign): void
    {
        foreach ($contacts as $key => $contact) {
            $campaignLead = new CampaignLead();
            $campaignLead->setCampaign($campaign);
            $campaignLead->setLead($contact);
            $campaignLead->setDateAdded(new \DateTime());
            $this->em->persist($campaignLead);
            $campaign->addLead($key, $campaignLead);
        }

        $this->em->persist($campaign);
        $this->em->flush();
    }

    private function createSegment(): LeadList
    {
        $segment = new LeadList();
        $segment->setName('Segment 1');
        $segment->setPublicName('Segment 1');
        $segment->setAlias('alias');

        $this->em->persist($segment);

        return $segment;
    }

    private function addContactToSegment(LeadList $segment, Lead $lead): void
    {
        $listLead = new ListLead();
        $listLead->setLead($lead);
        $listLead->setList($segment);
        $listLead->setDateAdded(new \DateTime());

        $this->em->persist($listLead);
        $this->em->flush();
    }

    /**
     * @param mixed[] $properties
     */
    private function createEvent(Campaign $campaign, string $name, string $type, string $eventType, array $properties): Event
    {
        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName($name);
        $event->setType($type);
        $event->setEventType($eventType);
        $event->setTriggerMode('immediate');
        $event->setProperties($properties);

        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    private function createContact(string $email, string $firstname = '', string $lastname = '', int $points = 0): Lead
    {
        $contact = new Lead();
        $contact->setEmail($email);
        $contact->setFirstname($firstname);
        $contact->setLastname($lastname);

        if ($points) {
            $contact->setPoints($points);
        }

        $this->em->persist($contact);
        $this->em->flush();

        return $contact;
    }

    private function createGroup(
        string $name,
    ): Group {
        $group = new Group();
        $group->setName($name);
        $this->em->persist($group);

        return $group;
    }

    private function addGroupContactScore(
        Lead $lead,
        Group $group,
        int $score,
    ): void {
        $groupContactScore = new GroupContactScore();
        $groupContactScore->setContact($lead);
        $groupContactScore->setGroup($group);
        $groupContactScore->setScore($score);
        $lead->addGroupScore($groupContactScore);
    }

    /**
     * @param Lead[] $contacts
     *
     * @throws ORMException
     * @throws OptimisticLockException
     */
    private function createCampaignWithStageConditionEvent(array $contacts): Campaign
    {
        $campaign = new Campaign();
        $campaign->setName('Test Update contact');

        $this->em->persist($campaign);
        $this->em->flush();

        foreach ($contacts as $key => $contact) {
            $campaignLead = new CampaignLead();
            $campaignLead->setCampaign($campaign);
            $campaignLead->setLead($contact);
            $campaignLead->setDateAdded(new \DateTime());
            $this->em->persist($campaignLead);
            $campaign->addLead($key, $campaignLead);
        }

        $this->em->flush();

        $event1 = new Event();
        $event1->setCampaign($campaign);
        $event1->setName('Check if the contact on one of the stage(s)');
        $event1->setType('lead.stages');
        $event1->setEventType('condition');
        $event1->setTriggerMode('immediate');
        $event1->setProperties(
            [
                'canvasSettings'             => [
                    'droppedX' => '696',
                    'droppedY' => '155',
                ],
                'name'                       => 'Contact stages',
                'triggerMode'                => 'immediate',
                'triggerDate'                => null,
                'triggerInterval'            => '1',
                'triggerIntervalUnit'        => 'd',
                'triggerHour'                => '',
                'triggerRestrictedStartHour' => '',
                'triggerRestrictedStopHour'  => '',
                'order'                      => 1,
                'anchor'                     => 'leadsource',
                'properties'                 => ['stages' => [0 => '1']],
                'type'                       => 'lead.stages',
                'eventType'                  => 'condition',
                'anchorEventType'            => 'source',
                'campaignId'                 => 'mautic_28ac4b8a4758b8597e8d189fa97b245996e338bb',
                '_token'                     => 'HgysZwvH_n0uAp47CcAcsGddRnRk65t-3crOnuLx28Y',
                'buttons'                    => ['save' => ''],
                'stages'                     => [0 => '1'],
            ]
        );

        $this->em->persist($event1);
        $this->em->flush();

        $event2 = new Event();
        $event2->setCampaign($campaign);
        $event2->setName('Change contact\'s stage');
        $event2->setType('stage.change');
        $event2->setEventType('action');
        $event2->setTriggerMode('immediate');
        $event2->setProperties(
            [
                'canvasSettings'             => [
                    'droppedX' => '696',
                    'droppedY' => '155',
                ],
                'name'                       => '',
                'triggerMode'                => 'immediate',
                'triggerDate'                => null,
                'triggerInterval'            => '1',
                'triggerIntervalUnit'        => 'd',
                'triggerHour'                => '',
                'triggerRestrictedStartHour' => '',
                'triggerRestrictedStopHour'  => '',
                'order'                      => 2,
                'anchor'                     => 'bottom',
                'properties'                 => ['stage' => '2'],
                'type'                       => 'stage.change',
                'eventType'                  => 'action',
                'anchorEventType'            => 'action',
                'campaignId'                 => 'mautic_28ac4b8a4758b8597e8d189fa97b245996e338bb',
                '_token'                     => 'HgysZwvH_n0uAp47CcAcsGddRnRk65t-3crOnuLx28Y',
                'buttons'                    => ['save' => ''],
                'stage'                      => 2,
            ]
        );

        $this->em->persist($event2);
        $this->em->flush();

        $campaign->setCanvasSettings(
            [
                'nodes'       => [
                    [
                        'id'        => $event2->getId(),
                        'positionX' => '696',
                        'positionY' => '155',
                    ],
                    [
                        'id'        => $event2->getId(),
                        'positionX' => '696',
                        'positionY' => '155',
                    ],
                    [
                        'id'        => 'lists',
                        'positionX' => '796',
                        'positionY' => '50',
                    ],
                ],
                'connections' => [
                    [
                        'sourceId' => 'lists',
                        'targetId' => $event1->getId(),
                        'anchors'  => [
                            'source' => 'leadsource',
                            'target' => 'top',
                        ],
                    ],
                    [
                        'sourceId' => 'lists',
                        'targetId' => $event2->getId(),
                        'anchors'  => [
                            'source' => 'leadsource',
                            'target' => 'top',
                        ],
                    ],
                ],
            ]
        );

        $this->em->persist($campaign);
        $this->em->flush();

        return $campaign;
    }

    /**
     * Creates campaign with point condition and point change action.
     *
     * Campaign diagram:
     * -------------------
     * -   Has 1 point?  -
     * -------------------
     *         | Yes
     * -------------------
     * -   Add 1 point   -
     * -------------------
     *
     * @param Lead[]   $contacts
     * @param int|null $pointGroup optional use of point group in campaign
     *
     * @throws ORMException
     * @throws OptimisticLockException
     */
    private function createCampaignWithPointEvents(array $contacts, ?int $pointGroup = null): Campaign
    {
        $campaign = new Campaign();
        $campaign->setName('Test Update contact');

        $this->em->persist($campaign);
        $this->em->flush();

        foreach ($contacts as $key => $contact) {
            $campaignLead = new CampaignLead();
            $campaignLead->setCampaign($campaign);
            $campaignLead->setLead($contact);
            $campaignLead->setDateAdded(new \DateTime());
            $this->em->persist($campaignLead);
            $campaign->addLead($key, $campaignLead);
        }

        $this->em->flush();

        $event1 = new Event();
        $event1->setCampaign($campaign);
        $event1->setName('Check if the contact has points');
        $event1->setType('lead.points');
        $event1->setEventType('condition');
        $event1->setTriggerMode('immediate');
        $event1->setOrder(1);
        $event1->setProperties(
            [
                'canvasSettings'             => [
                    'droppedX' => '696',
                    'droppedY' => '155',
                ],
                'name'                       => 'Lead points',
                'triggerMode'                => 'immediate',
                'triggerDate'                => null,
                'triggerInterval'            => '1',
                'triggerIntervalUnit'        => 'd',
                'triggerHour'                => '',
                'triggerRestrictedStartHour' => '',
                'triggerRestrictedStopHour'  => '',
                'order'                      => 1,
                'anchor'                     => 'leadsource',
                'properties'                 => [
                    'operator'                   => 'gte',
                    'score'                      => 1,
                    'group'                      => $pointGroup,
                ],
                'type'                       => 'lead.points',
                'eventType'                  => 'condition',
                'anchorEventType'            => 'source',
                'campaignId'                 => 'mautic_28ac4b8a4758b8597e8d189fa97b245996e338bb',
                '_token'                     => 'HgysZwvH_n0uAp47CcAcsGddRnRk65t-3crOnuLx28Y',
                'buttons'                    => ['save' => ''],
                'operator'                   => 'gte',
                'score'                      => 1,
                'group'                      => $pointGroup,
            ]
        );

        $this->em->persist($event1);
        $this->em->flush();

        $event2 = new Event();
        $event2->setCampaign($campaign);
        $event2->setName('Change contact\'s points');
        $event2->setType('lead.changepoints');
        $event2->setEventType('action');
        $event2->setTriggerMode('immediate');
        $event2->setDecisionPath('yes');
        $event2->setOrder(2);
        $event2->setParent($event1);
        $event2->setProperties(
            [
                'canvasSettings'             => [
                    'droppedX' => '696',
                    'droppedY' => '300',
                ],
                'name'                       => '',
                'triggerMode'                => 'immediate',
                'triggerDate'                => null,
                'triggerInterval'            => '1',
                'triggerIntervalUnit'        => 'd',
                'triggerHour'                => '',
                'triggerRestrictedStartHour' => '',
                'triggerRestrictedStopHour'  => '',
                'anchor'                     => 'yes',
                'properties'                 => [
                    'points'                     => 1,
                    'group'                      => $pointGroup,
                ],
                'type'                       => 'lead.changepoints',
                'eventType'                  => 'action',
                'anchorEventType'            => 'condition',
                'campaignId'                 => 'mautic_28ac4b8a4758b8597e8d189fa97b245996e338bb',
                '_token'                     => 'HgysZwvH_n0uAp47CcAcsGddRnRk65t-3crOnuLx28Y',
                'buttons'                    => ['save' => ''],
                'points'                     => 1,
                'group'                      => $pointGroup,
            ]
        );

        $this->em->persist($event2);
        $this->em->flush();

        $campaign->setCanvasSettings(
            [
                'nodes'       => [
                    [
                        'id'        => $event1->getId(),
                        'positionX' => '696',
                        'positionY' => '150',
                    ],
                    [
                        'id'        => $event2->getId(),
                        'positionX' => '696',
                        'positionY' => '300',
                    ],
                    [
                        'id'        => 'lists',
                        'positionX' => '796',
                        'positionY' => '50',
                    ],
                ],
                'connections' => [
                    [
                        'sourceId' => 'lists',
                        'targetId' => $event1->getId(),
                        'anchors'  => [
                            'source' => 'leadsource',
                            'target' => 'top',
                        ],
                    ],
                    [
                        'sourceId' => $event1->getId(),
                        'targetId' => $event2->getId(),
                        'anchors'  => [
                            'source' => 'yes',
                            'target' => 'top',
                        ],
                    ],
                ],
            ]
        );

        $this->em->persist($campaign);
        $this->em->flush();

        return $campaign;
    }

    /**
     * @param Lead[] $contacts
     */
    private function createCampaignWithTokens(array $contacts): Campaign
    {
        $campaign = new Campaign();
        $campaign->setName('Test Update contact');

        $this->em->persist($campaign);
        $this->em->flush();

        foreach ($contacts as $key => $contact) {
            $campaignLead = new CampaignLead();
            $campaignLead->setCampaign($campaign);
            /** @var Lead $lead */
            $lead = $contact;
            $campaignLead->setLead($lead);
            $campaignLead->setDateAdded(new \DateTime());
            $this->em->persist($campaignLead);
            $campaign->addLead($key, $campaignLead);
        }

        $this->em->flush();

        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName('Update contact with tokens');
        $event->setType('lead.updatelead');
        $event->setEventType('action');
        $event->setTriggerMode('immediate');
        $event->setProperties(
            [
                'position'                   => '{datetime=today}',
                'city'                       => 'Hello {datetime=today} {contactfield=firstname}',
                'address1'                   => 'abcd{contactfield=address1}',
            ]
        );

        $campaign->addEvent(1, $event);

        $this->em->persist($campaign);
        $this->em->flush();

        return $campaign;
    }

    public function testManipulatorSetOnCampaignTriggerAction(): void
    {
        $campaignEvent = new Event();
        $campaign      = new Campaign();
        $campaignEvent->setCampaign($campaign);
        $lead = new Lead();
        $log  = new LeadEventLog();
        $log->setEvent($campaignEvent);

        $args = [
            'lead'            => $lead,
            'event'           => $campaignEvent,
            'eventDetails'    => null,
            'systemTriggered' => false,
            'eventSettings'   => [],
        ];

        $event           = new CampaignExecutionEvent($args, false, $log);
        $eventDispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $eventDispatcher->dispatch($event, 'mautic.lead.on_campaign_trigger_action');

        $leadManipulator = $lead->getManipulator();
        $this->assertInstanceOf(LeadManipulator::class, $leadManipulator);
        $this->assertSame('campaign', $leadManipulator->getBundleName());
        $this->assertSame('trigger-action', $leadManipulator->getObjectName());
    }

    /**
     * The points are given with a second save of the contact in the same run.
     */
    public function testUpdateCompanyBeforePointsAddsOneCompanyHistoryEntry(): void
    {
        $company = new Company();
        $company->setName('Old Corp');
        $this->em->persist($company);

        $contact        = $this->createContact('history@email.com');
        $contactCompany = new CompanyLead();
        $contactCompany->setCompany($company);
        $contactCompany->setLead($contact);
        $contactCompany->setDateAdded(new \DateTime());
        $contactCompany->setPrimary(true);
        $this->em->persist($contactCompany);

        $campaign = $this->createCampaign();
        $this->addContactToCampaign($campaign, $contact);
        $updateCompany = $this->createEvent($campaign, 'Update company', 'lead.updatecompany', 'action', ['companyname' => 'New Corp']);
        $givePoints    = $this->createEvent($campaign, 'Give points', 'lead.changepoints', 'action', ['points' => 5]);
        $givePoints->setParent($updateCompany);
        $this->em->persist($givePoints);
        $this->em->flush();
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);

        $this->assertSame(5, $this->contactRepository->getEntity($contact->getId())->getPoints());
        $this->assertSame(1, $this->em->getRepository(CompanyChangeLog::class)->count(['lead' => $contact->getId()]));
    }

    private function addContactToCampaign(Campaign $campaign, Lead $lead): void
    {
        $campaignLead = new CampaignLead();
        $campaignLead->setCampaign($campaign);
        $campaignLead->setLead($lead);
        $campaignLead->setDateAdded(new \DateTime());
        $this->em->persist($campaignLead);
        $campaign->addLead($lead->getId(), $campaignLead);
    }

    #[DataProvider('regexOperatorProvider')]
    public function testRegexOperatorOnDateFieldCondition(string $operator, string $regex, string $fieldValue, bool $expectedResult): void
    {
        $this->useCleanupRollback = false;

        // Create the custom date field
        $this->createField([
            'type'        => 'date',
            'alias'       => 'test_date',
            'label'       => 'Test Date',
            'isPublished' => true,
        ]);

        // Create a contact and set the custom field value
        $contact   = $this->createContact('john.doe@example.com');
        /** @var LeadModel $leadModel */
        $leadModel = self::getContainer()->get(LeadModel::class);
        $leadModel->setFieldValues($contact, ['test_date' => $fieldValue]);
        $leadModel->saveEntity($contact);

        $this->em->flush();
        $this->em->clear();
        $contact = $this->contactRepository->getEntity($contact->getId());

        $eventArgs = [
            'lead'  => $contact,
            'event' => [
                'type'       => 'lead.field_value',
                'eventType'  => 'condition',
                'properties' => [
                    'field'    => 'test_date',
                    'value'    => $regex,
                    'operator' => $operator,
                ],
            ],
            'eventDetails'    => [],
            'systemTriggered' => true,
            'eventSettings'   => [],
        ];

        // Required: CampaignSubscriber::onCampaignTriggerCondition only supports CampaignExecutionEvent (deprecated)
        // @phpstan-ignore-next-line new.deprecated
        $event = new CampaignExecutionEvent($eventArgs, true);

        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);

        // The test passes if no exception is thrown and the result is as expected
        $dispatcher->dispatch($event, LeadEvents::ON_CAMPAIGN_TRIGGER_CONDITION);

        $this->assertSame($expectedResult, $event->getResult(), 'Regex operator should not cause exception and should match as expected.');

        // Clean up
        /** @var FieldModel $fieldModel */
        $fieldModel = self::getContainer()->get(FieldModel::class);
        $field      = $fieldModel->getEntityByAlias('test_date');
        if ($field) {
            $fieldModel->deleteEntity($field);
        }
    }

    /**
     * @return \Iterator<int, array{string, string, string, bool}>
     */
    public static function regexOperatorProvider(): \Iterator
    {
        // [operator, regex, fieldValue, expectedResult]
        yield [OperatorOptions::REGEXP, "^\d{4}-03-24$", '2026-03-24', true];
        yield [OperatorOptions::REGEXP, "^\d{4}-12-31$", '2026-03-24', false];
        yield [OperatorOptions::REGEXP, "^\d{4}-03-\d{2}$", '2026-03-24', true];
        yield [OperatorOptions::REGEXP, "^\d{4}-12-\d{2}$", '2026-03-24', false];
        yield [OperatorOptions::NOT_REGEXP, "^\d{4}-12-31$", '2026-03-24', true];
        yield [OperatorOptions::NOT_REGEXP, "^\d{4}-03-24$", '2026-03-24', false];
        yield [OperatorOptions::NOT_REGEXP, "^\d{4}-12-\d{2}$", '2026-03-24', true];
        yield [OperatorOptions::NOT_REGEXP, "^\d{4}-03-\d{2}$", '2026-03-24', false];
    }
}
