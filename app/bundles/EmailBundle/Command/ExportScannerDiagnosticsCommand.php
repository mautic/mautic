<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Command;

use Mautic\EmailBundle\Diagnostics\ScannerDiagnosticsAggregator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(
    name: self::COMMAND_NAME,
    description: 'Export anonymised aggregates of the email scanner diagnostics',
    help: <<<'TXT'
The <info>%command.name%</info> command summarises the data collected when "Collect email scanner diagnostics" is enabled.

The export holds aggregates only: counts, shares and histograms. It has no contact, email or link IDs, no hashes, no IP addresses
or network prefixes and no full user agents. Any group of fewer than <info>--min-group-size</info> sends is left out or merged into "other".

Sends are split in two groups:
  <comment>honeypot</comment>     the hidden link of the email was requested, so a scanner almost certainly followed its links
  <comment>no_honeypot</comment>  everyone else. This is uncertain, not human: a scanner may not have followed the hidden link

Nothing is sent anywhere. Review the output before you share it.

<info>php %command.full_name% --since=2026-01-01 --format=csv --output=scanner-diagnostics.csv</info>
TXT
)]
final class ExportScannerDiagnosticsCommand extends Command
{
    public const COMMAND_NAME = 'mautic:email:scanner-diagnostics:export';

    private const FORMATS = ['json', 'csv'];

    public function __construct(
        private readonly ScannerDiagnosticsAggregator $aggregator,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('since', null, InputOption::VALUE_REQUIRED, $this->translator->trans('mautic.email.scanner_diagnostics.export.option.since'))
            ->addOption('email-id', null, InputOption::VALUE_REQUIRED, $this->translator->trans('mautic.email.scanner_diagnostics.export.option.email_id'))
            ->addOption('format', null, InputOption::VALUE_REQUIRED, $this->translator->trans('mautic.email.scanner_diagnostics.export.option.format'), 'json')
            ->addOption('min-group-size', null, InputOption::VALUE_REQUIRED, $this->translator->trans('mautic.email.scanner_diagnostics.export.option.min_group_size'), '5')
            ->addOption('output', null, InputOption::VALUE_REQUIRED, $this->translator->trans('mautic.email.scanner_diagnostics.export.option.output'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $format = strtolower((string) $input->getOption('format'));
        if (!in_array($format, self::FORMATS, true)) {
            $io->error($this->translator->trans('mautic.email.scanner_diagnostics.export.invalid_format', ['%formats%' => implode(', ', self::FORMATS)]));

            return Command::INVALID;
        }

        $minGroupSize = filter_var($input->getOption('min-group-size'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (false === $minGroupSize) {
            $io->error($this->translator->trans('mautic.email.scanner_diagnostics.export.invalid_min_group_size'));

            return Command::INVALID;
        }

        $emailId = null;
        if (null !== $input->getOption('email-id')) {
            $emailId = filter_var($input->getOption('email-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if (false === $emailId) {
                $io->error($this->translator->trans('mautic.email.scanner_diagnostics.export.invalid_email_id'));

                return Command::INVALID;
            }
        }

        $since = null;
        if (null !== $input->getOption('since')) {
            $since = $this->parseDate((string) $input->getOption('since'));

            if (null === $since) {
                $io->error($this->translator->trans('mautic.email.scanner_diagnostics.export.invalid_date'));

                return Command::INVALID;
            }
        }

        $report   = $this->aggregator->aggregate($since, $emailId, $minGroupSize);
        $contents = 'csv' === $format ? $this->toCsv($report) : json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";

        $file = $input->getOption('output');

        if (null === $file) {
            $output->write($contents, false, OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        }

        try {
            $written = file_put_contents((string) $file, $contents);
        } catch (\Throwable $exception) {
            $io->error($this->translator->trans('mautic.email.scanner_diagnostics.export.write_failed', ['%file%' => $file]).' '.$exception->getMessage());

            return Command::FAILURE;
        }

        if (false === $written) {
            $io->error($this->translator->trans('mautic.email.scanner_diagnostics.export.write_failed', ['%file%' => $file]));

            return Command::FAILURE;
        }

        $io->success($this->translator->trans('mautic.email.scanner_diagnostics.export.written', ['%file%' => $file]));

        return Command::SUCCESS;
    }

    private function parseDate(string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        return false !== $date && $date->format('Y-m-d') === $value ? $date : null;
    }

    /**
     * @param array<string, mixed> $report
     */
    private function toCsv(array $report): string
    {
        $rows = [];

        foreach (['generated_at', 'since', 'filtered_to_one_email', 'min_group_size', 'emails_below_min_group_size'] as $key) {
            $rows[] = ['report', '', $key, $this->scalar($report[$key])];
        }

        $scopes = ['overall' => $report['overall']] + $report['emails'];

        foreach ($scopes as $scope => $groups) {
            foreach ($groups as $group => $figures) {
                $flat = [];
                $this->flatten($figures, '', $flat);

                foreach ($flat as $name => $value) {
                    $rows[] = [$scope, $group, $name, $value];
                }
            }
        }

        $file = new \SplTempFileObject();
        $file->fputcsv(['scope', 'group', 'metric', 'value'], ',', '"', '');

        foreach ($rows as $row) {
            $file->fputcsv($row, ',', '"', '');
        }

        $file->rewind();
        $csv = '';

        while (!$file->eof()) {
            $csv .= $file->fgets();
        }

        return $csv;
    }

    /**
     * @param array<int|string, mixed>        $data
     * @param array<string, string|int|float> $flat
     */
    private function flatten(array $data, string $prefix, array &$flat): void
    {
        foreach ($data as $key => $value) {
            $path = '' === $prefix ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $this->flatten($value, $path, $flat);

                continue;
            }

            $flat[$path] = $this->scalar($value);
        }
    }

    /**
     * A value that starts with one of these is a formula when the CSV is opened in a spreadsheet.
     */
    private function csvSafe(string $value): string
    {
        return '' !== $value && str_contains('=+-@', $value[0]) ? "'".$value : $value;
    }

    private function scalar(mixed $value): string|int|float
    {
        return match (true) {
            null === $value => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => $value,
            default => $this->csvSafe((string) $value),
        };
    }
}
