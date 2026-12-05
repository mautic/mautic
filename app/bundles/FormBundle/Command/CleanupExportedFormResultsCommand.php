<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Command;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\CoreBundle\Helper\ExitCode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: self::COMMAND_NAME,
    description: 'Remove form result export files older than clear_export_files_after_days'
)]
final class CleanupExportedFormResultsCommand extends Command
{
    public const string COMMAND_NAME = 'mautic:forms:cleanup_exported_files';

    private const string CLEANUP_DAYS = 'cleanupAfterDays';

    public function __construct(
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(self::CLEANUP_DAYS, InputArgument::OPTIONAL, 'Remove exported files after days');

        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = $input->getArgument(self::CLEANUP_DAYS);
        if (!$days) {
            $days = $this->coreParametersHelper->get('clear_export_files_after_days');
        }

        $cleanUpTimestamp = new DateTimeHelper()->getUtcDateTime()->modify('-'.(int) $days.' days')->getTimestamp();

        foreach (glob($this->coreParametersHelper->get('form_export_dir').'/form_results_export_*') ?: [] as $file) {
            if (filectime($file) <= $cleanUpTimestamp) {
                @unlink($file);
            }
        }

        return ExitCode::SUCCESS;
    }
}
