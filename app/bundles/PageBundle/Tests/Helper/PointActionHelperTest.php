<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Helper;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Entity\HitRepository;
use Mautic\PageBundle\Helper\PointActionHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class PointActionHelperTest extends TestCase
{
    /**
     * @var MockObject&HitRepository
     */
    private MockObject $hitRepository;

    /**
     * @var MockObject&Hit
     */
    private MockObject $eventDetails;

    /**
     * @var MockObject&Lead
     */
    private MockObject $lead;

    protected function setUp(): void
    {
        $this->hitRepository = $this->createMock(HitRepository::class);
        $this->eventDetails  = $this->createMock(Hit::class);
        $this->lead          = $this->createMock(Lead::class);

        $this->eventDetails->method('getLead')->willReturn($this->lead);
    }

    /**
     * @param array<string, mixed> $action
     */
    #[DataProvider('urlHitsActionDataProvider')]
    public function testValidateUrlPageHitsAction(array $action, bool $expectedResult): void
    {
        $this->eventDetails->method('getUrl')->willReturn('https://example.com/ppk');
        $this->hitRepository->method('getDwellTimesForUrl')->willReturn([
            'sum'     => 0,
            'min'     => 0,
            'max'     => 0,
            'average' => 0.0,
            'count'   => 1,
        ]);
        $this->hitRepository->expects($this->never())->method('getLatestHit');

        $pointActionHelper = new PointActionHelper($this->hitRepository);
        $result            = $pointActionHelper->validateUrlHit($this->eventDetails, $action);

        $this->assertSame($expectedResult, $result);
    }

    /**
     * @return \Iterator<string, array{array<string, mixed>, bool}>
     */
    public static function urlHitsActionDataProvider(): \Iterator
    {
        yield 'url_matches_first_hit' => [
            [
                'id'         => 2,
                'type'       => 'url.hit',
                'name'       => 'Hit page',
                'properties' => [
                    'page_url'               => 'https://example.com/ppk',
                    'page_hits'              => 1,
                    'accumulative_time_unit' => 'H',
                    'accumulative_time'      => 0,
                    'returns_within_unit'    => 'H',
                    'returns_within'         => 0,
                    'returns_after_unit'     => 'H',
                    'returns_after'          => 0,
                ],
                'points' => 5,
            ],
            true,
        ];

        yield 'plain_text_matches_substring' => [
            [
                'id'         => 5,
                'type'       => 'url.hit',
                'name'       => 'Plain text URL match',
                'properties' => [
                    'page_url'               => 'example.com/pp',
                    'page_hits'              => 1,
                    'accumulative_time_unit' => 'H',
                    'accumulative_time'      => 0,
                    'returns_within_unit'    => 'H',
                    'returns_within'         => 0,
                    'returns_after_unit'     => 'H',
                    'returns_after'          => 0,
                ],
                'points' => 5,
            ],
            true,
        ];

        yield 'legacy_wildcard_still_matches' => [
            [
                'id'         => 6,
                'type'       => 'url.hit',
                'name'       => 'Legacy wildcard URL match',
                'properties' => [
                    'page_url'               => '*example.com/ppk*',
                    'page_hits'              => 1,
                    'accumulative_time_unit' => 'H',
                    'accumulative_time'      => 0,
                    'returns_within_unit'    => 'H',
                    'returns_within'         => 0,
                    'returns_after_unit'     => 'H',
                    'returns_after'          => 0,
                ],
                'points' => 5,
            ],
            true,
        ];

        yield 'url_does_not_match' => [
            [
                'id'         => 3,
                'type'       => 'url.hit',
                'name'       => 'Invalid URL',
                'properties' => [
                    'page_url'               => 'https://example.com/invalid',
                    'page_hits'              => 0,
                    'accumulative_time_unit' => 'H',
                    'accumulative_time'      => 0,
                    'returns_within_unit'    => 'H',
                    'returns_within'         => 0,
                    'returns_after_unit'     => 'H',
                    'returns_after'          => 0,
                ],
                'points' => 5,
            ],
            false,
        ];
        yield 'page_hits_do_not_award_on_an_unrelated_url' => [
            [
                'id'         => 4,
                'type'       => 'url.hit',
                'name'       => 'Page Hits Historical',
                'properties' => [
                    'page_url'               => 'https://example.com/invalid',
                    'page_hits'              => 1,
                    'accumulative_time_unit' => 'H',
                    'accumulative_time'      => 0,
                    'returns_within_unit'    => 'H',
                    'returns_within'         => 0,
                    'returns_after_unit'     => 'H',
                    'returns_after'          => 0,
                ],
                'points' => 5,
            ],
            false,
        ];
    }

    /**
     * @param array<string, mixed> $action
     */
    #[DataProvider('returnWithinActionDataProvider')]
    public function testValidateUrlReturnWithinAction(array $action, bool $expectedResult): void
    {
        $this->eventDetails->method('getUrl')->willReturn('https://example.com/test/');
        $this->hitRepository->method('getDwellTimesForUrl')->willReturn([
            'sum'     => 0,
            'min'     => 0,
            'max'     => 0,
            'average' => 0.0,
            'count'   => 1,
        ]);

        $currentTimestamp       = time();
        $threeHoursAgoTimestamp = $currentTimestamp - (3 * 3600);
        $latestHit              = new \DateTime();
        $latestHit->setTimestamp($threeHoursAgoTimestamp);
        $this->hitRepository->method('getLatestHit')->willReturn($latestHit);

        $pointActionHelper = new PointActionHelper($this->hitRepository);
        $result            = $pointActionHelper->validateUrlHit($this->eventDetails, $action);

        $this->assertSame($expectedResult, $result);
    }

    /**
     * @return \Iterator<string, array{array<string, mixed>, bool}>
     */
    public static function returnWithinActionDataProvider(): \Iterator
    {
        yield 'valid_return_within' => [
            [
                'id'         => 1,
                'type'       => 'url.hit',
                'name'       => 'Test return within',
                'properties' => [
                    'page_url'               => 'https://example.com/test/',
                    'page_hits'              => null,
                    'accumulative_time_unit' => 'H',
                    'accumulative_time'      => 0,
                    'returns_within_unit'    => 'H',
                    'returns_within'         => 14400, // 4 hours in seconds
                    'returns_after_unit'     => 'H',
                    'returns_after'          => 0,
                ],
                'points' => 3,
            ],
            true,
        ];
        yield 'invalid_return_within' => [
            [
                'id'         => 4,
                'type'       => 'url.hit',
                'name'       => 'Invalid Return Within',
                'properties' => [
                    'page_url'               => 'https://example.com/test/',
                    'page_hits'              => null,
                    'accumulative_time_unit' => 'H',
                    'accumulative_time'      => 0,
                    'returns_within_unit'    => 'H',
                    'returns_within'         => 3600, // 1 hour in seconds
                    'returns_after_unit'     => 'H',
                    'returns_after'          => 0,
                ],
                'points' => 3,
            ],
            false,
        ];
    }

    public function testDwellTimeOnAnotherUrlDoesNotBypassReturnsAfter(): void
    {
        $this->eventDetails->method('getUrl')->willReturn('https://example.com/blog');
        $this->eventDetails->method('getId')->willReturn(11);
        $this->lead->method('getId')->willReturn(5);
        $this->hitRepository->method('getPreviousHitUrl')->with(5, 11)->willReturn('https://example.com/pricing');
        $this->hitRepository->method('getDwellTimesForUrl')->willReturn([
            'sum'     => 90,
            'min'     => 90,
            'max'     => 90,
            'average' => 90.0,
            'count'   => 1,
        ]);
        $this->hitRepository->expects($this->never())->method('getLatestHit');

        $pointActionHelper = new PointActionHelper($this->hitRepository);
        $result            = $pointActionHelper->validateUrlHit($this->eventDetails, [
            'id'         => 7,
            'type'       => 'url.hit',
            'name'       => 'Pricing dwell time and return',
            'properties' => [
                'page_url'               => 'https://example.com/pricing',
                'page_hits'              => 0,
                'accumulative_time_unit' => 'S',
                'accumulative_time'      => 60,
                'returns_within_unit'    => 'H',
                'returns_within'         => 0,
                'returns_after_unit'     => 'H',
                'returns_after'          => 3600,
            ],
            'points' => 10,
        ]);

        $this->assertFalse($result);
    }

    public function testDwellTimeStillTriggersOnAnotherUrlWhenNoReturnConditionIsSet(): void
    {
        $this->eventDetails->method('getUrl')->willReturn('https://example.com/blog');
        $this->eventDetails->method('getId')->willReturn(12);
        $this->lead->method('getId')->willReturn(5);
        $this->hitRepository->expects($this->once())->method('getPreviousHitUrl')->with(5, 12)->willReturn('https://example.com/pricing');
        $this->hitRepository->expects($this->once())->method('getDwellTimesForUrl')->willReturn([
            'sum'     => 90,
            'min'     => 90,
            'max'     => 90,
            'average' => 90.0,
            'count'   => 1,
        ]);
        $this->hitRepository->expects($this->never())->method('getLatestHit');

        $pointActionHelper = new PointActionHelper($this->hitRepository);
        $result            = $pointActionHelper->validateUrlHit($this->eventDetails, [
            'id'         => 8,
            'type'       => 'url.hit',
            'name'       => 'Pricing dwell time only',
            'properties' => [
                'page_url'               => 'https://example.com/pricing',
                'page_hits'              => 0,
                'accumulative_time_unit' => 'S',
                'accumulative_time'      => 60,
                'returns_within_unit'    => 'H',
                'returns_within'         => 0,
                'returns_after_unit'     => 'H',
                'returns_after'          => 0,
            ],
            'points' => 10,
        ]);

        $this->assertTrue($result);
    }

    public function testLaterUnrelatedUrlDoesNotAwardOrLoadDwellHistory(): void
    {
        $this->eventDetails->method('getUrl')->willReturn('https://example.com/about');
        $this->eventDetails->method('getId')->willReturn(13);
        $this->lead->method('getId')->willReturn(5);
        $this->hitRepository->method('getPreviousHitUrl')->with(5, 13)->willReturn('https://example.com/news');
        $this->hitRepository->expects($this->never())->method('getDwellTimesForUrl');

        $pointActionHelper = new PointActionHelper($this->hitRepository);
        $result            = $pointActionHelper->validateUrlHit($this->eventDetails, [
            'id'         => 9,
            'type'       => 'url.hit',
            'name'       => 'Pricing dwell time only',
            'properties' => [
                'page_url'               => 'https://example.com/pricing',
                'page_hits'              => 0,
                'accumulative_time_unit' => 'S',
                'accumulative_time'      => 60,
                'returns_within_unit'    => 'H',
                'returns_within'         => 0,
                'returns_after_unit'     => 'H',
                'returns_after'          => 0,
            ],
            'points' => 10,
        ]);

        $this->assertFalse($result);
    }

    public function testAccumulativeTimeDoesNotAwardAgainWhenTheContactReturns(): void
    {
        $this->eventDetails->method('getUrl')->willReturn('https://example.com/pricing');
        $this->eventDetails->method('getId')->willReturn(21);
        $this->lead->method('getId')->willReturn(5);
        $this->hitRepository->method('getPreviousHitUrl')->willReturn('https://example.com/news');
        $this->hitRepository->method('getDwellTimesForUrl')->willReturn([
            'sum'     => 90,
            'min'     => 90,
            'max'     => 90,
            'average' => 90.0,
            'count'   => 1,
        ]);

        $result = (new PointActionHelper($this->hitRepository))->validateUrlHit($this->eventDetails, [
            'id'         => 10,
            'type'       => 'url.hit',
            'name'       => 'Pricing dwell time only',
            'properties' => [
                'page_url'               => 'https://example.com/pricing',
                'page_hits'              => 0,
                'accumulative_time_unit' => 'S',
                'accumulative_time'      => 60,
                'returns_within_unit'    => 'H',
                'returns_within'         => 0,
                'returns_after_unit'     => 'H',
                'returns_after'          => 0,
            ],
            'points' => 10,
        ]);

        $this->assertFalse($result);
    }

    public function testAccumulativeTimeAwardsWhenTheSameUrlClosesThePreviousView(): void
    {
        $this->eventDetails->method('getUrl')->willReturn('https://example.com/pricing');
        $this->eventDetails->method('getId')->willReturn(22);
        $this->lead->method('getId')->willReturn(5);
        $this->hitRepository->method('getPreviousHitUrl')->willReturn('https://example.com/pricing');
        $this->hitRepository->method('getDwellTimesForUrl')->willReturn([
            'sum'     => 90,
            'min'     => 90,
            'max'     => 90,
            'average' => 90.0,
            'count'   => 2,
        ]);

        $result = (new PointActionHelper($this->hitRepository))->validateUrlHit($this->eventDetails, [
            'id'         => 11,
            'type'       => 'url.hit',
            'name'       => 'Pricing dwell time only',
            'properties' => [
                'page_url'               => 'https://example.com/pricing',
                'page_hits'              => 0,
                'accumulative_time_unit' => 'S',
                'accumulative_time'      => 60,
                'returns_within_unit'    => 'H',
                'returns_within'         => 0,
                'returns_after_unit'     => 'H',
                'returns_after'          => 0,
            ],
            'points' => 10,
        ]);

        $this->assertTrue($result);
    }

    public function testPageHitsDoNotAwardOnTheHitThatLeavesTheUrl(): void
    {
        $this->eventDetails->method('getUrl')->willReturn('https://example.com/news');
        $this->eventDetails->method('getId')->willReturn(23);
        $this->lead->method('getId')->willReturn(5);
        $this->hitRepository->method('getPreviousHitUrl')->willReturn('https://example.com/pricing');
        $this->hitRepository->method('getDwellTimesForUrl')->willReturn([
            'sum'     => 0,
            'min'     => 0,
            'max'     => 0,
            'average' => 0.0,
            'count'   => 1,
        ]);

        $result = (new PointActionHelper($this->hitRepository))->validateUrlHit($this->eventDetails, [
            'id'         => 12,
            'type'       => 'url.hit',
            'name'       => 'Pricing hit count',
            'properties' => [
                'page_url'               => 'https://example.com/pricing',
                'page_hits'              => 1,
                'accumulative_time_unit' => 'S',
                'accumulative_time'      => 0,
                'returns_within_unit'    => 'H',
                'returns_within'         => 0,
                'returns_after_unit'     => 'H',
                'returns_after'          => 0,
            ],
            'points' => 5,
        ]);

        $this->assertFalse($result);
    }

    public function testReturnAwardsWhenPageHitsFirstReachTheThreshold(): void
    {
        $this->eventDetails->method('getUrl')->willReturn('https://example.com/pricing');
        $this->eventDetails->method('getId')->willReturn(24);
        $this->lead->method('getId')->willReturn(5);
        $this->hitRepository->method('getPreviousHitUrl')->willReturn('https://example.com/news');
        $this->hitRepository->method('getDwellTimesForUrl')->willReturn([
            'sum'     => 90,
            'min'     => 90,
            'max'     => 90,
            'average' => 90.0,
            'count'   => 2,
        ]);

        $result = (new PointActionHelper($this->hitRepository))->validateUrlHit($this->eventDetails, [
            'id'         => 13,
            'type'       => 'url.hit',
            'name'       => 'Pricing time and hit count',
            'properties' => [
                'page_url'               => 'https://example.com/pricing',
                'page_hits'              => 2,
                'accumulative_time_unit' => 'S',
                'accumulative_time'      => 60,
                'returns_within_unit'    => 'H',
                'returns_within'         => 0,
                'returns_after_unit'     => 'H',
                'returns_after'          => 0,
            ],
            'points' => 10,
        ]);

        $this->assertTrue($result);
    }

    public function testReturnDoesNotAwardWhenPageHitsWereAlreadyMet(): void
    {
        $this->eventDetails->method('getUrl')->willReturn('https://example.com/pricing');
        $this->eventDetails->method('getId')->willReturn(25);
        $this->lead->method('getId')->willReturn(5);
        $this->hitRepository->method('getPreviousHitUrl')->willReturn('https://example.com/news');
        $this->hitRepository->method('getDwellTimesForUrl')->willReturn([
            'sum'     => 90,
            'min'     => 90,
            'max'     => 90,
            'average' => 90.0,
            'count'   => 3,
        ]);

        $result = (new PointActionHelper($this->hitRepository))->validateUrlHit($this->eventDetails, [
            'id'         => 14,
            'type'       => 'url.hit',
            'name'       => 'Pricing time and hit count',
            'properties' => [
                'page_url'               => 'https://example.com/pricing',
                'page_hits'              => 2,
                'accumulative_time_unit' => 'S',
                'accumulative_time'      => 60,
                'returns_within_unit'    => 'H',
                'returns_within'         => 0,
                'returns_after_unit'     => 'H',
                'returns_after'          => 0,
            ],
            'points' => 10,
        ]);

        $this->assertFalse($result);
    }
}
