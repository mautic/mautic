<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Model;

use Doctrine\DBAL\Exception\InvalidArgumentException as DBALInvalidArgumentException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Entity\LeadEventLogRepository;
use Mautic\CampaignBundle\Entity\Summary;
use Mautic\CampaignBundle\Model\SummaryModel;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Test\Doctrine\RepositoryConfiguratorTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SummaryModelTest extends TestCase
{
    use RepositoryConfiguratorTrait;

    private ?\Exception $databaseFailure = null;

    /**
     * The number of updates that still work before the database fails.
     */
    private int $remainingUpdates = 0;

    /**
     * @var array<int|false>
     */
    private array $summarizedHours = [];

    /**
     * @var string[]
     */
    private array $hoursCheckedForLogs = [];

    /**
     * @var int[]
     */
    private array $eventsCheckedForLogs = [];

    #[DataProvider('provideFailures')]
    public function testFailedAutomaticUpdateKeepsTheHoursForTheNextOne(\Exception $databaseFailure, ?\Throwable $loggerFailure): void
    {
        $this->databaseFailure = $databaseFailure;
        $model                 = $this->createModel($this->createLoggerForOneFailure($loggerFailure));

        $hours = range(3600, 100 * 3600, 3600);
        $model->updateSummary($this->createLogs($hours));
        $this->assertSame([], $this->summarizedHours);

        $this->databaseFailure = null;
        $model->persistSummaries();
        $this->assertSame($hours, $this->summarizedHours);
    }

    #[DataProvider('provideFailures')]
    public function testFailedFinalUpdateIsLogged(\Exception $databaseFailure, ?\Throwable $loggerFailure): void
    {
        $this->databaseFailure = $databaseFailure;
        $model                 = $this->createModel($this->createLoggerForOneFailure($loggerFailure));

        $model->updateSummary($this->createLogs([3600]));
        $model->persistSummaries();
        $this->assertSame([], $this->summarizedHours);
    }

    /**
     * @return iterable<string, array{\Exception, ?\Throwable}>
     */
    public static function provideFailures(): iterable
    {
        yield 'database error' => [new DBALInvalidArgumentException('Update failed'), null];
        yield 'optimistic lock' => [new OptimisticLockException('Update failed', null), null];
        yield 'database error that cannot be logged' => [new DBALInvalidArgumentException('Update failed'), new \UnexpectedValueException('The log file could not be opened')];
    }

    public function testHoursSavedBeforeAFailureAreNotSavedAgain(): void
    {
        $this->databaseFailure  = new DBALInvalidArgumentException('Update failed');
        $this->remainingUpdates = 60;
        $model                  = $this->createModel($this->createLoggerForOneFailure());

        $hours = range(3600, 100 * 3600, 3600);
        $model->updateSummary($this->createLogs($hours));
        $this->assertSame(array_slice($hours, 0, 60), $this->summarizedHours);

        $this->databaseFailure = null;
        $model->persistSummaries();
        $this->assertSame($hours, $this->summarizedHours);
    }

    public function testOnlyAnHourThatALogHasLeftIsCheckedForLogs(): void
    {
        $model = $this->createModel($this->createStub(LoggerInterface::class));

        [$new, $moved, $sameHour] = $this->createLogs([3600, 2 * 3600, 5 * 3600]);
        $moved->setDateTriggered(new \DateTime('@'.(4 * 3600)));
        $sameHour->setDateTriggered(new \DateTime('@'.(5 * 3600 + 60)));

        $model->updateSummary([$new, $moved, $sameHour]);
        $model->persistSummaries();

        $this->assertSame([3600, 4 * 3600, 2 * 3600, 5 * 3600], $this->summarizedHours);
        $this->assertSame([date('Y-m-d H:i:s', 2 * 3600)], $this->hoursCheckedForLogs);
    }

    public function testAnHourALogHasLeftIsCheckedAlsoWhenAnotherLogIsInIt(): void
    {
        $model = $this->createModel($this->createStub(LoggerInterface::class));

        [$moved, $new] = $this->createLogs([3600, 3600]);
        $moved->setDateTriggered(new \DateTime('@'.(2 * 3600)));

        $model->updateSummary([$moved, $new]);
        $model->persistSummaries();

        $this->assertSame([date('Y-m-d H:i:s', 3600)], $this->hoursCheckedForLogs);
    }

    public function testTheHourOfARedirectedLogIsCheckedForBothEventsWhenItIsExecutedLater(): void
    {
        $model = $this->createModel($this->createStub(LoggerInterface::class));

        [$log]    = $this->createLogs([3600]);
        $newEvent = $this->createStub(Event::class);
        $newEvent->method('getId')->willReturn(3);

        // The summary is saved between the redirection and the execution
        $log->setEvent($newEvent);
        $model->updateSummary([$log]);
        $model->persistSummaries();
        $this->assertSame([2], $this->eventsCheckedForLogs);

        $this->eventsCheckedForLogs = [];
        $log->setDateTriggered(new \DateTime('@'.(2 * 3600)));
        $model->updateSummary([$log]);
        $model->persistSummaries();
        $this->assertSame([2, 3], $this->eventsCheckedForLogs);
        $this->assertSame([date('Y-m-d H:i:s', 3600)], array_unique($this->hoursCheckedForLogs));
    }

    private function createModel(LoggerInterface $logger): SummaryModel
    {
        $repository = $this->configureRepository(Summary::class);
        $this->connection->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params = []): int {
                if ($this->databaseFailure && 0 === $this->remainingUpdates--) {
                    throw $this->databaseFailure;
                }
                if (str_starts_with($sql, 'DELETE')) {
                    $this->hoursCheckedForLogs[]  = $params['dateFrom'];
                    $this->eventsCheckedForLogs[] = $params['eventId'];
                } elseif (str_starts_with($sql, 'INSERT') && preg_match('/BETWEEN "([^"]+)"/', $sql, $match)) {
                    $this->summarizedHours[] = strtotime($match[1]);
                }

                return 1;
            }
        );

        $model = new SummaryModel(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(CorePermissions::class),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(TranslatorInterface::class),
            $this->createStub(UserHelper::class),
            $logger,
            $this->createStub(CoreParametersHelper::class),
        );
        $model->autowireSummaryModel($repository, $this->createStub(LeadEventLogRepository::class));

        return $model;
    }

    private function createLoggerForOneFailure(?\Throwable $loggerFailure = null): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $error  = $logger->expects($this->once())
            ->method('error')
            ->with('CAMPAIGN: Could not update the campaign summary: Update failed');
        if ($loggerFailure) {
            $error->willThrowException($loggerFailure);
        }

        return $logger;
    }

    /**
     * @param int[] $timestamps
     *
     * @return LeadEventLog[]
     */
    private function createLogs(array $timestamps): array
    {
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getId')->willReturn(1);
        $event = $this->createStub(Event::class);
        $event->method('getId')->willReturn(2);
        $event->method('getCampaign')->willReturn($campaign);

        return array_map(
            static fn (int $timestamp): LeadEventLog => (new LeadEventLog())
                ->setCampaign($campaign)
                ->setEvent($event)
                ->setDateTriggered(new \DateTime('@'.$timestamp)),
            $timestamps
        );
    }
}
