<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Form\Type;

use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\LeadBundle\Form\Type\EntityFieldsBuildFormTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Validator\Validation;

final class EntityFieldsBuildFormTraitTest extends TestCase
{
    #[DataProvider('midnightTimeProvider')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMappedFormPreservesClockTimeOnDstGap(string $submitted, string $expected): void
    {
        $timezone = date_default_timezone_get();
        $localTimezone = (new \ReflectionClass(DateTimeHelper::class))->getProperty('defaultLocalTimezone');
        $previousLocalTimezone = $localTimezone->getValue();
        ClockMock::register(EntityFieldsBuildFormTrait::class);
        ClockMock::withClockMock((new \DateTimeImmutable('2018-11-04 12:00:00 UTC'))->getTimestamp());
        date_default_timezone_set('America/Sao_Paulo');
        DateTimeHelper::setLocalTimezone('America/Sao_Paulo');

        try {
            $this->assertSame('01:30:00', \date('H:i:s', ClockMock::strtotime('00:30')));
            $builder = Forms::createFormFactoryBuilder()
                ->addExtension(new ValidatorExtension(Validation::createValidator()))
                ->getFormFactory()
                ->createBuilder();
            $formType = new class() {
                use EntityFieldsBuildFormTrait;

                public function addFields(FormBuilderInterface $builder, array $fields): void
                {
                    $this->getFormFields($builder, ['fields' => $fields]);
                }
            };
            $formType->addFields($builder, [[
                'isPublished'       => true,
                'object'            => 'lead',
                'properties'        => [],
                'charLengthLimit'   => null,
                'type'              => 'time',
                'alias'             => 'custom_time',
                'group'             => 'core',
                'isUniqueIdentifer' => false,
                'label'             => 'Custom time',
            ]]);

            $form = $builder->getForm();
            $form->submit(['custom_time' => $submitted]);

            $this->assertTrue($form->isValid(), (string) $form->getErrors(true));
            $this->assertSame(['custom_time' => $expected], $form->getData());
        } finally {
            $localTimezone->setValue(null, $previousLocalTimezone);
            ClockMock::withClockMock(false);
            date_default_timezone_set($timezone);
        }
    }

    #[DataProvider('invalidClockProvider')]
    public function testInvalidClockCannotReplaceExistingMappedValue(string $submitted): void
    {
        $builder = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory()->createBuilder();
        $formType = new class() {
            use EntityFieldsBuildFormTrait;

            public function addFields(FormBuilderInterface $builder): void
            {
                $this->getFormFields($builder, ['data' => ['custom_time' => '12:00:00'], 'fields' => [[
                    'isPublished' => true, 'object' => 'lead', 'properties' => [],
                    'charLengthLimit' => null, 'type' => 'time', 'alias' => 'custom_time',
                    'group' => 'core', 'isUniqueIdentifer' => false, 'label' => 'Custom time',
                ]]]);
            }
        };
        $formType->addFields($builder);
        $form = $builder->getForm();
        $form->setData(['custom_time' => '12:00:00']);
        $form->submit(['custom_time' => $submitted]);
        $this->assertFalse($form->isValid());
        $this->assertFalse($form->get('custom_time')->isSynchronized());
        $this->assertCount(1, $form->get('custom_time')->getErrors());
        $this->assertSame($form->get('custom_time')->getConfig()->getOption('invalid_message'), $form->get('custom_time')->getErrors()[0]->getMessageTemplate());
        $this->assertSame('12:00:00', $form->getData()['custom_time']);
    }

    /** @return iterable<array{string}> */
    public static function invalidClockProvider(): iterable
    {
        yield ['24:00:00'];
        yield ['10:60:00'];
        yield ['10:30:60'];
        yield ['2025-02-31 10:30:00'];
        yield ['2025-366, 02:30'];
        yield ['2025-089, 24:00'];
        yield ['29 February 2024 tomorrow'];
    }

    /** @return iterable<array{string, string}> */
    public static function midnightTimeProvider(): iterable
    {
        yield ['00:30', '00:30:00'];
        yield ['00:00:00', '00:00:00'];
        yield ['2018-11-04T14:30:00+00:00', '12:30:00'];
        yield ['2025-089, 02:30', '02:30:00'];
        yield ["2025-089\t02:30", '02:30:00'];
        yield ['2024-366 02:30', '02:30:00'];
        yield ['29 February noon 2024 Monday', '12:00:00'];
        yield ['29 February 2024 0000 tomorrow', '00:00:00'];
    }
}
