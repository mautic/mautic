<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\Entity;

use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Mautic\CoreBundle\Test\Doctrine\RepositoryConfiguratorTrait;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\Submission;
use Mautic\FormBundle\Entity\SubmissionRepository;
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
        $repository = $this->createRepositoryWithTables($lowerCaseTableNames, [
            'other_'.MAUTIC_TABLE_PREFIX.'form_results_1_contact',
            MAUTIC_TABLE_PREFIX.'forms',
            MAUTIC_TABLE_PREFIX.'form_results_2_contact',
            strtoupper(MAUTIC_TABLE_PREFIX.'form_results_').'3_contact',
        ]);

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

    /**
     * @param int[] $expectedFormIds
     */
    #[DataProvider('provideCaseRulesForAliases')]
    public function testFormsWithResultsTableAreFoundByTheCaseRulesOfTheDatabase(int $lowerCaseTableNames, array $expectedFormIds): void
    {
        $repository = $this->createRepositoryWithTables($lowerCaseTableNames, [
            MAUTIC_TABLE_PREFIX.'form_results_1_contact',
            MAUTIC_TABLE_PREFIX.'form_results_2_contact',
            MAUTIC_TABLE_PREFIX.'form_results_3_old_alias',
        ]);

        $this->assertSame($expectedFormIds, $repository->getIdsOfFormsWithResultsTable([
            $this->createForm(1, 'contact'),
            $this->createForm(2, 'Contact'),
            $this->createForm(3, 'contact'),
            $this->createForm(4, 'contact'),
        ]));
    }

    /**
     * @return iterable<string, array{int, int[]}>
     */
    public static function provideCaseRulesForAliases(): iterable
    {
        yield 'compared with case' => [0, [1]];
        yield 'stored in lowercase' => [1, [1, 2]];
        yield 'stored as given, compared without case' => [2, [1, 2]];
    }

    private function createForm(int $id, string $alias): Form
    {
        $form = $this->createStub(Form::class);
        $form->method('getId')->willReturn($id);
        $form->method('getAlias')->willReturn($alias);

        return $form;
    }

    /**
     * @param string[] $tableNames
     */
    private function createRepositoryWithTables(int $lowerCaseTableNames, array $tableNames): SubmissionRepository
    {
        $repository    = $this->configureRepository(Submission::class);
        $schemaManager = $this->createStub(AbstractSchemaManager::class);
        $schemaManager->method('listTableNames')->willReturn($tableNames);
        $this->connection->method('createSchemaManager')->willReturn($schemaManager);
        $this->connection->method('fetchOne')->with('SELECT @@lower_case_table_names')->willReturn((string) $lowerCaseTableNames);

        return $repository;
    }
}
