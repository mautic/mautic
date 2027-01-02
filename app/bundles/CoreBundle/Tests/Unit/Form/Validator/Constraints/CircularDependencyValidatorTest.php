<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Form\Validator\Constraints;

use Mautic\CoreBundle\Form\Validator\Constraints\CircularDependency;
use Mautic\CoreBundle\Form\Validator\Constraints\CircularDependencyValidator;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadListRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Context\ExecutionContext;

final class CircularDependencyValidatorTest extends \PHPUnit\Framework\TestCase
{
    private MockObject&LeadListRepository $leadListRepository;

    private MockObject&ExecutionContext $context;

    private MockObject&FormInterface $form;

    private CircularDependencyValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leadListRepository = $this->createMock(LeadListRepository::class);
        $this->context            = $this->createMock(ExecutionContext::class);
        $this->form               = $this->createMock(FormInterface::class);

        $this->context->method('getRoot')
            ->willReturn($this->form);

        $this->validator = new CircularDependencyValidator($this->leadListRepository);
        $this->validator->initialize($this->context);
    }

    /**
     * Checks that a new segment is valid. It has no ID yet, so no other segment can use it.
     */
    public function testNewSegmentIsValid(): void
    {
        $this->form->method('getData')
            ->willReturn(new LeadList());

        $this->leadListRepository->expects($this->never())
            ->method('findBy');

        $this->context->expects($this->never())
            ->method('addViolation');

        $this->validator->validate([['type' => 'leadlist', 'operator' => 'in', 'properties' => ['filter' => [1]]]], new CircularDependency());
    }

    /**
     * Configure a CircularDependencyValidator.
     *
     * @param string $expectedMessage the expected message on a validation violation, if any
     */
    private function configureValidator(?string $expectedMessage, int $currentSegmentId): CircularDependencyValidator
    {
        $filters = [
            [
                'glue'     => 'and',
                'field'    => 'leadlist',
                'object'   => 'lead',
                'type'     => 'leadlist',
                'filter'   => [2], // Keeping filter in the root to test also for BC segments.
                'display'  => null,
                'operator' => 'in',
            ],
        ];

        $filters2 = [
            [
                'glue'       => 'and',
                'field'      => 'leadlist',
                'object'     => 'lead',
                'type'       => 'leadlist',
                'properties' => ['filter' => [1]],
                'display'    => null,
                'operator'   => 'in',
            ],
        ];

        $filters3 = [
            [
                'glue'       => 'and',
                'field'      => 'first_name',
                'object'     => 'lead',
                'type'       => 'text',
                'properties' => ['filter' => 'John'],
                'display'    => null,
                'operator'   => '=',
            ],
        ];

        $segments = [
            1 => $this->createSegment(1, $filters),
            2 => $this->createSegment(2, $filters2),
            3 => $this->createSegment(3, $filters3),
        ];
        $this->setStoredSegments($segments);

        if (!empty($expectedMessage)) {
            $this->context->expects($this->once())
                ->method('addViolation')
                ->with($expectedMessage);
        } else {
            $this->context->expects($this->never())
                ->method('addViolation');
        }

        $this->form->method('getData')
            ->willReturn($segments[$currentSegmentId]);

        return $this->validator;
    }

    /**
     * Verify a constraint message.
     *
     * @param array<int, array<string, mixed>> $filters
     */
    #[DataProvider('validateDataProvider')]
    public function testValidateOnInvalid(?string $message, int $currentSegmentId, array $filters): void
    {
        $this->configureValidator($message, $currentSegmentId)
            ->validate($filters, new CircularDependency(message: 'mautic.core.segment.circular_dependency_exists'));
    }

    /**
     * @return \Iterator<int, array{(string|null), int, array<int, array<string, mixed>>}>
     */
    public static function validateDataProvider(): \Iterator
    {
        $constraint = new CircularDependency(message: 'mautic.core.segment.circular_dependency_exists');
        // Segment 1 is dependent on Segment 2 which is dependent on segment 1 - circular
        yield [
            $constraint->message,
            2, // current segment id
            [
                [
                    'glue'     => 'and',
                    'field'    => 'leadlist',
                    'object'   => 'lead',
                    'type'     => 'leadlist',
                    'filter'   => [1], // Keeping filter in the root to test also for BC segments.
                    'display'  => null,
                    'operator' => 'in',
                ],
            ],
        ];
        // Segment 2 is dependent on Segment 1 which is dependent on segment 2 - circular
        yield [
            $constraint->message,
            1, // current segment id
            [
                [
                    'glue'       => 'and',
                    'field'      => 'leadlist',
                    'object'     => 'lead',
                    'type'       => 'leadlist',
                    'properties' => ['filter' => [2]],
                    'display'    => null,
                    'operator'   => 'in',
                ],
            ],
        ];
        // Test when there are no validation errors
        // The segment in the filter (3) is NOT dependent on any
        yield [
            null,
            1, // current segment id
            [
                [
                    'glue'       => 'and',
                    'field'      => 'leadlist',
                    'object'     => 'lead',
                    'type'       => 'leadlist',
                    'properties' => ['filter' => [3]],
                    'display'    => null,
                    'operator'   => 'in',
                ],
            ],
        ];
        // Test when no lead list filters
        yield [
            null,
            1, // current segment id
            [
                [
                    'glue'     => 'and',
                    'field'    => 'first_name',
                    'object'   => 'lead',
                    'type'     => 'text',
                    'filter'   => 'Doe', // Keeping filter in the root to test also for BC segments.
                    'display'  => null,
                    'operator' => '=',
                ],
            ],
        ];
        // Test multiple lead list filters. Fails because 2 is dependent on 1
        yield [
            $constraint->message,
            2, // current segment id
            [
                [
                    'glue'       => 'and',
                    'field'      => 'leadlist',
                    'object'     => 'lead',
                    'type'       => 'leadlist',
                    'properties' => ['filter' => [1]],
                    'display'    => null,
                    'operator'   => 'in',
                ],
                [
                    'glue'       => 'and',
                    'field'      => 'leadlist',
                    'object'     => 'lead',
                    'type'       => 'leadlist',
                    'properties' => ['filter' => [3]],
                    'display'    => null,
                    'operator'   => 'in',
                ],
            ],
        ];
    }

    /**
     * Checks that segment 1 gets the violation only if its filters lead back to it.
     *
     * @param array<int, int[]> $usedSegmentIds    the IDs of the segments that each segment uses
     * @param int[]             $deletedSegmentIds
     */
    #[DataProvider('circularFiltersProvider')]
    public function testViolationOnlyForCircularFilters(bool $isCircular, array $usedSegmentIds, array $deletedSegmentIds = []): void
    {
        $segments = [];
        foreach ($usedSegmentIds as $segmentId => $usedIds) {
            $segments[$segmentId] = $this->createSegment($segmentId, [['type' => 'leadlist', 'operator' => 'in', 'properties' => ['filter' => $usedIds]]]);
            $segments[$segmentId]->setDeleted(in_array($segmentId, $deletedSegmentIds, true) ? new \DateTime() : null);
        }

        $this->form->method('getData')
            ->willReturn($segments[1]);
        $this->setStoredSegments($segments);

        $this->context->expects($isCircular ? $this->once() : $this->never())
            ->method('addViolation')
            ->with('mautic.core.segment.circular_dependency_exists');

        $this->validator->validate($segments[1]->getFilters(), new CircularDependency(message: 'mautic.core.segment.circular_dependency_exists'));
    }

    /**
     * @return \Generator<string, array{0: bool, 1: array<int, int[]>, 2?: int[]}>
     */
    public static function circularFiltersProvider(): \Generator
    {
        yield 'segment 1 uses itself' => [true, [1 => [1]]];
        yield 'segment 1 uses 2, which uses 3, which uses 1' => [true, [1 => [2], 2 => [3], 3 => [1]]];
        yield 'segment 1 uses 2 and 3, and only 3 leads back to 1' => [true, [1 => [2, 3], 2 => [4], 3 => [5], 4 => [], 5 => [1]]];
        yield 'segment 1 uses 2, while 2 and 3 use each other' => [false, [1 => [2], 2 => [3], 3 => [2]]];
        yield 'segment 1 uses 2, which uses a segment that is not stored' => [false, [1 => [2], 2 => [3]]];
        yield 'segment 1 uses 2, which is deleted and uses 1' => [false, [1 => [2], 2 => [1]], [2]];
    }

    /**
     * Checks that all the segments that one segment uses are read with one query, and that the filters of the last one are checked too.
     */
    public function testUsedSegmentsAreReadTogether(): void
    {
        $segments = [
            1 => $this->createSegment(1, [['type' => 'leadlist', 'operator' => 'in', 'properties' => ['filter' => [2, 3, 4]]]]),
            2 => $this->createSegment(2, []),
            3 => $this->createSegment(3, []),
            4 => $this->createSegment(4, [['type' => 'leadlist', 'operator' => 'in', 'properties' => ['filter' => [1]]]]),
        ];
        $this->form->method('getData')
            ->willReturn($segments[1]);
        $this->leadListRepository->expects($this->once())
            ->method('findBy')
            ->willReturnCallback(fn (array $criteria): array => $this->findStoredSegments($segments, $criteria));
        $this->context->expects($this->once())
            ->method('addViolation')
            ->with('mautic.core.segment.circular_dependency_exists');

        $this->validator->validate($segments[1]->getFilters(), new CircularDependency(message: 'mautic.core.segment.circular_dependency_exists'));
    }

    /**
     * Checks that a segment is not accepted when the segments it uses cannot be read.
     */
    public function testReadErrorIsNotHidden(): void
    {
        $segment = $this->createSegment(1, [['type' => 'leadlist', 'operator' => 'in', 'properties' => ['filter' => [2]]]]);
        $this->form->method('getData')
            ->willReturn($segment);
        $this->leadListRepository->method('findBy')
            ->willThrowException(new \RuntimeException('The database is gone.'));

        $this->expectExceptionMessage('The database is gone.');

        $this->validator->validate($segment->getFilters(), new CircularDependency());
    }

    /**
     * @param array<int, array<string, mixed>> $filters
     */
    private function createSegment(int $id, array $filters): LeadList
    {
        $segment = new LeadList();
        $segment->setId($id);
        $segment->setFilters($filters);

        return $segment;
    }

    /**
     * Makes the repository find the given segments.
     *
     * @param array<int, LeadList> $segments the segments by ID
     */
    private function setStoredSegments(array $segments): void
    {
        $this->leadListRepository->method('findBy')
            ->willReturnCallback(fn (array $criteria): array => $this->findStoredSegments($segments, $criteria));
    }

    /**
     * Returns the segments that fit the criteria, the deleted ones too unless the criteria leave them out.
     *
     * @param array<int, LeadList> $segments the segments by ID
     * @param array<string, mixed> $criteria
     *
     * @return LeadList[]
     */
    private function findStoredSegments(array $segments, array $criteria): array
    {
        return array_values(array_filter(
            array_intersect_key($segments, array_flip($criteria['id'])),
            static fn (LeadList $segment): bool => !array_key_exists('deleted', $criteria) || $segment->getDeleted() === $criteria['deleted']
        ));
    }
}
