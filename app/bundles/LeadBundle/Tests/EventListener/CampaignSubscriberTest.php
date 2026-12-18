<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\EventListener;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\ConditionEvent;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\AbstractEventAccessor;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\ActionAccessor;
use Mautic\CampaignBundle\Model\CampaignModel;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\CompanyLeadRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDeviceRepository;
use Mautic\LeadBundle\Entity\LeadFieldRepository;
use Mautic\LeadBundle\Entity\LeadListRepository;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Entity\TagRepository;
use Mautic\LeadBundle\EventListener\CampaignSubscriber;
use Mautic\LeadBundle\Helper\IdentifyCompanyHelper;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Provider\FilterOperatorProvider;
use Mautic\PointBundle\Entity\GroupContactScoreRepository;
use Mautic\PointBundle\Model\PointGroupModel;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AllowMockObjectsWithoutExpectations]
final class CampaignSubscriberTest extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $configFrom = [
        'id'          => 111,
        'companyname' => 'Mautic',
        'companemail' => 'mautic@mautic.com',
    ];

    /**
     * @var array<string, string>
     */
    private array $configTo = [
        'id'          => '112',
        'companyname' => 'Mautic2',
        'companemail' => 'mautic@mauticsecond.com',
    ];

    /**
     * @return \Iterator<int, array<string, (array<int, string>|bool|int|null)>>
     */
    public static function provideFormDNC(): \Iterator
    {
        yield [
            'reason'   => 1,
            'channels' => ['email'],
            'expected' => true,
            'dncLead'  => 1,
        ];
        yield [
            'reason'   => 2,
            'channels' => ['email'],
            'expected' => false,
            'dncLead'  => 1,
        ];
        yield [
            'reason'   => 3,
            'channels' => ['email'],
            'expected' => false,
            'dncLead'  => 1,
        ];
        yield [
            'reason'   => 2,
            'channels' => ['email'],
            'expected' => true,
            'dncLead'  => 2,
        ];
        yield [
            'reason'   => null,
            'channels' => ['email'],
            'expected' => true,
            'dncLead'  => 2,
        ];
        yield [
            'reason'   => null,
            'channels' => ['email'],
            'expected' => false,
            'dncLead'  => 0,
        ];
    }

    /**
     * @var array<string, string>
     */
    private array $configPageHit = [
        'startDate'         => '2022-06-08 12:45:22.0',
        'endDate'           => '2023-06-08 12:45:22.0',
        'page'              => '1',
        'page_url'          => '',
        'accumulative_time' => '5',
    ];

    /**
     * @var array<string, string>
     */
    private array $configUrlPageHit = [
        'startDate'         => '',
        'endDate'           => '',
        'page'              => '',
        'page_url'          => 'https://example.com',
        'accumulative_time' => '5',
    ];

    /**
     * @var array<string, string>
     */
    private array $configUrlPageHitWithoutSpentTime = [
        'startDate'         => '',
        'endDate'           => '',
        'page'              => '',
        'page_url'          => 'https://example.com',
        'accumulative_time' => '',
    ];

    /**
     * @var MockObject&LeadModel
     */
    private MockObject $mockLeadModel;

    /**
     * @var MockObject&CompanyModel
     */
    private MockObject $mockCompanyModel;

    /**
     * @var MockObject&CompanyLeadRepository
     */
    private MockObject $mockCompanyLeadRepository;

    private CampaignSubscriber $subscriber;

    /**
     * @var MockObject&DoNotContact
     */
    private MockObject $doNotContact;

    protected function setUp(): void
    {
        $this->mockLeadModel          = $this->createMock(LeadModel::class);
        $this->mockCompanyModel       = $this->createMock(CompanyModel::class);
        $this->mockCompanyLeadRepository = $this->createMock(CompanyLeadRepository::class);
        $this->doNotContact           = $this->createMock(DoNotContact::class);
        $filterOperatorProvider       = new FilterOperatorProvider(
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(TranslatorInterface::class)
        );
        $mockCoreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $mockCoreParametersHelper->method('getDefaultTimezone')
            ->willReturn('UTC');

        $this->subscriber = new CampaignSubscriber(
            $this->createStub(IpLookupHelper::class),
            $this->mockLeadModel,
            $this->createStub(FieldModel::class),
            $this->mockCompanyModel,
            new IdentifyCompanyHelper($this->mockCompanyModel, $this->mockCompanyLeadRepository),
            $this->createStub(CampaignModel::class),
            $mockCoreParametersHelper,
            $this->doNotContact,
            $this->createStub(PointGroupModel::class),
            $filterOperatorProvider,
            $this->createStub(LeadListRepository::class),
            $this->createStub(LeadRepository::class),
            $this->createStub(LeadFieldRepository::class),
            $this->createStub(TagRepository::class),
            $this->createStub(\Mautic\CampaignBundle\Entity\LeadRepository::class),
            $this->createStub(GroupContactScoreRepository::class),
            $this->createStub(LeadDeviceRepository::class),
            $this->mockCompanyLeadRepository
        );
    }

    public function testOnCampaignTriggerActiononUpdateCompany(): void
    {
        $companyEntityFrom   = new Company();
        ReflectionHelper::setEntityId($companyEntityFrom, $this->configFrom['id']);
        $companyEntityFrom->setName($this->configFrom['companyname']);

        $companyEntityTo = new Company();
        ReflectionHelper::setEntityId($companyEntityTo, $this->configTo['id']);
        $companyEntityTo->setName($this->configTo['companyname']);
        $companyEntityTo->setFields($this->configTo);

        $this->mockCompanyModel->expects($this->once())->method('getEntity')->willReturn($companyEntityFrom);

        $this->mockCompanyLeadRepository->expects($this->once())->method('getCompaniesByLeadId')->willReturn([]);

        $this->mockCompanyModel->expects($this->once())
            ->method('checkForDuplicateCompanies')
            ->willReturn([$companyEntityTo]);

        $this->mockCompanyModel
            ->method('fetchCompanyFields')
            ->willReturn([['alias' => 'companyname']]);

        $mockCoreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $mockCoreParametersHelper->method('get')
            ->willReturn('UTC');

        $lead = new Lead();
        $lead->setId(99);
        $lead->setPrimaryCompany($this->configFrom);

        $this->mockLeadModel->expects($this->once())->method('setPrimaryCompany')
            ->willReturnCallback(
                function () use ($lead): array {
                    $lead->setPrimaryCompany($this->configTo);

                    return ['oldPrimary' => $this->configTo['id'], 'newPrimary' => $this->configTo['id']];
                }
            );

        $campaignEvent = new Event();
        $campaignEvent->setType('lead.updatecompany');
        $campaignEvent->setProperties($this->configTo);

        $leadEventLog = new LeadEventLog();
        $leadEventLog->setLead($lead);
        ReflectionHelper::setValue($leadEventLog, 'id', 1);

        /** @var ArrayCollection<int, LeadEventLog> $logs */
        $logs = new ArrayCollection([$leadEventLog]);

        $pendingEvent = new PendingEvent($this->createStub(ActionAccessor::class), $campaignEvent, $logs);
        $this->subscriber->onCampaignTriggerActionUpdateCompany($pendingEvent);

        $this->assertCount(1, $pendingEvent->getSuccessful());
        $this->assertCount(0, $pendingEvent->getFailures());

        $primaryCompany = $lead->getPrimaryCompany();
        $this->assertSame($this->configTo['companyname'], $primaryCompany['companyname']);
    }

    /**
     * @param array<string> $channels
     */
    #[DataProvider('provideFormDNC')]
    public function testOnCampaignTriggerConditionDNCFlag(?int $reason, array $channels, bool $expected, int $dncLead): void
    {
        $mockCoreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $mockCoreParametersHelper->method('get')
            ->willReturn('UTC');

        $this->doNotContact->expects($this->once())->method('isContactable')->willReturn($dncLead);

        $lead = new Lead();
        $lead->setId(99);
        $log = $this->createStub(LeadEventLog::class);
        $log->method('getLead')->willReturn($lead);
        $log->method('getEvent')->willReturn($this->createCampaignEvent('lead.dnc', [
            'reason'   => $reason,
            'channels' => $channels,
        ]));

        $event = new ConditionEvent($this->createStub(AbstractEventAccessor::class), $log);
        $this->subscriber->onCampaignTriggerCondition($event);
        $this->assertSame($expected, $event->wasConditionSatisfied());
    }

    public function testOnCampaignTriggerConditionLeadLandingPageHit(): void
    {
        $lead = new Lead();
        $lead->setId(99);
        $leadTimeline = [
            0 => [
                'events' => [
                    0 => [
                        'event'     => 'page.hit',
                        'eventId'   => '5',
                        'eventType' => 'Page hit',
                        'timestamp' => new \DateTime('2022-06-08 12:45:22.0'),
                        'contactId' => '1',
                        'details'   => [
                            'hit' => [
                                'hitId'    => '5',
                                'page_id'  => '1',
                                'dateHit'  => new \DateTime('2022-06-08 12:45:22.0'),
                                'dateLeft' => new \DateTime('2022-06-08 12:50:42.0'),
                            ],
                        ],
                    ],
                ],
            ], ];

        $this->mockLeadModel->expects($this->once())->method('getEngagements')->willReturn($leadTimeline);

        $log = $this->createStub(LeadEventLog::class);
        $log->method('getLead')->willReturn($lead);
        $log->method('getEvent')->willReturn($this->createCampaignEvent('lead.pageHit', $this->configPageHit));

        $event = new ConditionEvent($this->createStub(AbstractEventAccessor::class), $log);
        $this->subscriber->onCampaignTriggerCondition($event);
        $this->assertTrue($event->wasConditionSatisfied());
    }

    public function testOnCampaignTriggerConditionLeadPageUrlHit(): void
    {
        $lead = new Lead();
        $lead->setId(99);
        $leadTimeline = [
            0 => [
                'events' => [
                    0 => [
                        'event'     => 'page.hit',
                        'eventId'   => '5',
                        'eventType' => 'Page hit',
                        'timestamp' => new \DateTime('2022-06-08 12:45:22.0'),
                        'contactId' => '1',
                        'details'   => [
                            'hit' => [
                                'hitId'    => '5',
                                'page_id'  => '',
                                'dateHit'  => new \DateTime('2022-06-08 12:45:22.0'),
                                'dateLeft' => new \DateTime('2022-06-08 12:50:42.0'),
                                'url'      => 'https://example.com',
                            ],
                        ],
                    ],
                ],
            ], ];

        $this->mockLeadModel->expects($this->once())->method('getEngagements')->willReturn($leadTimeline);

        $log = $this->createStub(LeadEventLog::class);
        $log->method('getLead')->willReturn($lead);
        $log->method('getEvent')->willReturn($this->createCampaignEvent('lead.pageHit', $this->configUrlPageHit));

        $event = new ConditionEvent($this->createStub(AbstractEventAccessor::class), $log);
        $this->subscriber->onCampaignTriggerCondition($event);
        $this->assertTrue($event->wasConditionSatisfied());
    }

    public function testOnCampaignTriggerConditionLeadPageUrlHitWithoutSpentTime(): void
    {
        $lead = new Lead();
        $lead->setId(99);
        $leadTimeline = [
            0 => [
                'events' => [
                    0 => [
                        'event'     => 'page.hit',
                        'eventId'   => '5',
                        'eventType' => 'Page hit',
                        'timestamp' => new \DateTime('2022-06-08 12:45:22.0'),
                        'contactId' => '1',
                        'details'   => [
                            'hit' => [
                                'hitId'    => '5',
                                'page_id'  => '',
                                'dateHit'  => new \DateTime('2022-06-08 12:45:22.0'),
                                'dateLeft' => new \DateTime('2022-06-08 12:50:42.0'),
                                'url'      => 'https://example.com',
                            ],
                        ],
                    ],
                ],
            ], ];

        $this->mockLeadModel->expects($this->once())->method('getEngagements')->willReturn($leadTimeline);

        $log = $this->createStub(LeadEventLog::class);
        $log->method('getLead')->willReturn($lead);
        $log->method('getEvent')->willReturn($this->createCampaignEvent('lead.pageHit', $this->configUrlPageHitWithoutSpentTime));

        $event = new ConditionEvent($this->createStub(AbstractEventAccessor::class), $log);
        $this->subscriber->onCampaignTriggerCondition($event);
        $this->assertTrue($event->wasConditionSatisfied());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pageUrlFilterProvider(): iterable
    {
        yield 'plain text substring' => ['example.com'];
        yield 'legacy wildcard'      => ['*example.com*'];
    }

    #[DataProvider('pageUrlFilterProvider')]
    public function testOnCampaignTriggerConditionLeadPageUrlHitMatchesUrlFilter(string $pageUrlFilter): void
    {
        $lead = new Lead();
        $lead->setId(99);

        $this->mockLeadModel->expects($this->once())
            ->method('getEngagements')
            ->willReturn($this->createPageHitTimeline('https://example.com/hello'));

        $log = $this->createStub(LeadEventLog::class);
        $log->method('getLead')->willReturn($lead);
        $log->method('getEvent')->willReturn($this->createCampaignEvent('lead.pageHit', [
            'startDate'         => '',
            'endDate'           => '',
            'page'              => '',
            'page_url'          => $pageUrlFilter,
            'accumulative_time' => '',
        ]));

        $event = new ConditionEvent($this->createStub(AbstractEventAccessor::class), $log);
        $this->subscriber->onCampaignTriggerCondition($event);
        $this->assertTrue($event->wasConditionSatisfied());
    }

    /**
     * @return array<int, array<string, array<int, array<string, mixed>>>>
     */
    private function createPageHitTimeline(string $url): array
    {
        return [
            0 => [
                'events' => [
                    0 => [
                        'event'     => 'page.hit',
                        'eventId'   => '5',
                        'eventType' => 'Page hit',
                        'timestamp' => new \DateTime('2022-06-08 12:45:22.0'),
                        'contactId' => '1',
                        'details'   => [
                            'hit' => [
                                'hitId'    => '5',
                                'page_id'  => '',
                                'dateHit'  => new \DateTime('2022-06-08 12:45:22.0'),
                                'dateLeft' => new \DateTime('2022-06-08 12:50:42.0'),
                                'url'      => $url,
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    public function testOnCampaignTriggerActionUpdateLead(): void
    {
        $eventAccessor = $this->createStub(ActionAccessor::class);
        $properties    = [
            'points' => 10,
        ];
        $event         = new Event()->setProperties($properties);
        $event->setType('lead.updatelead');
        $lead          = new Lead()->setEmail('tester@mautic.org');

        $leadEventLog = new LeadEventLog();
        $leadEventLog->setLead($lead);
        ReflectionHelper::setEntityId($leadEventLog, 6);

        /** @var ArrayCollection<int, LeadEventLog> $logs */
        $logs = new ArrayCollection([$leadEventLog]);

        $this->mockLeadModel->expects($this->exactly(2))
            ->method('setFieldValues')
            ->with($lead, $properties, false, true, false);

        $this->mockLeadModel->expects($this->once())
            ->method('saveEntity')
            ->with($lead);

        $pendingEvent = new PendingEvent($eventAccessor, $event, $logs);
        $this->subscriber->onCampaignTriggerActionUpdateLead($pendingEvent);

        $this->assertCount(1, $pendingEvent->getSuccessful());
        $this->assertCount(0, $pendingEvent->getFailures());
        $this->assertFalse($leadEventLog->getIsScheduled());
    }

    /**
     * @param array<string, mixed> $properties
     */
    #[DataProvider('provideCompanyScores')]
    public function testOnCampaignTriggerActionChangeCompanyScore(array $properties, int $expectedScore): void
    {
        $lead         = new Lead();
        $leadEventLog = new LeadEventLog();
        $leadEventLog->setLead($lead);
        ReflectionHelper::setEntityId($leadEventLog, 6);

        /** @var ArrayCollection<int, LeadEventLog> $logs */
        $logs = new ArrayCollection([$leadEventLog]);

        $this->mockLeadModel->expects($this->once())
            ->method('scoreContactsCompany')
            ->with($lead, $this->identicalTo($expectedScore))
            ->willReturn(true);

        $event        = $this->createCampaignEvent('lead.scorecontactscompanies', $properties);
        $pendingEvent = new PendingEvent($this->createStub(ActionAccessor::class), $event, $logs);
        $this->subscriber->onCampaignTriggerActionChangeCompanyScore($pendingEvent);

        $this->assertCount(1, $pendingEvent->getSuccessful());
        $this->assertCount(0, $pendingEvent->getFailures());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function provideCompanyScores(): iterable
    {
        yield 'blank score stored as null' => [['score' => null], 0];
        yield 'missing score' => [[], 0];
        yield 'score stored as float' => [['score' => 5.0], 5];
        yield 'score stored as int' => [['score' => -5], -5];
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function createCampaignEvent(string $type, array $properties): Event
    {
        $event = new Event();
        $event->setType($type);
        $event->setProperties($properties);

        return $event;
    }
}
