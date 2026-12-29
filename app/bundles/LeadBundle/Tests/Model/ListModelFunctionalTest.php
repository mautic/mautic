<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Model;

use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Command\SegmentCountCacheCommand;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadListRepository;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\LeadBundle\Helper\SegmentCountCacheHelper;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\UserBundle\Entity\User;

final class ListModelFunctionalTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams['update_segment_contact_count_in_background'] = 'testBackgroundCountWhileTheMembersChangeIsRepeated' === $this->name();
        parent::setUp();
    }

    public function testPublicSegmentsInContactPreferences(): void
    {
        $user           = $this->em->getRepository(User::class)->findBy([], [], 1)[0];
        $firstLeadList  = $this->createLeadList($user, 'First', true);
        $secondLeadList = $this->createLeadList($user, 'Second', false);
        $thirdLeadList  = $this->createLeadList($user, 'Third', true);
        $this->em->flush();

        /** @var LeadListRepository $repo */
        $repo  = $this->em->getRepository(LeadList::class);
        $lists = $repo->getGlobalLists();

        $this->assertCount(2, $lists);
        $this->assertArrayHasKey($firstLeadList->getId(), $lists);
        $this->assertArrayHasKey($thirdLeadList->getId(), $lists);
        $this->assertArrayNotHasKey($secondLeadList->getId(), $lists, 'Non-global lists should not be returned by the `getGlobalLists()` method.');
    }

    public function testSegmentLineChartData(): void
    {
        /** @var ListModel $segmentModel */
        $segmentModel = self::getContainer()->get(ListModel::class);

        /** @var LeadRepository $contactRepository */
        $contactRepository = $this->em->getRepository(Lead::class);

        $segment = new LeadList();
        $segment->setName('Segment A');

        $segmentModel->saveEntity($segment);

        $contacts = [new Lead(), new Lead(), new Lead(), new Lead()];

        $contactRepository->saveEntities($contacts);

        $segmentModel->addLead($contacts[0], $segment); // Emulating adding by a filter.
        $segmentModel->addLead($contacts[1], $segment); // Emulating adding by a filter.
        $segmentModel->addLead($contacts[2], $segment, true); // Manually added.
        $segmentModel->addLead($contacts[3], $segment, true); // Manually added.

        $data = $segmentModel->getSegmentContactsLineChartData(
            'd',
            new \DateTime('1 month ago', new \DateTimeZone('UTC')),
            new \DateTime('now', new \DateTimeZone('UTC')),
            null,
            ['leadlist_id' => ['value' => $segment->getId(), 'list_column_name' => 't.lead_id']]
        );

        $this->assertSame('added', strtolower($data['datasets'][0]['label']));
        $this->assertSame('removed', strtolower($data['datasets'][1]['label']));
        $this->assertSame('total', strtolower($data['datasets'][2]['label']));

        $this->assertSame(4, (int) end($data['datasets'][0]['data'])); // Added for today.
        $this->assertSame(0, (int) end($data['datasets'][1]['data'])); // Removed for today.
        $this->assertSame(4, (int) end($data['datasets'][2]['data'])); // Total for today.

        // To make this interesting, lets' remove some contacts to see what happens.
        $segmentModel->removeLead($contacts[1], $segment); // Emulating removing by a filter.
        $segmentModel->removeLead($contacts[2], $segment, true); // Manually removed.

        $data = $segmentModel->getSegmentContactsLineChartData(
            'd',
            new \DateTime('1 month ago', new \DateTimeZone('UTC')),
            new \DateTime('now', new \DateTimeZone('UTC')),
            null,
            ['leadlist_id' => ['value' => $segment->getId(), 'list_column_name' => 't.lead_id']]
        );

        $this->assertSame(4, (int) end($data['datasets'][0]['data'])); // Added for today.
        $this->assertSame(2, (int) end($data['datasets'][1]['data'])); // Removed for today.
        $this->assertSame(2, (int) end($data['datasets'][2]['data'])); // Total for today.
    }

    public function testSegmentLineChartDataWithoutFetchDataFromLeadListTable(): void
    {
        /** @var ListModel $segmentModel */
        $segmentModel = self::getContainer()->get(ListModel::class);

        /** @var LeadRepository $contactRepository */
        $contactRepository = $this->em->getRepository(Lead::class);

        $segment = new LeadList();
        $segment->setName('Segment A');

        $segmentModel->saveEntity($segment);

        $contacts = [new Lead()];

        $contactRepository->saveEntities($contacts);

        // Adding record in mautic_lead_lists_leads before 11 second from mautic_lead_event_log
        // using old code there should be double records means 2 but now it will show only 1 contact
        $segmentModel->addLead($contacts[0], $segment, true, false, 1, new \DateTime('-11 seconds', new \DateTimeZone('UTC'))); // Emulating adding by a filter.

        $data = $segmentModel->getSegmentContactsLineChartData(
            'd',
            new \DateTime('-2 days', new \DateTimeZone('UTC')),
            new \DateTime('now', new \DateTimeZone('UTC')),
            null,
            ['leadlist_id' => ['value' => $segment->getId(), 'list_column_name' => 't.lead_id']]
        );

        // using old code there should be only 1 label added but now there should be all 3 labels
        $this->assertSame('added', strtolower($data['datasets'][0]['label']));
        $this->assertSame('removed', strtolower($data['datasets'][1]['label']));
        $this->assertSame('total', strtolower($data['datasets'][2]['label']));

        $this->assertSame(1, (int) end($data['datasets'][0]['data'])); // Added for today.
        $this->assertSame(0, (int) end($data['datasets'][1]['data'])); // Removed for today.
        $this->assertSame(1, (int) end($data['datasets'][2]['data'])); // Total for today.

        // To make this interesting, lets' remove some contacts to see what happens.
        $segmentModel->removeLead($contacts[0], $segment, true);

        $data = $segmentModel->getSegmentContactsLineChartData(
            'd',
            new \DateTime('-2 days', new \DateTimeZone('UTC')),
            new \DateTime('now', new \DateTimeZone('UTC')),
            null,
            ['leadlist_id' => ['value' => $segment->getId(), 'list_column_name' => 't.lead_id']]
        );

        $this->assertSame(1, (int) end($data['datasets'][0]['data'])); // Added for today.
        $this->assertSame(1, (int) end($data['datasets'][1]['data'])); // Removed for today.
        $this->assertSame(0, (int) end($data['datasets'][2]['data'])); // Total for today.
    }

    public function testManuallyAddContactWhoWasAutomaticallyAddedToSegmentBefore(): void
    {
        /** @var ListModel $segmentModel */
        $segmentModel = self::getContainer()->get(ListModel::class);

        /** @var LeadRepository $contactRepository */
        $contactRepository = $this->em->getRepository(Lead::class);

        $segment = new LeadList();
        $segment->setName('Test Segment');
        $segmentModel->saveEntity($segment);

        $contact = new Lead();
        $contactRepository->saveEntities([$contact]);

        $segmentModel->addLead($contact, $segment, false);

        $listLead = $this->em->getRepository(ListLead::class)->findOneBy([
            'lead' => $contact,
            'list' => $segment,
        ]);
        $this->assertInstanceOf(ListLead::class, $listLead);
        $this->assertFalse($listLead->wasManuallyAdded());
        $this->assertFalse($listLead->wasManuallyRemoved());

        $segmentModel->addLead($contact, $segment, true);

        $this->em->clear();
        $listLead = $this->em->getRepository(ListLead::class)->findOneBy([
            'lead' => $contact,
            'list' => $segment,
        ]);

        $this->assertInstanceOf(ListLead::class, $listLead);
        $this->assertTrue($listLead->wasManuallyAdded());
        $this->assertFalse($listLead->wasManuallyRemoved());
    }

    /**
     * Contacts added while the segment's stored count is missing, as after a cache clear or once it expired, do not
     * become the count: the next read counts the segment's members.
     */
    public function testSegmentContactCountCountsTheMembersAfterAddsToAMissingCount(): void
    {
        /** @var ListModel $segmentModel */
        $segmentModel = self::getContainer()->get(ListModel::class);

        /** @var SegmentCountCacheHelper $segmentCountCacheHelper */
        $segmentCountCacheHelper = self::getContainer()->get(SegmentCountCacheHelper::class);

        $segment = new LeadList();
        $segment->setName('Missing count segment');
        $segmentModel->saveEntity($segment);
        $segmentId = (int) $segment->getId();

        foreach ($this->createContacts(5) as $contact) {
            $segmentModel->addLead($contact, $segment, true);
        }
        $this->assertSame(5, $segmentModel->getSegmentContactCount([$segmentId])[$segmentId]);

        $segmentCountCacheHelper->deleteSegmentContactCount($segmentId);

        foreach ($this->createContacts(2) as $contact) {
            $segmentModel->addLead($contact, $segment, true);
        }

        $this->assertSame(7, $segmentModel->getSegmentContactCount([$segmentId])[$segmentId]);
    }

    /**
     * A count stored by another request just before a contact is saved in the segment, or removed from it, does not stay.
     */
    public function testCountReadWhileTheMembersChangeDoesNotStay(): void
    {
        $segmentModel = self::getContainer()->get(ListModel::class);
        $segment      = $this->createSegment();
        $segmentId    = (int) $segment->getId();
        $contact      = $this->createContacts(1)[0];
        $countReader  = $this->createMemberListener(fn (): array => $segmentModel->getSegmentContactCount([$segmentId]));

        $this->em->getEventManager()->addEventListener([Events::prePersist, Events::preRemove], $countReader);
        $segmentModel->addLead($contact, $segment, true);
        $this->assertSame([[$segmentId => 0]], $countReader->results);
        $this->assertSame([$segmentId => 1], $segmentModel->getSegmentContactCount([$segmentId]));

        self::getContainer()->get(SegmentCountCacheHelper::class)->deleteSegmentContactCount($segmentId);
        $segmentModel->removeLead($contact, $segment, true);
        $this->assertSame([[$segmentId => 0], [$segmentId => 1]], $countReader->results);
        $this->assertSame([$segmentId => 0], $segmentModel->getSegmentContactCount([$segmentId]));
    }

    /**
     * A segment that is counted in the background just before a contact is saved in it, or removed from it, is counted once more after that.
     */
    public function testBackgroundCountWhileTheMembersChangeIsRepeated(): void
    {
        $segmentModel            = self::getContainer()->get(ListModel::class);
        $segmentCountCacheHelper = self::getContainer()->get(SegmentCountCacheHelper::class);
        $segment                 = $this->createSegment();
        $segmentId               = (int) $segment->getId();
        $contact                 = $this->createContacts(1)[0];
        $counter                 = $this->createMemberListener(fn (): string => $this->testSymfonyCommand(SegmentCountCacheCommand::COMMAND_NAME)->getDisplay());

        $this->em->getEventManager()->addEventListener([Events::prePersist, Events::preRemove], $counter);
        $segmentModel->addLead($contact, $segment, true);
        $this->assertCount(1, $counter->results);
        $this->assertTrue($segmentCountCacheHelper->hasSegmentIdForReCount($segmentId));

        $segmentModel->removeLead($contact, $segment, true);
        $this->assertCount(2, $counter->results);
        $this->assertTrue($segmentCountCacheHelper->hasSegmentIdForReCount($segmentId));
    }

    private function createSegment(): LeadList
    {
        $segment = new LeadList();
        $segment->setName('Count during a change');
        self::getContainer()->get(ListModel::class)->saveEntity($segment);

        return $segment;
    }

    /**
     * Returns a Doctrine listener that does what another request does right before a member of a segment is saved or removed, and keeps the results.
     */
    private function createMemberListener(\Closure $otherRequest): object
    {
        return new class($otherRequest) {
            /**
             * @var mixed[]
             */
            public array $results = [];

            public function __construct(
                private readonly \Closure $otherRequest,
            ) {
            }

            public function prePersist(PrePersistEventArgs $eventArgs): void
            {
                $this->runOtherRequest($eventArgs->getObject());
            }

            public function preRemove(PreRemoveEventArgs $eventArgs): void
            {
                $this->runOtherRequest($eventArgs->getObject());
            }

            private function runOtherRequest(object $entity): void
            {
                if ($entity instanceof ListLead) {
                    $this->results[] = ($this->otherRequest)();
                }
            }
        };
    }

    /**
     * Saves the given number of new contacts.
     *
     * @return Lead[] the saved contacts
     */
    private function createContacts(int $contactCount): array
    {
        $contacts = [];
        for ($contactNumber = 0; $contactNumber < $contactCount; ++$contactNumber) {
            $contacts[] = new Lead();
        }

        /** @var LeadRepository $contactRepository */
        $contactRepository = $this->em->getRepository(Lead::class);
        $contactRepository->saveEntities($contacts);

        return $contacts;
    }

    private function createLeadList(User $user, string $name, bool $isGlobal): LeadList
    {
        $leadList = new LeadList();
        $leadList->setName($name);
        $leadList->setPublicName('Public'.$name);
        $leadList->setAlias(mb_strtolower($name));
        $leadList->setCreatedBy($user);
        $leadList->setIsGlobal($isGlobal);
        $this->em->persist($leadList);

        return $leadList;
    }
}
