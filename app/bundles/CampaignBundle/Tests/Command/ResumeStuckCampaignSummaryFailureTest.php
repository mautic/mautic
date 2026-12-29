<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Command;

use Doctrine\DBAL\Exception\InvalidArgumentException as DBALInvalidArgumentException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Mautic\CampaignBundle\Command\ResumeStuckCampaignCommand;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\CampaignRepository;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Entity\LeadEventLogRepository;
use Mautic\CampaignBundle\Entity\Summary;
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
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\ProcessSignal\Exception\SignalCaughtException;
use Mautic\CoreBundle\ProcessSignal\ProcessSignalService;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Service\OptimisticLockServiceInterface;
use Mautic\CoreBundle\Test\Doctrine\RepositoryConfiguratorTrait;
use Mautic\LeadBundle\Model\LeadModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ResumeStuckCampaignSummaryFailureTest extends TestCase
{
    use RepositoryConfiguratorTrait;

    /**
     * @return iterable<string, array{\Exception}>
     */
    public static function provideSummaryExceptions(): iterable
    {
        yield 'database error' => [new DBALInvalidArgumentException('Update failed')];
        yield 'optimistic lock' => [new OptimisticLockException('Update failed', null)];
    }

    #[DataProvider('provideSummaryExceptions')]
    public function testFailedSummaryUpdateKeepsTheExitCodeOfASignal(\Exception $summaryException): void
    {
        $exitCode = $this->runCommand(new SignalCaughtException(ProcessSignalService::SIGTERM), $summaryException);

        $this->assertSame(ExitCode::TERMINATED, $exitCode);
    }

    #[DataProvider('provideSummaryExceptions')]
    public function testFailedSummaryUpdateKeepsTheExceptionOfTheProcessing(\Exception $summaryException): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Processing failed');

        $this->runCommand(new \RuntimeException('Processing failed'), $summaryException);
    }

    private function runCommand(\Exception $processingException, \Exception $summaryException): int
    {
        $campaignRepository = $this->createStub(CampaignRepository::class);
        $campaignRepository->method('getEntity')
            ->willThrowException($processingException);

        $summaryModel = $this->createSummaryModel($summaryException);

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

    private function createSummaryModel(\Exception $summaryException): SummaryModel
    {
        $repository = $this->configureRepository(Summary::class);
        $this->connection->method('executeStatement')
            ->willThrowException($summaryException);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('CAMPAIGN: Could not update the campaign summary: Update failed');

        $summaryModel = new SummaryModel(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(CorePermissions::class),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(TranslatorInterface::class),
            $this->createStub(UserHelper::class),
            $logger,
            $this->createStub(CoreParametersHelper::class),
        );
        $summaryModel->autowireSummaryModel($repository, $this->createStub(LeadEventLogRepository::class));

        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getId')->willReturn(1);
        $event = $this->createStub(Event::class);
        $event->method('getId')->willReturn(2);
        $summaryModel->updateSummary([
            (new LeadEventLog())
                ->setCampaign($campaign)
                ->setEvent($event)
                ->setDateTriggered(new \DateTime()),
        ]);

        return $summaryModel;
    }
}
