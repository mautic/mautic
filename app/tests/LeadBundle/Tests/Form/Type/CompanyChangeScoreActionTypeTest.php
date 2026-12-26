<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Form\Type;

use Mautic\LeadBundle\Form\Type\CompanyChangeScoreActionType;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\Validator\Validation;

#[AllowMockObjectsWithoutExpectations]
final class CompanyChangeScoreActionTypeTest extends TypeTestCase
{
    protected function getExtensions(): array
    {
        return [new ValidatorExtension(Validation::createValidator())];
    }

    #[DataProvider('provideScores')]
    public function testScoreValidation(string $score, bool $isValid): void
    {
        $form = $this->factory->create(CompanyChangeScoreActionType::class);
        $form->submit(['score' => $score]);

        $this->assertSame($isValid, $form->isValid());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideScores(): iterable
    {
        yield 'blank' => ['', false];
        yield 'zero' => ['0', false];
        yield 'positive' => ['5', true];
        yield 'negative' => ['-5', true];
    }
}
