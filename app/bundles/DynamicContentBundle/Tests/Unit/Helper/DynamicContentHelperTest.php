<?php

declare(strict_types=1);

namespace Mautic\DynamicContentBundle\Tests\Unit\Helper;

use Mautic\CampaignBundle\Executioner\RealTimeExecutioner;
use Mautic\CoreBundle\Event\TokenReplacementEvent;
use Mautic\DynamicContentBundle\Entity\DynamicContent;
use Mautic\DynamicContentBundle\Event\ContactFiltersEvaluateEvent;
use Mautic\DynamicContentBundle\Helper\DynamicContentHelper;
use Mautic\DynamicContentBundle\Model\DynamicContentModel;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadListRepository;
use Mautic\LeadBundle\Model\LeadModel;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[AllowMockObjectsWithoutExpectations]
final class DynamicContentHelperTest extends TestCase
{
    /**
     * @var MockObject&DynamicContentModel
     */
    private MockObject $mockModel;

    /**
     * @var MockObject&EventDispatcher
     */
    private MockObject $mockDispatcher;

    /**
     * @var MockObject&LeadModel
     */
    private MockObject $leadModel;

    /**
     * @var Stub&LeadListRepository
     */
    private Stub $segmentRepository;

    private DynamicContentHelper $helper;

    protected function setUp(): void
    {
        $this->mockModel           = $this->createMock(DynamicContentModel::class);
        $this->mockDispatcher      = $this->createMock(EventDispatcher::class);
        $this->leadModel           = $this->createMock(LeadModel::class);
        $this->segmentRepository   = $this->createStub(LeadListRepository::class);
        $this->helper              = new DynamicContentHelper(
            $this->mockModel,
            $this->createStub(RealTimeExecutioner::class),
            $this->mockDispatcher,
            $this->leadModel,
            $this->segmentRepository,
        );
    }

    public function testGetDwcBySlotNameWithPublished(): void
    {
        $matcher = $this->exactly(2);
        $this->mockModel->expects($matcher)
            ->method('getEntities')->willReturnCallback(function (...$parameters) use ($matcher): iterable {
                if (1 === $matcher->numberOfInvocations()) {
                    $this->assertSame([
                        'filter' => [
                            'where' => [
                                [
                                    'col'  => 'e.slotName',
                                    'expr' => 'eq',
                                    'val'  => 'test',
                                ],
                                [
                                    'col'  => 'e.isPublished',
                                    'expr' => 'eq',
                                    'val'  => 1,
                                ],
                            ],
                        ],
                        'ignore_paginator' => true,
                    ], $parameters[0]);

                    return ['some entity'];
                }
                if (2 === $matcher->numberOfInvocations()) {
                    $this->assertSame([
                        'filter' => [
                            'where' => [
                                [
                                    'col'  => 'e.slotName',
                                    'expr' => 'eq',
                                    'val'  => 'secondtest',
                                ],
                            ],
                        ],
                        'ignore_paginator' => true,
                    ], $parameters[0]);

                    return [];
                }

                return [];
            });

        // Only get published
        $this->assertCount(1, $this->helper->getDwcsBySlotName('test', true));

        // Get all
        $this->assertCount(0, $this->helper->getDwcsBySlotName('secondtest'));
    }

    public function testGetDynamicContentSlotForLeadWithListenerFindingMatch(): void
    {
        $slotName = 'test';
        $contact  = new Lead();
        $contact->setFields(['email' => 'ma@ka.t', 'id' => 123]);

        $slot = new DynamicContent();
        $slot->setName($slotName);
        $slot->setIsCampaignBased(false);
        // Setting filter that is not known to Mautic, but is for a plugin.
        $slot->setFilters([['field' => 'unicorn', 'type' => 'text', 'operator' => '=', 'filter' => 'magic']]);
        $slot->setContent('<p>test</p>');

        $this->mockModel->expects($this->once())->method('getEntities')
            ->willReturn([$slot]);

        $this->mockModel->expects($this->once())->method('getTranslatedEntity')
            ->willReturn([$slot, $slot]);

        $this->leadModel->expects($this->once())->method('getEntity')
            ->with(123)
            ->willReturn($contact);

        $this->mockDispatcher->expects($this->once())->method('hasListeners')->willReturn(true);
        $matcher = $this->exactly(2);
        $this->mockDispatcher->expects($matcher)
            ->method('dispatch')->willReturnCallback(function (...$parameters) use ($matcher, $contact, $slot): object {
                if (1 === $matcher->numberOfInvocations()) {
                    $callback = function (ContactFiltersEvaluateEvent $event) use ($contact, $slot): void {
                        $this->assertSame($contact, $event->getContact());
                        $this->assertSame($slot->getFilters(), $event->getFilters());

                        $event->setIsEvaluated(true);
                        $event->setIsMatched(true); // Match found in a subscriber.
                    };
                    $callback($parameters[0]);
                }
                if (2 === $matcher->numberOfInvocations()) {
                    $callback = function (TokenReplacementEvent $event) use ($contact, $slot): void {
                        $this->assertSame($contact, $event->getLead());
                        $this->assertSame($slot->getContent(), $event->getContent());
                    };
                    $callback($parameters[0]);
                }

                return $parameters[0];
            });

        $this->assertSame('<p>test</p>', $this->helper->getDynamicContentSlotForLead($slotName, $contact));
    }

    public function testGetDynamicContentSlotForLeadWithListenerNotFindingMatch(): void
    {
        $slotName = 'test';
        $contact  = new Lead();
        $contact->setFields(['email' => 'ma@ka.t', 'id' => 123]);

        $slot = new DynamicContent();
        $slot->setName($slotName);
        $slot->setIsCampaignBased(false);
        // Setting filter that is not known to Mautic, nor any plugin.
        $slot->setFilters([['field' => 'unicorn', 'type' => 'text', 'operator' => '=', 'filter' => 'magic']]);
        $slot->setContent('<p>test</p>');

        $this->mockModel->expects($this->once())->method('getEntities')
            ->willReturn([$slot]);

        $this->mockModel->method('getTranslatedEntity')
            ->willReturn([$slot, $slot]);

        $this->leadModel->expects($this->once())->method('getEntity')
            ->with(123)
            ->willReturn($contact);

        $this->mockDispatcher->expects($this->once())->method('hasListeners')->willReturn(true);
        $matcher = $this->once();
        $this->mockDispatcher->expects($matcher)
            ->method('dispatch')
            ->willReturnCallback(
                function (...$parameters) use ($matcher, $contact, $slot): object {
                    if (1 === $matcher->numberOfInvocations()) {
                        $callback = function (ContactFiltersEvaluateEvent $event) use ($contact, $slot): void {
                            $this->assertSame($contact, $event->getContact());
                            $this->assertSame($slot->getFilters(), $event->getFilters());

                            // Match not found in any subscriber.
                        };
                        $callback($parameters[0]);
                    }

                    return $parameters[0];
                }
            );

        $this->assertSame(
            '',
            // No content returned as the filter did not match anything.
            $this->helper->getDynamicContentSlotForLead($slotName, $contact)
        );
    }

    public function testGetDynamicContentSlotForLeadWithNoListenerWithMatchingFilter(): void
    {
        $slotName = 'test';
        $contact  = new Lead();
        $contact->setFields(['email' => 'ma@ka.t', 'id' => 123]);

        $slot = new DynamicContent();
        $slot->setName($slotName);
        $slot->setIsCampaignBased(false);
        $slot->setFilters([['field' => 'email', 'type' => 'email', 'operator' => '=', 'filter' => 'ma@ka.t']]);
        $slot->setContent('<p>test</p>');

        $this->mockModel->expects($this->once())->method('getEntities')
            ->willReturn([$slot]);

        $this->mockModel->expects($this->once())->method('getTranslatedEntity')
            ->willReturn([$slot, $slot]);

        $this->leadModel->method('getEntity')
            ->willReturn($contact);

        $this->mockDispatcher->method('hasListeners')->willReturn(false);
        $matcher = $this->once();
        $this->mockDispatcher->expects($matcher)
            ->method('dispatch')
            ->willReturnCallback(
                function (...$parameters) use ($matcher, $contact, $slot): object {
                    if (1 === $matcher->numberOfInvocations()) {
                        $callback = function (TokenReplacementEvent $event) use ($contact, $slot): void {
                            $this->assertSame($contact, $event->getLead());
                            $this->assertSame($slot->getContent(), $event->getContent());
                        };
                        $callback($parameters[0]);
                    }

                    return $parameters[0];
                }
            );

        $this->assertSame('<p>test</p>', $this->helper->getDynamicContentSlotForLead($slotName, $contact));
    }

    public function testGetDynamicContentSlotForLeadWithNoListenerWithNotMatchingFilter(): void
    {
        $slotName = 'test';
        $contact  = new Lead();
        $contact->setFields(['email' => 'ma@ka.t', 'id' => 123]);

        $slot = new DynamicContent();
        $slot->setName($slotName);
        $slot->setIsCampaignBased(false);
        $slot->setFilters([['field' => 'email', 'type' => 'email', 'operator' => '=', 'filter' => 'uni@co.rn']]);
        $slot->setContent('<p>test</p>');

        $this->mockModel->expects($this->once())->method('getEntities')
            ->willReturn([$slot]);

        $this->mockModel->method('getTranslatedEntity')
            ->willReturn([$slot, $slot]);

        $this->leadModel->method('getEntity')
            ->willReturn($contact);

        $this->mockDispatcher->method('hasListeners')->willReturn(false);
        $this->mockDispatcher->expects($this->never())->method('dispatch');

        $this->assertSame('', $this->helper->getDynamicContentSlotForLead($slotName, $contact));
    }

    #[DataProvider('segmentFilterCombinationProvider')]
    public function testGetDynamicContentSlotForLeadCombinesSegmentFilterWithOtherFilters(bool $segmentFirst, string $glue, bool $inSegment, bool $cityMatches, bool $expectedMatch): void
    {
        $slotName = 'test';
        $contact  = new Lead();
        $contact->setFields(['id' => 123, 'city' => $cityMatches ? 'Berlin' : 'Paris']);

        $segmentFilter = ['field' => 'leadlist', 'type' => 'leadlist', 'operator' => 'in', 'filter' => [7]];
        $cityFilter    = ['field' => 'city', 'type' => 'text', 'operator' => '=', 'filter' => 'Berlin'];
        [$first, $second] = $segmentFirst ? [$segmentFilter, $cityFilter] : [$cityFilter, $segmentFilter];

        $slot = new DynamicContent();
        $slot->setName($slotName);
        $slot->setIsCampaignBased(false);
        $slot->setFilters([['glue' => 'and'] + $first, ['glue' => $glue] + $second]);
        $slot->setContent('<p>test</p>');

        $this->mockModel->method('getEntities')->willReturn([$slot]);
        $this->mockModel->method('getTranslatedEntity')->willReturn([$slot, $slot]);
        $this->mockDispatcher->method('hasListeners')->willReturn(false);
        $this->mockDispatcher->method('dispatch')->willReturnArgument(0);
        $this->segmentRepository->method('isContactInSegments')->willReturn($inSegment);

        $this->assertSame($expectedMatch ? '<p>test</p>' : '', $this->helper->getDynamicContentSlotForLead($slotName, $contact));
    }

    /**
     * @return iterable<string, array{bool, string, bool, bool, bool}>
     */
    public static function segmentFilterCombinationProvider(): iterable
    {
        yield 'segment and city, in segment, same city' => [true, 'and', true, true, true];
        yield 'segment and city, in segment, other city' => [true, 'and', true, false, false];
        yield 'city and segment, not in segment, same city' => [false, 'and', false, true, false];
        yield 'segment or city, in segment, other city' => [true, 'or', true, false, true];
    }

    public function testGetDynamicContentSlotForLeadDoesNotMatchIfAndConditionCannotBeEvaluated(): void
    {
        $slotName = 'test';
        $contact  = new Lead();
        $contact->setFields(['id' => 123]);

        // The contact data has no device type, so the second condition cannot match
        $slot = new DynamicContent();
        $slot->setName($slotName);
        $slot->setIsCampaignBased(false);
        $slot->setFilters([
            ['glue' => 'and', 'field' => 'leadlist', 'type' => 'leadlist', 'operator' => 'in', 'filter' => [7]],
            ['glue' => 'and', 'field' => 'device_type', 'type' => 'device_type', 'operator' => 'in', 'filter' => ['mobile']],
        ]);
        $slot->setContent('<p>test</p>');

        $this->mockModel->method('getEntities')->willReturn([$slot]);
        $this->mockModel->method('getTranslatedEntity')->willReturn([$slot, $slot]);
        $this->mockDispatcher->method('hasListeners')->willReturn(false);
        $this->mockDispatcher->method('dispatch')->willReturnArgument(0);
        $this->segmentRepository->method('isContactInSegments')->willReturn(true);

        $this->assertSame('', $this->helper->getDynamicContentSlotForLead($slotName, $contact));
    }
}
