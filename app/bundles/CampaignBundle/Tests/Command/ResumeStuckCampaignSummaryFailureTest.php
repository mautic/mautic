<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Command;

use Doctrine\DBAL\Exception\InvalidArgumentException as DBALInvalidArgumentException;
use Mautic\CampaignBundle\Command\ResumeStuckCampaignCommand;
use Mautic\CampaignBundle\Entity\CampaignRepository;
use Mautic\CampaignBundle\EventCollector\EventCollector;
use Mautic\CampaignBundle\Executioner\Event\ActionExecutioner;
use Mautic\CampaignBundle\Executioner\Event\ConditionExecutioner;
use Mautic\CampaignBundle\Executioner\Event\DecisionExecutioner;
use Mautic\CampaignBundle\Executioner\EventExecutioner;
use Mautic\CampaignBundle\Executioner\Logger\EventLogger;
use Mautic\CampaignBundle\Executioner\Scheduler\EventScheduler;
use Mautic\CampaignBundle\Helper\RemovedContactTracker;
use Mautic\CampaignBundle\Model\EventModel;
use Mautic\CampaignBundle\Model\SummaryModel;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\ExitCode;
use Mautic\CoreBundle\ProcessSignal\Exception\SignalCaughtException;
use Mautic\CoreBundle\ProcessSignal\ProcessSignalService;
use Mautic\CoreBundle\Service\OptimisticLockServiceInterface;
use Mautic\LeadBundle\Model\LeadModel;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ResumeStuckCampaignSummaryFailureTest extends TestCase
{
    public function testFailedSummaryUpdateKeepsTheExitCodeOfASignal(): void
    {
        $exitCode = $this->runCommand(new SignalCaughtException(ProcessSignalService::SIGTERM));

        $this->assertSame(ExitCode::TERMINATED, $exitCode);
    }

    public function testFailedSummaryUpdateKeepsTheExceptionOfTheProcessing(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Processing failed');

        $this->runCommand(new \RuntimeException('Processing failed'));
    }

    private function runCommand(\Exception $processingException): int
    {
        $campaignRepository = $this->createStub(CampaignRepository::class);
        $campaignRepository->method('getEntity')
            ->willThrowException($processingException);

        $summaryModel = $this->createMock(SummaryModel::class);
        $summaryModel->expects($this->once())
            ->method('persistSummaries')
            ->willThrowException(new DBALInvalidArgumentException('Deadlock found'));

        $eventLogger = $this->createStub(EventLogger::class);
        $eventLogger->method('getSummaryModel')
            ->willReturn($summaryModel);

        $eventExecutioner = new EventExecutioner(
            $this->createStub(EventCollector::class),
            $eventLogger,
            $this->createStub(ActionExecutioner::class),
            $this->createStub(ConditionExecutioner::class),
            $this->createStub(DecisionExecutioner::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(EventScheduler::class),
            $this->createStub(RemovedContactTracker::class),
            $this->createStub(OptimisticLockServiceInterface::class)
        );

        $command = new ResumeStuckCampaignCommand(
            $this->createStub(TranslatorInterface::class),
            $this->createStub(EventModel::class),
            $campaignRepository,
            $this->createStub(LeadModel::class),
            $eventExecutioner,
            $this->createStub(ProcessSignalService::class),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(CoreParametersHelper::class)
        );

        return $command->run(new ArrayInput(['campaign-id' => 1]), new BufferedOutput());
    }
}
