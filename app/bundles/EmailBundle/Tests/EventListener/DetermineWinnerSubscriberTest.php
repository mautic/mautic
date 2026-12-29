<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\EventListener;

use Mautic\CoreBundle\Event\DetermineWinnerEvent;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\EventListener\DetermineWinnerSubscriber;
use Mautic\PageBundle\Entity\HitRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Contracts\Translation\TranslatorInterface;

final class DetermineWinnerSubscriberTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var MockObject&StatRepository
     */
    private MockObject $statRepository;

    /**
     * @var MockObject&HitRepository
     */
    private MockObject $hitRepository;

    /**
     * @var MockObject&TranslatorInterface
     */
    private MockObject $translator;

    private DetermineWinnerSubscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();

        $this->statRepository = $this->createMock(StatRepository::class);
        $this->hitRepository  = $this->createMock(HitRepository::class);
        $this->translator     = $this->createMock(TranslatorInterface::class);
        $this->subscriber     = new DetermineWinnerSubscriber($this->statRepository, $this->hitRepository, $this->translator);
    }

    public function testOnDetermineOpenRateWinner(): void
    {
        $parentMock = $this->createMock(Email::class);
        $children   = [2 => $this->createStub(Email::class)];
        $ids        = [1, 2];
        $parameters = ['parent' => $parentMock, 'children' => $children];
        $event      = new DetermineWinnerEvent($parameters);
        $startDate  = new \DateTime();

        $openedRates = [
            1 => [
                'totalCount' => 5,
                'readCount'  => 0,
                'readRate'   => 0,
            ],
            2 => [
                'totalCount' => 6,
                'readCount'  => 3,
                'readRate'   => 50,
            ],
        ];

        $this->translator->expects($this->atLeast(3))->method('trans')->willReturnMap([
            ['mautic.email.abtest.label.opened', [], null, null, 'opened'],
            ['mautic.email.abtest.label.sent', [], null, null, 'sent'],
        ]);

        $parentMock->expects($this->once())
            ->method('getRelatedEntityIds')
            ->willReturn($ids);

        $parentMock
            ->method('getId')
            ->willReturn(1);

        $parentMock->expects($this->once())
            ->method('getVariantStartDate')
            ->willReturn($startDate);

        $this->statRepository->expects($this->once())
            ->method('getOpenedRates')
            ->with($ids, $startDate)
            ->willReturn($openedRates);

        $this->subscriber->onDetermineOpenRateWinner($event);

        $expectedData = [
            'opened' => [$openedRates[1]['readCount'], $openedRates[2]['readCount']],
            'sent'   => [$openedRates[1]['totalCount'], $openedRates[2]['totalCount']],
        ];

        $abTestResults = $event->getAbTestResults();

        $this->assertEquals($abTestResults['winners'], [2]);
        $this->assertEquals($abTestResults['support']['data'], $expectedData);
    }

    public function testOnDetermineOClickthroughRateWinner(): void
    {
        $parentMock    = $this->createMock(Email::class);
        $children      = [2 => $this->createStub(Email::class)];
        $ids           = [1, 2];
        $parameters    = ['parent' => $parentMock, 'children' => $children];
        $event         = new DetermineWinnerEvent($parameters);
        $startDate     = new \DateTime();

        $clickthroughCounts = [
            1 => 41,
            2 => 62,
        ];

        $sentCounts = [
            1 => 168,
            2 => 153,
        ];

        $this->translator->expects($this->atLeast(3))->method('trans')->willReturnMap(
            [
                ['mautic.email.abtest.label.clickthrough', [], null, null, 'clickthrough'],
                ['mautic.email.abtest.label.opened', [], null, null, 'opened'],
            ]
        );

        $parentMock->expects($this->once())
            ->method('getRelatedEntityIds')
            ->willReturn($ids);

        $parentMock
            ->method('getId')
            ->willReturn(1);

        $parentMock->expects($this->once())
            ->method('getVariantStartDate')
            ->willReturn($startDate);

        $this->hitRepository->expects($this->once())
            ->method('getEmailClickthroughHitCount')
            ->with($ids, $startDate)
            ->willReturn($clickthroughCounts);

        $this->statRepository->expects($this->once())
            ->method('getSentCounts')
            ->with($ids, $startDate)
            ->willReturn($sentCounts);

        $this->subscriber->onDetermineClickthroughRateWinner($event);

        $expectedData = [
            'opened'       => [$sentCounts[1], $sentCounts[2]],
            'clickthrough' => [$clickthroughCounts[1], $clickthroughCounts[2]],
        ];

        $abTestResults = $event->getAbTestResults();

        $this->assertEquals($abTestResults['winners'], [2]);
        $this->assertEquals($abTestResults['support']['data'], $expectedData);
    }

    public function testOpenRateTieMakesEveryLeadingVariantAWinner(): void
    {
        $parent   = $this->createEmail(1, 'A');
        $children = [2 => $this->createEmail(2, 'B'), 3 => $this->createEmail(3, 'C')];
        $this->setUpParent($parent, [1, 2, 3]);

        $this->statRepository->method('getOpenedRates')->willReturn([
            1 => ['totalCount' => 10, 'readCount' => 4, 'readRate' => 40],
            2 => ['totalCount' => 20, 'readCount' => 8, 'readRate' => 40],
            3 => ['totalCount' => 10, 'readCount' => 1, 'readRate' => 10],
        ]);

        $results = $this->determineOpenRateWinner($parent, $children);

        $this->assertEqualsCanonicalizing([1, 2], $results['winners']);
    }

    public function testOpenRateWithoutOpensHasNoWinner(): void
    {
        $parent   = $this->createEmail(1, 'A');
        $children = [2 => $this->createEmail(2, 'B')];
        $this->setUpParent($parent, [1, 2]);

        $this->statRepository->method('getOpenedRates')->willReturn([
            1 => ['totalCount' => 10, 'readCount' => 0, 'readRate' => 0],
            2 => ['totalCount' => 10, 'readCount' => 0, 'readRate' => 0],
        ]);

        $results = $this->determineOpenRateWinner($parent, $children);

        $this->assertSame([], $results['winners']);
        $this->assertSame('email.openrate', $results['basedOn']);
    }

    public function testOpenRateIgnoresEmailsThatAreNotPartOfTheTest(): void
    {
        $parent   = $this->createEmail(1, 'A');
        $children = [2 => $this->createEmail(2, 'B')];
        $this->setUpParent($parent, [1, 2, 9]);

        $this->statRepository->method('getOpenedRates')->willReturn([
            1 => ['totalCount' => 10, 'readCount' => 2, 'readRate' => 20],
            2 => ['totalCount' => 10, 'readCount' => 5, 'readRate' => 50],
            9 => ['totalCount' => 10, 'readCount' => 9, 'readRate' => 90],
        ]);

        $results = $this->determineOpenRateWinner($parent, $children);

        $this->assertSame([2], $results['winners']);
        $this->assertSame(['A (20%)', 'B (50%)'], $results['support']['labels']);
    }

    public function testOpenRateFallbackForMissingRowsAddsParentAndPublishedVariantsAsZero(): void
    {
        $parent   = $this->createEmail(1, 'A');
        $children = [
            2 => $this->createEmail(2, 'B'),
            3 => $this->createEmail(3, 'C'),
            4 => $this->createEmail(4, 'D', false),
        ];
        $this->setUpParent($parent, [1, 2, 3, 4]);

        $this->statRepository->method('getOpenedRates')->willReturn([
            2 => ['totalCount' => 6, 'readCount' => 3, 'readRate' => 50],
        ]);

        $results = $this->determineOpenRateWinner($parent, $children);

        $this->assertSame([2], $results['winners']);
        $this->assertSame(['B (50%)', 'A (0%)', 'C (0%)'], $results['support']['labels']);
        $this->assertSame(
            [
                'mautic.email.abtest.label.opened' => [3, 0, 0],
                'mautic.email.abtest.label.sent'   => [6, 0, 0],
            ],
            $results['support']['data']
        );
    }

    /**
     * StatRepository::getOpenedRates() returns a row for every requested ID, with zeros for an email
     * without sends. The subscriber checks the publication status only when it adds a missing row, so
     * an unpublished variant with a row is included.
     */
    public function testOpenRateShowsEveryVariantWithAZeroFilledRowEvenIfUnpublished(): void
    {
        $parent   = $this->createEmail(1, 'A');
        $children = [
            2 => $this->createEmail(2, 'B'),
            3 => $this->createEmail(3, 'C'),
            4 => $this->createEmail(4, 'D', false),
        ];
        $this->setUpParent($parent, [1, 2, 3, 4]);

        $this->statRepository->method('getOpenedRates')->willReturn([
            1 => ['totalCount' => 0, 'readCount' => 0, 'readRate' => 0],
            2 => ['totalCount' => 6, 'readCount' => 3, 'readRate' => 50],
            3 => ['totalCount' => 0, 'readCount' => 0, 'readRate' => 0],
            4 => ['totalCount' => 0, 'readCount' => 0, 'readRate' => 0],
        ]);

        $results = $this->determineOpenRateWinner($parent, $children);

        $this->assertSame([2], $results['winners']);
        $this->assertSame(['A (0%)', 'B (50%)', 'C (0%)', 'D (0%)'], $results['support']['labels']);
        $this->assertSame(
            [
                'mautic.email.abtest.label.opened' => [0, 3, 0, 0],
                'mautic.email.abtest.label.sent'   => [0, 6, 0, 0],
            ],
            $results['support']['data']
        );
    }

    public function testNoWinnerIsDeterminedBeforeTheTestStarts(): void
    {
        $parent   = $this->createEmail(1, 'A');
        $children = [2 => $this->createEmail(2, 'B')];
        $this->setUpParent($parent, [1, 2], null);

        $this->statRepository->method('getOpenedRates')->willReturn([
            2 => ['totalCount' => 6, 'readCount' => 3, 'readRate' => 50],
        ]);
        $this->hitRepository->method('getEmailClickthroughHitCount')->willReturn([2 => 3]);
        $this->statRepository->method('getSentCounts')->willReturn([2 => 6]);

        $this->assertSame(
            ['winners' => [], 'support' => [], 'basedOn' => 'email.openrate'],
            $this->determineOpenRateWinner($parent, $children)
        );
        $this->assertSame(
            ['winners' => [], 'support' => [], 'basedOn' => 'email.clickthrough'],
            $this->determineClickthroughRateWinner($parent, $children)
        );
    }

    public function testClickthroughRateOfVariantWithoutCountIsZero(): void
    {
        $parent   = $this->createEmail(1, 'A');
        $children = [2 => $this->createEmail(2, 'B')];
        $this->setUpParent($parent, [1, 2]);

        $this->hitRepository->method('getEmailClickthroughHitCount')->willReturn([1 => 5, 2 => 5]);
        $this->statRepository->method('getSentCounts')->willReturn([1 => 50]);

        $results = $this->determineClickthroughRateWinner($parent, $children);

        $this->assertSame([1], $results['winners']);
        $this->assertSame(['A (10%)', 'B (0%)'], $results['support']['labels']);
    }

    public function testClickthroughRateTieMakesEveryLeadingVariantAWinner(): void
    {
        $parent   = $this->createEmail(1, 'A');
        $children = [2 => $this->createEmail(2, 'B'), 3 => $this->createEmail(3, 'C')];
        $this->setUpParent($parent, [1, 2, 3]);

        $this->hitRepository->method('getEmailClickthroughHitCount')->willReturn([1 => 1, 2 => 2, 3 => 4]);
        $this->statRepository->method('getSentCounts')->willReturn([1 => 10, 2 => 10, 3 => 20]);

        $results = $this->determineClickthroughRateWinner($parent, $children);

        $this->assertEqualsCanonicalizing([2, 3], $results['winners']);
        $this->assertSame(['A (10%)', 'B (20%)', 'C (20%)'], $results['support']['labels']);
    }

    /**
     * @param int[] $ids
     */
    private function setUpParent(Email&Stub $parent, array $ids, ?\DateTime $startDate = new \DateTime('-1 day')): void
    {
        $parent->method('getRelatedEntityIds')->willReturn($ids);
        $parent->method('getVariantStartDate')->willReturn($startDate);
    }

    private function createEmail(int $id, string $name, bool $published = true): Email&Stub
    {
        $email = $this->createStub(Email::class);
        $email->method('getId')->willReturn($id);
        $email->method('getName')->willReturn($name);
        $email->method('isPublished')->willReturn($published);

        return $email;
    }

    /**
     * @param array<int, Email> $children
     *
     * @return mixed[]
     */
    private function determineOpenRateWinner(Email $parent, array $children): array
    {
        $this->translator->method('trans')->willReturnArgument(0);
        $event = new DetermineWinnerEvent(['parent' => $parent, 'children' => $children]);

        $this->subscriber->onDetermineOpenRateWinner($event);

        return $event->getAbTestResults();
    }

    /**
     * @param array<int, Email> $children
     *
     * @return mixed[]
     */
    private function determineClickthroughRateWinner(Email $parent, array $children): array
    {
        $this->translator->method('trans')->willReturnArgument(0);
        $event = new DetermineWinnerEvent(['parent' => $parent, 'children' => $children]);

        $this->subscriber->onDetermineClickthroughRateWinner($event);

        return $event->getAbTestResults();
    }
}
