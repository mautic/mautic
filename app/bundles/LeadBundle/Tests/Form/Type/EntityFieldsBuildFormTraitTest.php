<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Form\Type;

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
        ClockMock::register(EntityFieldsBuildFormTrait::class);
        ClockMock::withClockMock((new \DateTimeImmutable('2018-11-04 12:00:00 UTC'))->getTimestamp());
        date_default_timezone_set('America/Sao_Paulo');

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
            ClockMock::withClockMock(false);
            date_default_timezone_set($timezone);
        }
    }

    /** @return iterable<array{string, string}> */
    public static function midnightTimeProvider(): iterable
    {
        yield ['00:30', '00:30:00'];
        yield ['00:00:00', '00:00:00'];
    }
}
