<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Model;

use Doctrine\DBAL\Exception\InvalidArgumentException as DBALInvalidArgumentException;
use Doctrine\ORM\EntityManagerInterface;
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

    private bool $databaseFails = true;

    /**
     * @var array<int|false>
     */
    private array $summarizedHours = [];

    #[DataProvider('provideLoggerFailures')]
    public function testFailedAutomaticUpdateKeepsTheHoursForTheNextOne(?\Throwable $loggerFailure): void
    {
        $repository = $this->configureRepository(Summary::class);
        $this->connection->method('executeStatement')->willReturnCallback(
            function (string $sql): int {
                if ($this->databaseFails) {
                    throw new DBALInvalidArgumentException('Update failed');
                }
                if (str_starts_with($sql, 'INSERT') && preg_match('/BETWEEN "([^"]+)"/', $sql, $match)) {
                    $this->summarizedHours[] = strtotime($match[1]);
                }

                return 1;
            }
        );

        $logger = $this->createMock(LoggerInterface::class);
        $error  = $logger->expects($this->once())
            ->method('error')
            ->with('CAMPAIGN: Could not update the campaign summary: Update failed');
        if ($loggerFailure) {
            $error->willThrowException($loggerFailure);
        }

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

        $hours = range(3600, 100 * 3600, 3600);
        $model->updateSummary($this->createLogs($hours));

        $this->databaseFails = false;
        $model->persistSummaries();
        $this->assertSame($hours, $this->summarizedHours);
    }

    /**
     * @return iterable<string, array{?\Throwable}>
     */
    public static function provideLoggerFailures(): iterable
    {
        yield 'the error is logged' => [null];
        yield 'the error cannot be logged' => [new \UnexpectedValueException('The log file could not be opened')];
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

        return array_map(
            static fn (int $timestamp): LeadEventLog => (new LeadEventLog())
                ->setCampaign($campaign)
                ->setEvent($event)
                ->setDateTriggered(new \DateTime('@'.$timestamp)),
            $timestamps
        );
    }
}
