<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\Entity;

use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Mautic\CoreBundle\Test\Doctrine\RepositoryConfiguratorTrait;
use Mautic\FormBundle\Entity\Submission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubmissionRepositoryTest extends TestCase
{
    use RepositoryConfiguratorTrait;

    /**
     * @param string[] $expectedTableNames without the prefix
     */
    #[DataProvider('provideCaseRules')]
    public function testResultsTablesAreFoundByTheCaseRulesOfTheDatabase(int $lowerCaseTableNames, array $expectedTableNames): void
    {
        $repository    = $this->configureRepository(Submission::class);
        $schemaManager = $this->createStub(AbstractSchemaManager::class);
        $schemaManager->method('listTableNames')->willReturn([
            'other_'.MAUTIC_TABLE_PREFIX.'form_results_1_contact',
            MAUTIC_TABLE_PREFIX.'forms',
            MAUTIC_TABLE_PREFIX.'form_results_2_contact',
            strtoupper(MAUTIC_TABLE_PREFIX.'form_results_').'3_contact',
        ]);
        $this->connection->method('createSchemaManager')->willReturn($schemaManager);
        $this->connection->method('fetchOne')->with('SELECT @@lower_case_table_names')->willReturn((string) $lowerCaseTableNames);

        $this->assertSame(
            array_map(static fn (string $tableName): string => MAUTIC_TABLE_PREFIX.$tableName, $expectedTableNames),
            $repository->getExistingResultsTableNames()
        );
    }

    /**
     * @return iterable<string, array{int, string[]}>
     */
    public static function provideCaseRules(): iterable
    {
        yield 'compared with case' => [0, ['form_results_2_contact']];
        yield 'stored in lowercase' => [1, ['form_results_2_contact', 'form_results_3_contact']];
        yield 'stored as given, compared without case' => [2, ['form_results_2_contact', 'form_results_3_contact']];
    }
}
