<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Deduplicate;

use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\LeadBundle\Deduplicate\ContactMerger;
use Mautic\LeadBundle\Deduplicate\Exception\SameContactException;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\CompanyLead;
use Mautic\LeadBundle\Entity\CompanyLeadRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Entity\MergeRecordRepository;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\StageBundle\Entity\Stage;
use Mautic\UserBundle\Entity\User;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AllowMockObjectsWithoutExpectations]
final class ContactMergerTest extends TestCase
{
    /**
     * @var MockObject&LeadModel
     */
    private MockObject $leadModel;

    /**
     * @var MockObject&MergeRecordRepository
     */
    private MockObject $mergeRecordRepo;

    /**
     * @var MockObject&Logger
     */
    private MockObject $logger;

    /**
     * @var MockObject&CompanyLeadRepository
     */
    private MockObject $companyLeadRepo;

    /**
     * @var MockObject&LeadRepository
     */
    private MockObject $leadRepository;

    /**
     * @var MockObject&TranslatorInterface
     */
    private MockObject $translator;

    protected function setUp(): void
    {
        $this->leadModel       = $this->createMock(LeadModel::class);
        $this->leadRepository  = $this->createMock(LeadRepository::class);
        $this->mergeRecordRepo = $this->createMock(MergeRecordRepository::class);
        $this->logger          = $this->createMock(Logger::class);
        $this->companyLeadRepo = $this->createMock(CompanyLeadRepository::class);
        $this->translator      = $this->createMock(TranslatorInterface::class);

        $this->leadRepository->method('getFieldValues')->willReturn([]);
        $this->translator->method('trans')->willReturnArgument(0);
        $this->mergeRecordRepo->method('wrapInTransaction')->willReturnCallback(
            static fn (callable $callback): mixed => $callback()
        );
    }

    public function testMergeTimestamps(): void
    {
        $oldestDateTime = new \DateTime('-60 minutes');
        $latestDateTime = new \DateTime('-30 minutes');

        $winner = new Lead();
        $winner->setLastActive($oldestDateTime);
        $winner->setDateIdentified($latestDateTime);

        $loser  = new Lead();
        $loser->setLastActive($latestDateTime);
        $loser->setDateIdentified($oldestDateTime);

        $this->getMerger()->mergeTimestamps($winner, $loser);

        $this->assertEquals($latestDateTime, $winner->getLastActive());
        $this->assertEquals($oldestDateTime, $winner->getDateIdentified());

        // Test with null date identified loser
        $winner->setDateIdentified($latestDateTime);
        $loser->setDateIdentified(null);

        $this->getMerger()->mergeTimestamps($winner, $loser);

        $this->assertEquals($latestDateTime, $winner->getDateIdentified());

        // Test with null date identified winner
        $winner->setDateIdentified(null);
        $loser->setDateIdentified($latestDateTime);

        $this->getMerger()->mergeTimestamps($winner, $loser);

        $this->assertEquals($latestDateTime, $winner->getDateIdentified());
    }

    public function testMergeIpAddresses(): void
    {
        $winner = new Lead();
        $winner->addIpAddress(new IpAddress('1.2.3.4')->setIpDetails(['extra' => 'from winner']));
        $winner->addIpAddress(new IpAddress('4.3.2.1')->setIpDetails(['extra' => 'from winner']));
        $winner->addIpAddress(new IpAddress('5.6.7.8')->setIpDetails(['extra' => 'from winner']));

        $loser = new Lead();
        $loser->addIpAddress(new IpAddress('5.6.7.8')->setIpDetails(['extra' => 'from loser']));
        $loser->addIpAddress(new IpAddress('8.7.6.5')->setIpDetails(['extra' => 'from loser']));

        $this->getMerger()->mergeIpAddressHistory($winner, $loser);

        $ipAddresses = $winner->getIpAddresses();
        $this->assertCount(4, $ipAddresses);

        $ipAddressArray = $ipAddresses->toArray();

        $expectedIpAddressArray = [
            '1.2.3.4' => ['extra' => 'from winner'],
            '4.3.2.1' => ['extra' => 'from winner'],
            '5.6.7.8' => ['extra' => 'from winner'],
            '8.7.6.5' => ['extra' => 'from loser'],
        ];

        foreach ($expectedIpAddressArray as $ipAddress => $ipId) {
            $this->assertSame($ipAddress, $ipAddressArray[$ipAddress]->getIpAddress());
            $this->assertSame($ipId, $ipAddressArray[$ipAddress]->getIpDetails());
        }
    }

    public function testMergeFieldDataWithLoserAsNewlyUpdated(): void
    {
        $winner = $this->createLeadWithCoreFields(1, [
            'points' => ['value' => 10, 'type' => 'number'],
            'email'  => ['value' => 'winner@test.com', 'type' => 'email'],
        ]);
        $winner->setDateModified(new \DateTime('-30 minutes'));

        $loser = $this->createLeadWithCoreFields(2, [
            'points' => ['value' => 20, 'type' => 'number'],
            'email'  => ['value' => 'loser@test.com', 'type' => 'email'],
        ]);
        $loser->setDateModified(new \DateTime());

        $this->getMerger()->mergeFieldData($winner, $loser);

        // Loser values are newest so the loser's email should be kept; id and points are not merged
        $this->assertSame(['email' => 'loser@test.com'], $winner->getUpdatedFields());
    }

    public function testMergeFieldDataWithWinnerAsNewlyUpdated(): void
    {
        $winner = $this->createLeadWithCoreFields(1, [
            'points' => ['value' => 10, 'type' => 'number'],
            'email'  => ['value' => 'winner@test.com', 'type' => 'email'],
        ]);
        $winner->setDateModified(new \DateTime());

        $loser = $this->createLeadWithCoreFields(2, [
            'points' => ['value' => 20, 'type' => 'number'],
            'email'  => ['value' => 'loser@test.com', 'type' => 'email'],
        ]);
        $loser->setDateModified(new \DateTime('-30 minutes'));

        $this->getMerger()->mergeFieldData($winner, $loser);

        // Winner values are newest so nothing should be merged from the loser
        $this->assertSame([], $winner->getUpdatedFields());
    }

    public function testMergeFieldDataWithLoserAsNewlyCreated(): void
    {
        $winner = $this->createLeadWithCoreFields(1, [
            'points' => ['value' => 10, 'type' => 'number'],
            'email'  => ['value' => 'winner@test.com', 'type' => 'email'],
        ]);
        $winner->setDateModified(new \DateTime('-30 minutes'));

        $loser = $this->createLeadWithCoreFields(2, [
            'points' => ['value' => 20, 'type' => 'number'],
            'email'  => ['value' => 'loser@test.com', 'type' => 'email'],
        ]);
        // Loser was never modified, only created, so its date added is used as the comparison date
        $loser->setDateAdded(new \DateTime());

        $this->getMerger()->mergeFieldData($winner, $loser);

        // Loser values are newest so the loser's email should be kept; id and points are not merged
        $this->assertSame(['email' => 'loser@test.com'], $winner->getUpdatedFields());
    }

    public function testMergeFieldDataWithWinnerAsNewlyCreated(): void
    {
        $winner = $this->createLeadWithCoreFields(1, [
            'points' => ['value' => 10, 'type' => 'number'],
            'email'  => ['value' => 'winner@test.com', 'type' => 'email'],
        ]);
        // Winner was never modified, only created, so its date added is used as the comparison date
        $winner->setDateAdded(new \DateTime());

        $loser = $this->createLeadWithCoreFields(2, [
            'points' => ['value' => 20, 'type' => 'number'],
            'email'  => ['value' => 'loser@test.com', 'type' => 'email'],
        ]);
        $loser->setDateModified(new \DateTime('-30 minutes'));

        $this->getMerger()->mergeFieldData($winner, $loser);

        // Winner values are newest so nothing should be merged from the loser
        $this->assertSame([], $winner->getUpdatedFields());
    }

    /**
     * Scenario: A contact clicks on a tracked email link that goes to a tracked page.
     * The browser must contain no Mautic cookies. A new contact is created with only default values.
     * If default values from the new contact overwrite the values of the original contact then data are lost.
     */
    public function testMergeFieldDataWithDefaultValues(): void
    {
        $winner = $this->createMock(Lead::class);
        $loser  = $this->createMock(Lead::class);
        $merger = $this->getMerger();

        $winnerDateModified = new \DateTime('-30 minutes');
        $loserDateModified  = new \DateTime();

        $winner->expects($this->once())
            ->method('getProfileFields')
            ->willReturn([
                'id'      => 1,
                'email'   => 'winner@test.com',
                'consent' => 'Yes',
                'boolean' => 1,
            ]);

        $loser->expects($this->once())
            ->method('getProfileFields')
            ->willReturn([
                'id'      => 2,
                'email'   => null,
                'consent' => 'No',
                'boolean' => 0,
            ]);

        $winner->method('getDateModified')->willReturn($winnerDateModified);
        $winner->method('getId')->willReturn(1);

        $loser->method('getDateModified')->willReturn($loserDateModified);
        $loser->method('getId')->willReturn(2);
        $loser->method('isAnonymous')->willReturn(true);

        $matcher = $this->exactly(3);
        $winner->expects($matcher)
            ->method('getFieldValue')
            ->willReturnCallback(function ($parameter) use ($matcher) {
                if (1 === $matcher->numberOfInvocations()) {
                    $this->assertSame('email', $parameter);

                    return 'winner@test.com';
                }
                if (2 === $matcher->numberOfInvocations()) {
                    $this->assertSame('consent', $parameter);

                    return 'Yes';
                }
                if (3 === $matcher->numberOfInvocations()) {
                    $this->assertSame('boolean', $parameter);

                    return 1;
                }
            });

        $matcher2 = $this->exactly(3);
        $winner->expects($matcher2)
            ->method('getField')
            ->willReturnCallback(function (string $parameter) use ($matcher2): array|false {
                if (1 === $matcher2->numberOfInvocations()) {
                    $this->assertSame('email', $parameter);

                    return [
                        'id'            => 22,
                        'label'         => 'Email',
                        'alias'         => 'email',
                        'type'          => 'email',
                        'group'         => 'core',
                        'object'        => 'lead',
                        'is_fixed'      => true,
                        'default_value' => null,
                    ];
                }
                if (2 === $matcher2->numberOfInvocations()) {
                    $this->assertSame('consent', $parameter);

                    return [
                        'id'            => 44,
                        'label'         => 'Email Consent',
                        'alias'         => 'consent',
                        'type'          => 'select',
                        'group'         => 'core',
                        'object'        => 'lead',
                        'is_fixed'      => true,
                        'default_value' => 'No',
                    ];
                }
                if (3 === $matcher2->numberOfInvocations()) {
                    $this->assertSame('boolean', $parameter);

                    return [
                        'id'            => 45,
                        'label'         => 'Boolean Field',
                        'alias'         => 'boolean',
                        'type'          => 'boolean',
                        'group'         => 'core',
                        'object'        => 'lead',
                        'is_fixed'      => true,
                        'default_value' => 0,
                    ];
                }

                return false;
            });
        $matcher3 = $this->exactly(3);

        $winner->expects($matcher3)
            ->method('addUpdatedField')->willReturnCallback(function (...$parameters) use ($matcher3): void {
                if (1 === $matcher3->numberOfInvocations()) {
                    $this->assertSame('email', $parameters[0]);
                    $this->assertSame('winner@test.com', $parameters[1]);
                }
                if (2 === $matcher3->numberOfInvocations()) {
                    $this->assertSame('consent', $parameters[0]);
                    $this->assertSame('Yes', $parameters[1]);
                }
                if (3 === $matcher3->numberOfInvocations()) {
                    $this->assertSame('boolean', $parameters[0]);
                    $this->assertSame(1, $parameters[1]);
                }
            });

        $merger->mergeFieldData($winner, $loser);
    }

    public function testMergeOwners(): void
    {
        $winner = new Lead();
        $loser  = new Lead();

        $winnerOwner = new User();
        $winnerOwner->setUsername('bob');
        $winner->setOwner($winnerOwner);

        $loserOwner = new User();
        $loserOwner->setUsername('susan');
        $loser->setOwner($loserOwner);

        // Should not have been merged due to winner already having one
        $this->getMerger()->mergeOwners($winner, $loser);
        $this->assertSame($winnerOwner->getUserIdentifier(), $winner->getOwner()->getUserIdentifier());

        $winner->setOwner();
        $this->getMerger()->mergeOwners($winner, $loser);

        // Should be set to loser owner since winner owner was null
        $this->assertSame($loserOwner->getUserIdentifier(), $winner->getOwner()->getUserIdentifier());
    }

    public function testMergeStagesKeepsWinnerStageWhenBothHaveOne(): void
    {
        $winnerStage = new Stage();
        $loserStage  = new Stage();
        $winner      = new Lead()->setStage($winnerStage);
        $loser       = new Lead()->setStage($loserStage);

        $this->getMerger()->mergeStages($winner, $loser);

        $this->assertSame($winnerStage, $winner->getStage());
    }

    public function testMergeStagesInheritsLoserStageWithChangeLog(): void
    {
        $stage  = new Stage();
        $winner = new Lead();
        $loser  = new Lead()->setStage($stage);

        $this->leadModel->expects($this->once())
            ->method('addToStage')
            ->with($winner, $stage, 'mautic.lead.event.merge');

        $this->getMerger()->mergeStages($winner, $loser);
    }

    public function testMergeStagesKeepsWinnerStageWhenLoserHasNone(): void
    {
        $winnerStage = new Stage();
        $winner      = new Lead()->setStage($winnerStage);
        $loser       = new Lead();

        $this->getMerger()->mergeStages($winner, $loser);

        $this->assertSame($winnerStage, $winner->getStage());
    }

    public function testMergePoints(): void
    {
        $winner = new Lead();
        $loser  = new Lead();

        $winner->setPoints(100);
        $loser->setPoints(50);

        $this->getMerger()->mergePoints($winner, $loser);

        $this->assertEquals(150, $winner->getPoints());
    }

    public function testMergeTags(): void
    {
        $winner = new Lead();
        $loser  = new Lead();
        $loser->addTag(new Tag('loser'));
        $loser->addTag(new Tag('loser2'));

        $this->leadModel->expects($this->once())
            ->method('modifyTags')
            ->with($winner, ['loser', 'loser2'], null, false);

        $this->getMerger()->mergeTags($winner, $loser);
    }

    public function testFullMergeThrowsSameContactException(): void
    {
        $winner = new Lead();
        $winner->setId(1);

        $loser = new Lead();
        $loser->setId(1);

        $this->expectException(SameContactException::class);

        $this->getMerger()->merge($winner, $loser);
    }

    public function testFullMerge(): void
    {
        $winner = $this->createLeadWithCoreFields(1, [
            'points' => ['value' => 10, 'type' => 'number'],
            'email'  => ['value' => 'winner@test.com', 'type' => 'email'],
        ]);
        $winner->setDateModified(new \DateTime('-30 minutes'));

        $loser = $this->createLeadWithCoreFields(2, [
            'points' => ['value' => 20, 'type' => 'number'],
            'email'  => ['value' => 'loser@test.com', 'type' => 'email'],
        ]);
        $loser->setDateModified(new \DateTime());
        $loser->setPoints(100);

        $ip = new IpAddress('1.2.3..4');
        $loser->addIpAddress($ip);

        // updateMergeRecords
        $this->mergeRecordRepo->expects($this->once())
            ->method('moveMergeRecord')
            ->with(2, 1);

        // mergeStages: the winner inherits the loser's stage and records the change before it is saved
        $stage = new Stage();
        $loser->setStage($stage);
        $this->leadModel->expects($this->once())
            ->method('addToStage')
            ->with($winner, $stage, 'mautic.lead.event.merge');

        // mergeTags
        $this->leadModel->expects($this->once())
            ->method('modifyTags')
            ->with($winner, [], null, false);

        $this->getMerger()->merge($winner, $loser);

        // mergeIpAddresses: the loser's IP is moved to the winner
        $this->assertTrue($winner->getIpAddresses()->contains($ip));
        // mergeFieldData: the loser's newer email is kept
        $this->assertSame(['email' => 'loser@test.com'], $winner->getUpdatedFields());
        // mergePoints: the loser's points are added to the winner
        $this->assertSame(100, $winner->getPoints());
        // mergeOwners: neither contact had an owner so the winner stays without one
        $this->assertNotInstanceOf(User::class, $winner->getOwner());
    }

    public function testMergeFieldWithEmptyFieldData(): void
    {
        $loser  = $this->createMock(Lead::class);
        $winner = $this->createMock(Lead::class);

        $loser->expects($this->exactly(1))
            ->method('getDateModified')
            ->willReturn(new \DateTime('-10 minutes'));

        $winner->expects($this->exactly(1))
            ->method('getDateModified')
            ->willReturn(new \DateTime());

        $winner->expects($this->exactly(4))
            ->method('getId')
            ->willReturn(1);

        $loser->expects($this->once())
            ->method('getId')
            ->willReturn(2);

        $winner->expects($this->once())
            ->method('getProfileFields')
            ->willReturn([
                'email'  => 'winner@test.com',
            ]);

        $winner->expects($this->once())
            ->method('getField')
            ->with('email')
            ->willReturn(false);

        $this->logger->expects($this->once())
            ->method('info')
            ->with('CONTACT: email is not mergeable for 1 - ');

        $this->getMerger()->mergeFieldData($winner, $loser);
    }

    public function testMergeCompaniesMovesLoserCompaniesToWinner(): void
    {
        $winner = new Lead();
        $winner->setId(1);
        $loser = new Lead();
        $loser->setId(2);

        $company = $this->getCompany(11);

        $loserCompanyLead = new CompanyLead();
        $loserCompanyLead->setCompany($company);
        $loserCompanyLead->setLead($loser);
        $loserCompanyLead->setDateAdded(new \DateTime('-1 day'));
        $loserCompanyLead->setPrimary(true);

        $this->companyLeadRepo->expects($this->exactly(2))->method('findBy')
            ->willReturnMap([
                [['lead' => $loser], null, null, null, [$loserCompanyLead]],
                [['lead' => $winner], null, null, null, []],
            ]);

        $this->companyLeadRepo->expects($this->once())
            ->method('saveEntities')
            ->willReturnCallback(function (array $companyLeads, bool $new) use ($winner, $company): void {
                /** @var CompanyLead[] $companyLeads */
                $this->assertCount(1, $companyLeads);
                $this->assertSame($winner, $companyLeads[0]->getLead());
                $this->assertSame($company, $companyLeads[0]->getCompany());
                // The winner had no primary company so it inherits the loser's

                $this->assertTrue($companyLeads[0]->getPrimary());

                $this->assertFalse($new);
            });

        $this->getMerger()->mergeCompanies($winner, $loser);
    }

    public function testMergeCompaniesKeepsWinnerPrimaryCompany(): void
    {
        $winner = new Lead();
        $winner->setId(1);
        $loser = new Lead();
        $loser->setId(2);

        $winnerCompanyLead = new CompanyLead();
        $winnerCompanyLead->setCompany($this->getCompany(11));
        $winnerCompanyLead->setLead($winner);
        $winnerCompanyLead->setDateAdded(new \DateTime('-1 day'));
        $winnerCompanyLead->setPrimary(true);

        $loserCompanyLead = new CompanyLead();
        $loserCompanyLead->setCompany($this->getCompany(22));
        $loserCompanyLead->setLead($loser);
        $loserCompanyLead->setDateAdded(new \DateTime('-1 day'));
        $loserCompanyLead->setPrimary(true);

        $this->companyLeadRepo->expects($this->exactly(2))->method('findBy')
            ->willReturnMap([
                [['lead' => $loser], null, null, null, [$loserCompanyLead]],
                [['lead' => $winner], null, null, null, [$winnerCompanyLead]],
            ]);

        $this->companyLeadRepo->expects($this->once())
            ->method('saveEntities')
            ->willReturnCallback(function (array $companyLeads, bool $isNew): void {
                /** @var CompanyLead[] $companyLeads */
                $this->assertCount(1, $companyLeads);
                // The winner already has a primary company so the loser's company is added as non-primary
                $this->assertFalse((bool) $companyLeads[0]->getPrimary());

                $this->assertFalse($isNew);
            });

        $this->getMerger()->mergeCompanies($winner, $loser);
    }

    public function testMergeCompaniesSkipsCompaniesTheWinnerAlreadyHas(): void
    {
        $winner = new Lead();
        $winner->setId(1);
        $loser = new Lead();
        $loser->setId(2);

        $company = $this->getCompany(11);

        $winnerCompanyLead = new CompanyLead();
        $winnerCompanyLead->setCompany($company);
        $winnerCompanyLead->setLead($winner);
        $winnerCompanyLead->setDateAdded(new \DateTime('-1 day'));
        $winnerCompanyLead->setPrimary(true);

        $loserCompanyLead = new CompanyLead();
        $loserCompanyLead->setCompany($company);
        $loserCompanyLead->setLead($loser);
        $loserCompanyLead->setDateAdded(new \DateTime('-1 day'));

        $this->companyLeadRepo->expects($this->exactly(2))->method('findBy')
            ->willReturnMap([
                [['lead' => $loser], null, null, null, [$loserCompanyLead]],
                [['lead' => $winner], null, null, null, [$winnerCompanyLead]],
            ]);

        $this->companyLeadRepo->expects($this->never())
            ->method('saveEntities');

        $this->getMerger()->mergeCompanies($winner, $loser);
    }

    /**
     * @param array<string, array{value: mixed, type?: string, default_value?: mixed}> $fields
     */
    private function createLeadWithCoreFields(int $id, array $fields): Lead
    {
        $lead = new Lead();
        $lead->setId($id);

        $core = [];
        foreach ($fields as $alias => $definition) {
            $core[$alias] = [
                'value'         => $definition['value'],
                'alias'         => $alias,
                'type'          => $definition['type'] ?? 'text',
                'default_value' => $definition['default_value'] ?? null,
            ];
        }
        $lead->setFields(['core' => $core]);

        return $lead;
    }

    private function getCompany(int $id): Company
    {
        $company = new Company();
        ReflectionHelper::setValue($company, 'id', $id);

        return $company;
    }

    private function getMerger(): ContactMerger
    {
        return new ContactMerger(
            $this->leadModel,
            $this->mergeRecordRepo,
            $this->createStub(EventDispatcher::class),
            $this->logger,
            $this->companyLeadRepo,
            $this->leadRepository,
            $this->translator,
        );
    }
}
