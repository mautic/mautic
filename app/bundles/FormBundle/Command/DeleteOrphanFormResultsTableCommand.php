<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Command;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\ExitCode;
use Mautic\FormBundle\Entity\FormRepository;
use Mautic\FormBundle\Entity\SubmissionRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(
    name: DeleteOrphanFormResultsTableCommand::COMMAND_NAME,
    description: 'Deletes form results table for already deleted forms'
)]
final class DeleteOrphanFormResultsTableCommand extends Command
{
    public const COMMAND_NAME = 'mautic:forms:delete-results-table';

    private readonly Connection $conn;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        private readonly FormRepository $formRepository,
        private readonly SubmissionRepository $submissionRepository,
    ) {
        parent::__construct();

        $this->conn = $this->entityManager->getConnection();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $orphanFormResultsTableNames = $this->getOrphanFormResultsTableNames();

        $sm = $this->conn->createSchemaManager();

        foreach ($orphanFormResultsTableNames as $tableName) {
            try {
                $sm->dropTable($tableName);
                $this->logger->info('dropped table '.$tableName);
            } catch (\Exception $e) {
                $this->logger->error('An exception occurred in dropping '.$tableName);
                $this->logger->error($e->getMessage());

                return ExitCode::FAILURE;
            }
        }
        $output->writeln($this->translator->trans('mautic.forms.command.dropped_tables_count', ['%table_count%' => count($orphanFormResultsTableNames)]));

        return ExitCode::SUCCESS;
    }

    /**
     * Returns the results tables of deleted forms. The tables are read before the forms, so the table of a form created in the meantime is not among them.
     *
     * @return string[]
     *
     * @throws \Doctrine\DBAL\Exception
     */
    private function getOrphanFormResultsTableNames(): array
    {
        $resultsTableNames = $this->submissionRepository->getExistingResultsTableNames();
        $formIds           = array_map(
            $this->getFormIdOfResultsTable(...),
            array_column($this->formRepository->getValidFormResultsTable(), 'validFormTable')
        );

        return array_filter($resultsTableNames, function (string $tableName) use ($formIds): bool {
            $formId = $this->getFormIdOfResultsTable($tableName);

            return null !== $formId && !in_array($formId, $formIds, true);
        });
    }

    /**
     * Returns the form ID right after the prefix of the results tables. A name with another text there is not the table of a form, even with an ID later in the name.
     */
    private function getFormIdOfResultsTable(string $tableName): ?string
    {
        preg_match('/^'.preg_quote(MAUTIC_TABLE_PREFIX.'form_results_', '/').'([0-9]+)_/', $tableName, $matches);

        return $matches[1] ?? null;
    }
}
