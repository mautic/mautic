<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Executioner;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\ScheduledEvent;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class LockedContactFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    protected $useCleanupRollback = false;

    private Connection $otherConnection;

    private Campaign $campaign;

    /**
     * @var Lead[]
     */
    private array $contacts;

    protected function setUp(): void
    {
        parent::setUp();

        $this->otherConnection = DriverManager::getConnection($this->connection->getParams());
        $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        $this->contacts = [$this->createLead('Anna'), $this->createLead('Bea'), $this->createLead('Carl')];
        $this->campaign = $this->createCampaign('Points');
        $this->em->flush();
        foreach ($this->contacts as $contact) {
            $this->addContactToCampaign($contact, $this->campaign);
        }
    }

    protected function beforeTearDown(): void
    {
        $this->otherConnection->close();
    }

    public function testOnlyTheLockedContactWaitsForTheNextRun(): void
    {
        $this->createPointsEvent(1, 'immediate');

        $this->lockContact($this->contacts[1]);
        $this->triggerCampaign();
        $this->assertSame([10, 0, 10], $this->getPoints());

        $this->otherConnection->rollBack();
        $this->triggerCampaign();
        $this->assertSame([10, 10, 10], $this->getPoints());
    }

    #[DataProvider('provideTriggerModes')]
    public function testLockedContactWaitsWithAllStartingEvents(string $triggerMode, string $releasingEventName): void
    {
        $this->createPointsEvent(1, $triggerMode);
        $this->createPointsEvent(2, 'immediate');
        self::getContainer()->get(EventDispatcherInterface::class)->addListener($releasingEventName, function (): void {
            if ($this->otherConnection->isTransactionActive()) {
                $this->otherConnection->rollBack();
            }
        });

        $this->lockContact($this->contacts[1]);
        $this->triggerCampaign();
        $this->assertSame([2, 0, 2], $this->countLogs());

        $this->triggerCampaign();
        $this->assertSame([2, 2, 2], $this->countLogs());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideTriggerModes(): iterable
    {
        yield 'the first event runs at once' => ['immediate', CampaignEvents::ON_EVENT_EXECUTED_BATCH];
        yield 'the first event has a delay' => ['interval', CampaignEvents::ON_EVENT_SCHEDULED_BATCH];
    }

    public function testOnlySavedSchedulesAreAnnouncedAndCounted(): void
    {
        $this->createPointsEvent(1, 'interval');
        $announcedNames = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(CampaignEvents::ON_EVENT_SCHEDULED, static function (ScheduledEvent $event) use (&$announcedNames): void {
            $announcedNames[] = $event->getLog()->getLead()->getFirstname();
        });

        $this->lockContact($this->contacts[1]);
        $output = $this->triggerCampaign();

        $this->assertSame([1, 0, 1], $this->countLogs());
        $this->assertSame(['Anna', 'Carl'], $announcedNames);
        $this->assertStringContainsString('2 total events were scheduled', $output);
    }

    private function createPointsEvent(int $order, string $triggerMode): void
    {
        $event = $this->createEvent("Points {$order}", $this->campaign, 'lead.changepoints', 'action', ['points' => 10]);
        $event->setOrder($order);
        $event->setTriggerMode($triggerMode);
        $event->setTriggerIntervalUnit('d');
        $this->em->flush();
    }

    /**
     * Keeps the row of a contact locked, as another process does while it saves the contact.
     */
    private function lockContact(Lead $contact): void
    {
        $this->otherConnection->beginTransaction();
        $this->otherConnection->executeQuery(
            sprintf('SELECT id FROM %s WHERE id = ? FOR UPDATE', $this->em->getClassMetadata(Lead::class)->getTableName()),
            [$contact->getId()]
        );
    }

    private function triggerCampaign(): string
    {
        $this->em->clear();

        return $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $this->campaign->getId()])->getDisplay();
    }

    /**
     * @return int[]
     */
    private function getPoints(): array
    {
        $this->em->clear();

        return array_map(fn (Lead $contact): int => $this->em->find(Lead::class, $contact->getId())->getPoints(), $this->contacts);
    }

    /**
     * @return int[]
     */
    private function countLogs(): array
    {
        return array_map(fn (Lead $contact): int => $this->em->getRepository(LeadEventLog::class)->count(['lead' => $contact->getId()]), $this->contacts);
    }
}
