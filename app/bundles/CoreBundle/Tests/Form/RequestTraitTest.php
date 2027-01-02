<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Form;

use Mautic\CoreBundle\Form\RequestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\DataMapperInterface;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormConfigBuilder;
use Symfony\Component\Form\FormFactoryBuilder;

final class RequestTraitTest extends \PHPUnit\Framework\TestCase
{
    use RequestTrait;

    private Form $form;

    protected function setUp(): void
    {
        $formConfigBuilder = new FormConfigBuilder('foo', null, $this->createStub(EventDispatcherInterface::class));
        $formConfigBuilder->setFormFactory((new FormFactoryBuilder())->getFormFactory());
        $formConfigBuilder->setCompound(true);
        $formConfigBuilder->setDataMapper(
            $this->createStub(DataMapperInterface::class)
        );
        $fooConfig = $formConfigBuilder->getFormConfig();

        $this->form = new Form($fooConfig);
    }

    public function testMultiSelectPrepareParametersFromRequest(): void
    {
        $params = [
            'multiselect'  => '',
            'multiselect2' => 'input',
            'multiselect3' => ['first'],
            'multiselect4' => 'first|second',
            'multiselect5' => ['first', 'second'],
        ];

        $expectedValues =
            [
                'multiselect'  => [],
                'multiselect2' => ['input'],
                'multiselect3' => ['first'],
                'multiselect4' => ['first', 'second'],
                'multiselect5' => ['first', 'second'],
            ];

        foreach ($params as $alias => $value) {
            $this->form->add(
                $alias,
                ChoiceType::class,
                [
                    'choices'  => [],
                    'multiple' => true,
                    'label'    => false,
                    'attr'     => [
                        'class' => 'form-control',
                    ],
                    'required' => false,
                ]
            );
        }

        $this->prepareParametersFromRequest($this->form, $params);

        $this->assertSame($expectedValues, $params);
    }

    #[DataProvider('boolProvider')]
    public function testCleanFieldsBoolean(?bool $expected, string|int|bool|null $value): void
    {
        $fieldData = ['boolVal' => $value];
        $leadField = [
            'alias' => 'boolVal',
            'type'  => 'boolean',
        ];

        $this->cleanFields($fieldData, $leadField);
        $this->assertSame(['boolVal' => $expected], $fieldData);
    }

    /**
     * @return iterable<array<?int,int|bool|string|null>>
     */
    public static function boolProvider(): iterable
    {
        yield [true, '1'];
        yield [true, 1];
        yield [true, true];
        yield [true, 'Y'];
        yield [true, 'y'];
        yield [true, 'yES'];
        yield [true, 'T'];
        yield [true, 't'];
        yield [true, 'true'];
        yield [null, null];
        yield [false, '0'];
        yield [false, 0];
        yield [false, false];
        yield [false, 'N'];
        yield [false, 'n'];
        yield [false, 'No'];
        yield [false, 'F'];
        yield [false, 'f'];
        yield [false, 'false'];
    }

    public function testCleanFieldsDateTime(): void
    {
        $fieldData = ['fieldDateTime' => '10/10/2022 05:10:25'];
        $leadField = [
            'alias' => 'fieldDateTime',
            'type'  => 'datetime',
        ];
        $expectedValues = ['fieldDateTime' => '2022-10-10 05:10:25'];
        $this->cleanFields($fieldData, $leadField);
        $this->assertSame($expectedValues, $fieldData);
    }

    public function testCleanFieldsDate(): void
    {
        $fieldData = ['fieldDate' => '10/10/2022'];
        $leadField = [
            'alias' => 'fieldDate',
            'type'  => 'date',
        ];
        $expectedValues = ['fieldDate' => '2022-10-10'];
        $this->cleanFields($fieldData, $leadField);
        $this->assertSame($expectedValues, $fieldData);
    }

    public function testCleanFieldsTime(): void
    {
        $fieldData = ['fieldTime' => '05:20:10'];
        $leadField = [
            'alias' => 'fieldTime',
            'type'  => 'time',
        ];
        $expectedValues = ['fieldTime' => '05:20:10'];
        $this->cleanFields($fieldData, $leadField);
        $this->assertSame($expectedValues, $fieldData);
    }

    public function testCleanFieldsWrongDateTime(): void
    {
        $fieldData = ['fieldTime' => 'string'];
        $leadField = [
            'alias' => 'fieldTime',
            'type'  => 'time',
        ];
        $expectedValues = [];
        $this->cleanFields($fieldData, $leadField);
        $this->assertSame($expectedValues, $fieldData);
    }

    public function testCleanFieldsMultiSelectArray(): void
    {
        $fieldData = ['fieldMultiSelect' => ['o1', 'o2', 'o3']];
        $leadField = [
            'alias' => 'fieldMultiSelect',
            'type'  => 'multiselect',
        ];
        $expectedValues = ['fieldMultiSelect' => ['o1', 'o2', 'o3']];
        $this->cleanFields($fieldData, $leadField);
        $this->assertSame($expectedValues, $fieldData);
    }

    public function testCleanFieldsMultiSelectString(): void
    {
        $fieldData = ['fieldMultiSelect' => 'o1|o2|o3'];
        $leadField = [
            'alias' => 'fieldMultiSelect',
            'type'  => 'multiselect',
        ];
        $expectedValues = ['fieldMultiSelect' => ['o1', 'o2', 'o3']];
        $this->cleanFields($fieldData, $leadField);
        $this->assertSame($expectedValues, $fieldData);
    }

    public function testCleanFieldsNumber(): void
    {
        $fieldData = ['fieldFloat' => '3.2'];
        $leadField = [
            'alias' => 'fieldFloat',
            'type'  => 'number',
        ];
        $expectedValues = ['fieldFloat' => 3.2];
        $this->cleanFields($fieldData, $leadField);
        $this->assertSame($expectedValues, $fieldData);
    }

    public function testCleanFieldsEmail(): void
    {
        $fieldData = ['fieldEmail' => 'email@domain.com'];
        $leadField = [
            'alias' => 'fieldEmail',
            'type'  => 'email',
        ];
        $expectedValues = ['fieldEmail' => 'email@domain.com'];
        $this->cleanFields($fieldData, $leadField);
        $this->assertSame($expectedValues, $fieldData);
    }

    #[DataProvider('midnightTimeProvider')]
    public function testTimePrepareParametersFromRequest(mixed $input, ?string $expected): void
    {
        $this->form->add('time', TimeType::class, ['widget' => 'single_text', 'required' => false]);
        $params = ['time' => $input];
        $this->prepareParametersFromRequest($this->form, $params);
        $this->assertSame(null === $expected ? [] : ['time' => $expected], $params);
    }

    /** @return iterable<array{mixed, ?string}> */
    public static function midnightTimeProvider(): iterable
    {
        yield ['00:30', '00:30:00'];
        yield ['00:00:00', '00:00:00'];
        yield ['12:15:30', '12:15:30'];
        yield ['0000-00-00', null];
        yield ['', null];
        yield ['not-a-time', null];
        yield [[], null];
        yield ['24:00:00', null];
        yield ['10:60:00', null];
        yield ['10:30:60', null];
        yield ['2025-02-31 10:30:00', null];
        yield ['2025-366, 02:30', null];
        yield ['2025-089, 02:30', '02:30:00'];
        yield ['tomorrow', null];
        yield ['today', null];
        yield ['tomorrow +00:00', null];
        yield ['tomorrow 00:00', '00:00:00'];
        yield ['2025-03-30 00:00-02:00 tomorrow', '02:00:00'];
        yield ['tomorrow 2025-03-30 00:00-02:00', '02:00:00'];
        yield ['midnight', '00:00:00'];
        yield ['12am', '00:00:00'];
        yield ['0000', '00:00:00'];
        yield ['2025-03-30T000000-02:00', '02:00:00'];
        yield ['2025-03-30 000000-0200', '02:00:00'];
        yield ['2025-03-30T000000-02', '02:00:00'];
        yield ['2025-03-30,000000-02:00', '02:00:00'];
        yield ['2025-03-30T000000-2:00', '02:00:00'];
        yield ['tomorrow 00 days', null];
        yield ['2025-03-30 24:00 tomorrow', null];
        yield ['2025-03-30 24:00tomorrow', null];
        yield ['23:59:60 midnight', null];
        yield ['24:00 noon', null];
        yield ['2025-03-30 24:00 back of 15', null];
        yield ['23:59:60 front of 5am', null];
        yield ['24:00 @1743292800', null];
        yield ['back of 15', '15:15:00'];
        yield ['front of 5am', '04:45:00'];
        yield ['@1743292800', '00:00:00'];
        yield ['2025-03-30 250000 days midnight', '00:00:00'];
        yield ['2400 Mondays 12:34', '12:34:00'];
        yield ['29 February 2024 noon', '12:00:00'];
        yield 'completed leap date before timestamp reset' => ['29 February noon 2024 @1743292800', '00:00:00'];
        yield 'completed leap date before calendar reset' => ['29 February noon 2024 tomorrow', '00:00:00'];
        yield 'completed leap date before today reset' => ['29-Feb noon 2024 today', '00:00:00'];
        yield 'completed leap date before weekday' => ['29 February noon 2024 Monday', '12:00:00'];
        yield 'compact midnight before calendar reset' => ['29 February 2024 0000 tomorrow', '00:00:00'];
        yield 'invalid explicit date before timestamp reset' => ['29 February noon 2023 @1743292800', null];
        yield 'invalid explicit date before calendar reset' => ['29 February noon 2023 tomorrow', null];
        yield ['29 February noon 2024', '12:00:00'];
        yield ['29-Feb noon 2024', '12:00:00'];
        yield ['29 February noon 2023', null];
        yield ['2025-02-29 noon 2024', null];
        yield ['29 February 2024 midnight', '00:00:00'];
        yield ['29 February 2024 @1743292800', '00:00:00'];
        yield ['29 February 2023 noon', null];
        yield ['29 February 2025 2024 noon', null];
        yield ['2025-02-29 2024 noon', null];
        yield ['2025-03-30 24:00,2400 midnight', null];
        yield ['2025-03-30 23:59:60,2400 midnight', null];
        yield ['2025-089 2 Mondays @1743292800', '00:00:00'];
        yield ['2024-366 2 Mondays @1743292800', '00:00:00'];
        yield ['2025-366 2 Mondays @1743292800', null];
        yield ['2025-000 2 Mondays @1743292800', null];
        yield ['02:30,20250231 Mondays', '02:30:00'];
        yield ['02:30, 20250231 Mondays', '02:30:00'];
        yield ['24:00:00.123 Monday', null];
        yield ['23:59:60.123 Monday', null];
        yield ['24:00:00.123 Mondays 12:34', null];
        yield ['23:59:60.123 Mondays 12:34', null];
        yield ['12:34:56.123', '12:34:56'];
        yield ['2025-03-30.2400 Mondays 12:34', '12:34:00'];
        yield ['2025-03-30,2400 Mondays 12:34', '12:34:00'];
        yield ['2025-03-30. 2400 Mondays 12:34', '12:34:00'];
        yield ['2025-03-30, 2400 Mondays 12:34', '12:34:00'];
        yield ['2400 January 12:34', '12:34:00'];
        yield ['January 2400 12:34', '12:34:00'];
        yield ['2400 January', null];
        yield ['2400 GMT tomorrow', null];
        yield ['2400 next Mondays 12:34', null];
        yield ['2400 Mondays', null];
        yield ['2025-02-31 @1743292800', null];
        yield ['31 February 2025 @1743292800', null];
        yield ['20250231 @1743292800', null];
        yield ['2025-366 @1743292800', null];
        yield ['2025-089 @1743292800', '00:00:00'];
        yield ['20250231 Mondays 12:34', '12:34:00'];
        yield ['noon', '12:00:00'];
        yield ['2025-03-30 23:59:60 tomorrow', null];
        yield ['2025-03-30 240000 tomorrow', null];
        yield ['2025-03-30 24:00 next monday', null];
        yield ['today 0000 days', null];
        yield ['2025-03-30', null];
    }

    #[DataProvider('midnightTimeProvider')]
    public function testCleanFieldsUsesTheSameClockValidation(mixed $input, ?string $expected): void
    {
        $data = ['time' => $input];
        $this->cleanFields($data, ['alias' => 'time', 'type' => 'time']);
        $this->assertSame(null === $expected ? [] : ['time' => $expected], $data);
    }

    public function testEmptyArrayTimeIsOmittedBySharedSanitizer(): void
    {
        $data = ['time' => []];
        $this->cleanFields($data, ['alias' => 'time', 'type' => 'time']);
        $this->assertSame([], $data);
    }

    #[DataProvider('dstMidnightProvider')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testWallClockTimeDoesNotUseCurrentDstDate(bool $mapped, string $value): void
    {
        $timezone = date_default_timezone_get();
        ClockMock::register(RequestTrait::class);
        ClockMock::withClockMock((new \DateTimeImmutable('2018-11-04 12:00:00 UTC'))->getTimestamp());
        date_default_timezone_set('America/Sao_Paulo');
        try {
            $this->assertSame('01:30:00', \date('H:i:s', ClockMock::strtotime('00:30')));
            $data = ['time' => $value];
            if ($mapped) {
                $this->form->add('time', TimeType::class, ['widget' => 'single_text', 'required' => false]);
                $this->prepareParametersFromRequest($this->form, $data);
            } else {
                $this->cleanFields($data, ['alias' => 'time', 'type' => 'time']);
            }
            $this->assertSame(['time' => 5 === strlen($value) ? $value.':00' : $value], $data);
        } finally {
            ClockMock::withClockMock(false);
            date_default_timezone_set($timezone);
        }
    }

    /** @return iterable<array{bool, string}> */
    public static function dstMidnightProvider(): iterable
    {
        yield [false, '00:30'];
        yield [false, '00:00:00'];
        yield [true, '00:30'];
        yield [true, '00:00:00'];
    }

    public function testDateTimePrepareParametersFromRequest(): void
    {
        $params = [
            'datetime'  => '',
            'datetime2' => '2023-01-01 21:00:10',
        ];

        $expectedValues =
            [
                'datetime2' => '2023-01-01 21:00:10',
            ];

        foreach ($params as $alias => $value) {
            $this->form->add(
                $alias,
                DateTimeType::class,
                [
                    'label'    => false,
                    'attr'     => [
                        'class' => 'form-control',
                    ],
                    'required' => false,
                ]
            );
        }

        $this->prepareParametersFromRequest($this->form, $params);

        $this->assertSame($expectedValues, $params);
    }
}
