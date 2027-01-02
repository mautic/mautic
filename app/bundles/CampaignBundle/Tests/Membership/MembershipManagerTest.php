<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Membership;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Lead as CampaignMember;
use Mautic\CampaignBundle\Entity\LeadRepository;
use Mautic\CampaignBundle\Membership\Action\Adder;
use Mautic\CampaignBundle\Membership\Action\Remover;
use Mautic\CampaignBundle\Membership\EventDispatcher;
use Mautic\CampaignBundle\Membership\Exception\ContactCannotBeAddedToCampaignException;
use Mautic\CampaignBundle\Membership\MembershipManager;
use Mautic\LeadBundle\Entity\Lead;
use Psr\Log\NullLogger;

final class MembershipManagerTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&Adder
     */
    private \PHPUnit\Framework\MockObject\MockObject $adder;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&Remover
     */
    private \PHPUnit\Framework\MockObject\MockObject $remover;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&EventDispatcher
     */
    private \PHPUnit\Framework\MockObject\MockObject $eventDispatcher;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&LeadRepository
     */
    private \PHPUnit\Framework\MockObject\MockObject $leadRepository;

    private NullLogger $logger;

    protected function setUp(): void
    {
        $this->adder           = $this->createMock(Adder::class);
        $this->remover         = $this->createMock(Remover::class);
        $this->eventDispatcher = $this->createMock(EventDispatcher::class);
        $this->leadRepository  = $this->createMock(LeadRepository::class);
        $this->logger          = new NullLogger();
    }

    public function testMembershipCreatedIfNotFound(): void
    {
        $contact  = new Lead();
        $campaign = new Campaign();

        $this->leadRepository->expects($this->once())
            ->method('findOneBy')
            ->willReturn(null);

        $this->adder->expects($this->once())
            ->method('createNewMembership');

        $this->eventDispatcher->expects($this->once())
            ->method('dispatchMembershipChange');

        $this->getManager()->addContact($contact, $campaign);
    }

    public function testMembershipUpdatedIfFound(): void
    {
        $contact        = new Lead();
        $campaign       = new Campaign();
        $campaignMember = new CampaignMember();
        $campaignMember->setLead($contact);
        $campaignMember->setCampaign($campaign);

        $this->leadRepository->expects($this->once())
            ->method('findOneBy')
            ->willReturn($campaignMember);

        $this->adder->expects($this->once())
            ->method('updateExistingMembership');

        $this->eventDispatcher->expects($this->once())
            ->method('dispatchMembershipChange');

        $this->getManager()->addContact($contact, $campaign);
    }

    public function testMembershipIsUpdatedWhenRemoved(): void
    {
        $contact        = new Lead();
        $campaign       = new Campaign();
        $campaignMember = new CampaignMember();
        $campaignMember->setLead($contact);
        $campaignMember->setCampaign($campaign);

        $this->leadRepository->expects($this->once())
            ->method('findOneBy')
            ->willReturn($campaignMember);

        $this->remover->expects($this->once())
            ->method('updateExistingMembership');

        $this->eventDispatcher->expects($this->once())
            ->method('dispatchMembershipChange');

        $this->getManager()->removeContact($contact, $campaign);
    }

    public function testContactsAreAddedOrUpdated(): void
    {
        $contact = new class() extends Lead {
            public function __construct(
                private readonly int $id = 1,
            ) {
            }

            public function getId(): int
            {
                return $this->id;
            }
        };
        $contact2 = new class() extends Lead {
            public function __construct(
                private readonly int $id = 2,
            ) {
            }

            public function getId(): int
            {
                return $this->id;
            }
        };

        $campaign       = new Campaign();
        $campaignMember = new CampaignMember();
        $campaignMember->setLead($contact2);
        $campaignMember->setCampaign($campaign);

        // One is found and one is not
        $this->leadRepository->expects($this->once())
            ->method('getCampaignMembers')
            ->willReturn([$contact2->getId() => $campaignMember]);

        $this->adder->expects($this->once())
            ->method('updateExistingMembership')
            ->with($campaignMember, true);

        $this->adder->expects($this->once())
            ->method('createNewMembership')
            ->with($contact, $campaign, true);

        $this->eventDispatcher->expects($this->once())
            ->method('dispatchBatchMembershipChange')
            ->with([$contact->getId() => $contact, $contact2->getId() => $contact2], $campaign, Adder::NAME);

        /** @var ArrayCollection<int, Lead> $contacts */
        $contacts = new ArrayCollection([1 => $contact, 2 => $contact2]);

        $this->getManager()->addContacts($contacts, $campaign);
    }

    public function testContactAddedByAnotherRequestFirstIsLeftOutOfTheBatch(): void
    {
        $contact = new class() extends Lead {
            public function __construct(
                private readonly int $id = 1,
            ) {
            }

            public function getId(): int
            {
                return $this->id;
            }
        };
        $contact2 = new class() extends Lead {
            public function __construct(
                private readonly int $id = 2,
            ) {
            }

            public function getId(): int
            {
                return $this->id;
            }
        };

        $campaign = new Campaign();

        $this->leadRepository->expects($this->once())
            ->method('getCampaignMembers')
            ->willReturn([]);

        $this->adder->expects($this->exactly(2))
            ->method('createNewMembership')
            ->willReturnCallback(
                function (Lead $contactToAdd) use ($contact): CampaignMember {
                    if ($contactToAdd === $contact) {
                        throw new ContactCannotBeAddedToCampaignException('Contact is already in the campaign');
                    }

                    return new CampaignMember();
                }
            );

        $this->eventDispatcher->expects($this->once())
            ->method('dispatchBatchMembershipChange')
            ->with([$contact2->getId() => $contact2], $campaign, Adder::NAME);

        /** @var ArrayCollection<int, Lead> $contacts */
        $contacts = new ArrayCollection([1 => $contact, 2 => $contact2]);

        $this->getManager()->addContacts($contacts, $campaign);

        $this->assertSame([1 => $contact, 2 => $contact2], $contacts->toArray(), 'The caller\'s contacts are left as they were.');
    }

    public function testAContactSkippedForOneCampaignIsStillAddedToTheNextOne(): void
    {
        $contact = new class() extends Lead {
            public function __construct(
                private readonly int $id = 1,
            ) {
            }

            public function getId(): int
            {
                return $this->id;
            }
        };
        $contact2 = new class() extends Lead {
            public function __construct(
                private readonly int $id = 2,
            ) {
            }

            public function getId(): int
            {
                return $this->id;
            }
        };

        $campaign       = new Campaign();
        $nextCampaign   = new Campaign();
        $campaignMember = new CampaignMember();
        $campaignMember->setLead($contact);
        $campaignMember->setCampaign($campaign);

        $this->leadRepository->expects($this->exactly(2))
            ->method('getCampaignMembers')
            ->willReturnCallback(
                fn (array $contactIds, Campaign $campaignToAddTo): array => $campaignToAddTo === $campaign ? [$contact->getId() => $campaignMember] : []
            );

        $this->adder->expects($this->once())
            ->method('updateExistingMembership')
            ->willThrowException(new ContactCannotBeAddedToCampaignException('Contacts cannot restart the campaign'));

        $contactIdsAddedToNextCampaign = [];
        $this->adder->expects($this->exactly(3))
            ->method('createNewMembership')
            ->willReturnCallback(
                function (Lead $contactToAdd, Campaign $campaignToAddTo) use ($campaign, &$contactIdsAddedToNextCampaign): CampaignMember {
                    if ($campaignToAddTo === $campaign) {
                        throw new ContactCannotBeAddedToCampaignException('Contact is already in the campaign');
                    }

                    $contactIdsAddedToNextCampaign[] = $contactToAdd->getId();

                    return new CampaignMember();
                }
            );

        $this->eventDispatcher->expects($this->once())
            ->method('dispatchBatchMembershipChange')
            ->with([$contact->getId() => $contact, $contact2->getId() => $contact2], $nextCampaign, Adder::NAME);

        /** @var ArrayCollection<int, Lead> $contacts */
        $contacts = new ArrayCollection([1 => $contact, 2 => $contact2]);

        $this->getManager()->addContacts($contacts, $campaign);
        $this->getManager()->addContacts($contacts, $nextCampaign);

        $this->assertSame([1, 2], $contactIdsAddedToNextCampaign, 'Both contacts skipped for the first campaign are added to the next one.');
    }

    public function testContactsAreRemoved(): void
    {
        $contact = new class() extends Lead {
            public function __construct(
                private readonly int $id = 1,
            ) {
            }

            public function getId(): int
            {
                return $this->id;
            }
        };
        $contact2 = new class() extends Lead {
            public function __construct(
                private readonly int $id = 2,
            ) {
            }

            public function getId(): int
            {
                return $this->id;
            }
        };

        $campaign       = new Campaign();
        $campaignMember = new CampaignMember();
        $campaignMember->setLead($contact2);
        $campaignMember->setCampaign($campaign);

        // One is found and one is not
        $this->leadRepository->expects($this->once())
            ->method('getCampaignMembers')
            ->willReturn([$contact2->getId() => $campaignMember]);

        $this->remover->expects($this->once())
            ->method('updateExistingMembership')
            ->with($campaignMember, false);

        $this->eventDispatcher->expects($this->once())
            ->method('dispatchBatchMembershipChange')
            ->with([$contact2->getId() => $contact2], $campaign, Remover::NAME);

        /** @var ArrayCollection<int, Lead> $contacts */
        $contacts = new ArrayCollection([1 => $contact, 2 => $contact2]);

        $this->getManager()->removeContacts($contacts, $campaign);
    }

    private function getManager(): MembershipManager
    {
        return new MembershipManager($this->adder, $this->remover, $this->eventDispatcher, $this->leadRepository, $this->logger);
    }
}
