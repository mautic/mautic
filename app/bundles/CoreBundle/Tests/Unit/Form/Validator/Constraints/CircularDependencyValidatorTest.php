<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Unit\Form\Validator\Constraints;

use Mautic\CoreBundle\Form\Validator\Constraints\CircularDependency;
use Mautic\CoreBundle\Form\Validator\Constraints\CircularDependencyValidator;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Model\ListModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Context\ExecutionContext;

final class CircularDependencyValidatorTest extends \PHPUnit\Framework\TestCase
{
    private MockObject&ListModel $mockListModel;

    private MockObject&ExecutionContext $context;

    private MockObject&FormInterface $form;

    private CircularDependencyValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockListModel = $this->createMock(ListModel::class);
        $this->context       = $this->createMock(ExecutionContext::class);
        $this->form          = $this->createMock(FormInterface::class);

        $this->context->method('getRoot')
            ->willReturn($this->form);

        $this->validator = new CircularDependencyValidator($this->mockListModel);
        $this->validator->initialize($this->context);
    }

    /**
     * Checks that a new segment is valid. It has no ID yet, so no other segment can use it.
     */
    public function testNewSegmentIsValid(): void
    {
        $this->form->method('getData')
            ->willReturn(new LeadList());

        $this->mockListModel->method('getEntity')
            ->willReturn(new LeadList());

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

        $mockEntity1 = $this->createMock(LeadList::class);
        $mockEntity1
            ->method('getId')
            ->willReturn(1);
        $mockEntity1
            ->method('getFilters')
            ->willReturn($filters);

        $mockEntity2 = $this->createMock(LeadList::class);
        $mockEntity2
            ->method('getId')
            ->willReturn(2);
        $mockEntity2
            ->method('getFilters')
            ->willReturn($filters2);

        $mockEntity3 = $this->createMock(LeadList::class);
        $mockEntity3
            ->method('getId')
            ->willReturn(3);
        $mockEntity3
            ->method('getFilters')
            ->willReturn($filters3);

        $entities = [
            1 => $mockEntity1,
            2 => $mockEntity2,
            3 => $mockEntity3,
        ];

        $this->mockListModel
            ->method('getEntity')
            ->willReturnCallback(fn ($id): LeadList&\PHPUnit\Framework\MockObject\MockObject => $entities[$id]);

        if (!empty($expectedMessage)) {
            $this->context->expects($this->once())
                ->method('addViolation')
                ->with($expectedMessage);
        } else {
            $this->context->expects($this->never())
                ->method('addViolation');
        }

        $this->form->method('getData')
            ->willReturn($entities[$currentSegmentId]);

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
     * @param array<int, int[]> $usedSegmentIds the IDs of the segments that each segment uses
     */
    #[DataProvider('circularFiltersProvider')]
    public function testViolationOnlyForCircularFilters(bool $isCircular, array $usedSegmentIds): void
    {
        $segments = [];
        foreach ($usedSegmentIds as $segmentId => $usedIds) {
            $segment = $this->createMock(LeadList::class);
            $segment->method('getId')
                ->willReturn($segmentId);
            $segment->method('getFilters')
                ->willReturn([['type' => 'leadlist', 'operator' => 'in', 'properties' => ['filter' => $usedIds]]]);
            $segments[$segmentId] = $segment;
        }

        $this->form->method('getData')
            ->willReturn($segments[1]);

        $this->mockListModel->method('getEntity')
            ->willReturnCallback(fn ($id): ?LeadList => $segments[$id] ?? null);

        $this->context->expects($isCircular ? $this->once() : $this->never())
            ->method('addViolation')
            ->with('mautic.core.segment.circular_dependency_exists');

        $this->validator->validate($segments[1]->getFilters(), new CircularDependency(message: 'mautic.core.segment.circular_dependency_exists'));
    }

    /**
     * @return \Generator<string, array{bool, array<int, int[]>}>
     */
    public static function circularFiltersProvider(): \Generator
    {
        yield 'segment 1 uses itself' => [true, [1 => [1]]];
        yield 'segment 1 uses 2, which uses 3, which uses 1' => [true, [1 => [2], 2 => [3], 3 => [1]]];
        yield 'segment 1 uses 2, while 2 and 3 use each other' => [false, [1 => [2], 2 => [3], 3 => [2]]];
        yield 'segment 1 uses 2, which uses a deleted segment' => [false, [1 => [2], 2 => [3]]];
    }
}
