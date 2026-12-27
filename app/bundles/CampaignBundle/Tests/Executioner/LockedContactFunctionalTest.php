<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Executioner;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\LeadBundle\Entity\Lead;

final class LockedContactFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    protected $useCleanupRollback = false;

    private Connection $otherConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->otherConnection = DriverManager::getConnection($this->connection->getParams());
        $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function beforeTearDown(): void
    {
        $this->otherConnection->close();
    }

    public function testOnlyTheLockedContactWaitsForTheNextRun(): void
    {
        $contacts = [$this->createLead('Anna'), $this->createLead('Bea'), $this->createLead('Carl')];
        $campaign = $this->createCampaign('Points');
        $this->em->flush();
        foreach ($contacts as $contact) {
            $this->addContactToCampaign($contact, $campaign);
        }
        $this->createEvent('Points', $campaign, 'lead.changepoints', 'action', ['points' => 10]);
        $this->em->flush();

        $this->otherConnection->beginTransaction();
        $this->otherConnection->executeQuery(
            sprintf('SELECT id FROM %s WHERE id = ? FOR UPDATE', $this->em->getClassMetadata(Lead::class)->getTableName()),
            [$contacts[1]->getId()]
        );
        $this->triggerCampaign($campaign);
        $this->assertSame([10, 0, 10], $this->getPoints($contacts));

        $this->otherConnection->rollBack();
        $this->triggerCampaign($campaign);
        $this->assertSame([10, 10, 10], $this->getPoints($contacts));
    }

    private function triggerCampaign(Campaign $campaign): void
    {
        $this->em->clear();
        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $campaign->getId()]);
    }

    /**
     * @param Lead[] $contacts
     *
     * @return int[]
     */
    private function getPoints(array $contacts): array
    {
        $this->em->clear();

        return array_map(fn (Lead $contact): int => $this->em->find(Lead::class, $contact->getId())->getPoints(), $contacts);
    }
}
