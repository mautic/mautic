<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Command;

use Mautic\CoreBundle\Helper\ExitCode;
use Mautic\CoreBundle\ProcessSignal\Exception\SignalCaughtException;
use Mautic\CoreBundle\ProcessSignal\ProcessSignalService;
use Mautic\CoreBundle\Twig\Helper\FormatterHelper;
use Mautic\FormBundle\Entity\FormExportSchedulerRepository;
use Mautic\FormBundle\Event\FormExportEmailSentEvent;
use Mautic\FormBundle\Event\FormExportPrepareFileEvent;
use Mautic\FormBundle\Event\FormExportSendEmailEvent;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[AsCommand(
    name: FormScheduledExportCommand::COMMAND_NAME,
    description: 'Export form results which are scheduled in the `form_export_scheduler` table.'
)]
final class FormScheduledExportCommand extends Command
{
    public const string COMMAND_NAME = 'mautic:forms:scheduled_export';

    private const int PICK_SCHEDULED_EXPORTS_LIMIT = 10;

    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly FormatterHelper $formatterHelper,
        private readonly ProcessSignalService $processSignalService,
        private readonly FormExportSchedulerRepository $formExportSchedulerRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            '--ids',
            null,
            InputOption::VALUE_REQUIRED,
            'Comma separated form_export_scheduler ids.'
        );

        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->processSignalService->registerSignalHandler(
            fn (int $signal) => $output->writeln(sprintf('Signal %d caught.', $signal))
        );

        $ids = $this->formatterHelper->simpleCsvToArray($input->getOption('ids'), 'int');

        $formExportSchedulers = [] !== $ids
            ? $this->formExportSchedulerRepository->findBy(['id' => $ids])
            : $this->formExportSchedulerRepository->findBy([], [], self::PICK_SCHEDULED_EXPORTS_LIMIT);

        $count = 0;

        try {
            foreach ($formExportSchedulers as $formExportScheduler) {
                $prepareFileEvent = new FormExportPrepareFileEvent($formExportScheduler);
                $this->eventDispatcher->dispatch($prepareFileEvent);

                $sendEmailEvent = new FormExportSendEmailEvent($formExportScheduler);
                $sendEmailEvent->setFilePath($prepareFileEvent->getFilePath());
                $this->eventDispatcher->dispatch($sendEmailEvent);

                $emailSentEvent = new FormExportEmailSentEvent($formExportScheduler);
                $emailSentEvent->setFilePath($prepareFileEvent->getFilePath());
                $this->eventDispatcher->dispatch($emailSentEvent);

                ++$count;
            }

            $output->writeln('Form results export email(s) sent: '.$count);

            return ExitCode::SUCCESS;
        } catch (SignalCaughtException) {
            return ExitCode::TERMINATED;
        }
    }
}
