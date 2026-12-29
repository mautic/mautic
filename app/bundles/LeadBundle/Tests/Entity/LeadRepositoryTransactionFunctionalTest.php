<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Entity;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\PointsChangeLog;
use Mautic\LeadBundle\Model\LeadModel;

final class LeadRepositoryTransactionFunctionalTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    private LeadModel $leadModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leadModel = self::getContainer()->get(LeadModel::class);
    }

    public function testRepeatedSaveAfterAnErrorAddsThePointsAndTheirHistoryEntryOnce(): void
    {
        $contact = $this->createContact();
        $this->addPoints($contact, 10);

        $otherConnection = DriverManager::getConnection($this->connection->getParams());
        $otherConnection->beginTransaction();
        $otherConnection->fetchOne('SELECT id FROM '.MAUTIC_TABLE_PREFIX.'leads WHERE id = ? LOCK IN SHARE MODE', [$contact->getId()]);
        $this->connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $this->leadModel->saveEntity($contact);
            $this->fail('The contact is locked, so its points cannot be saved.');
        } catch (LockWaitTimeoutException) {
        } finally {
            $otherConnection->close();
        }

        $this->assertPointsAndHistory(5, []);

        $this->leadModel->saveEntity($contact);

        $this->assertPointsAndHistory(15, [10]);
        $this->assertSame(15, $contact->getPoints());
    }

    public function testNoHistoryEntryIsLeftWhenThePointsQueryFails(): void
    {
        $contact = $this->createContact();
        $this->addPoints($contact, 2147483647);

        try {
            $this->leadModel->saveEntity($contact);
            $this->fail('The points do not fit in the column.');
        } catch (DriverException) {
        }

        $this->assertPointsAndHistory(5, []);
    }

    /**
     * Returns a saved contact with 5 points and no history entry.
     */
    private function createContact(): Lead
    {
        $contact = new Lead();
        $contact->setPoints(5);
        $this->leadModel->saveEntity($contact);

        return $contact;
    }

    private function addPoints(Lead $contact, int $points): void
    {
        $contact->adjustPoints($points);
        $contact->addPointsChangeLogEntry('test', 'Test', 'points added', $points, new IpAddress('127.0.0.1'));
    }

    /**
     * Checks the points of the only contact and the points of its history entries in the database.
     *
     * @param int[] $expectedHistory
     */
    private function assertPointsAndHistory(int $expectedPoints, array $expectedHistory): void
    {
        $this->assertSame($expectedPoints, (int) $this->connection->fetchOne('SELECT points FROM '.MAUTIC_TABLE_PREFIX.'leads'));
        $this->assertSame(
            $expectedHistory,
            array_map(intval(...), $this->connection->fetchFirstColumn('SELECT delta FROM '.$this->em->getClassMetadata(PointsChangeLog::class)->getTableName()))
        );
    }
}
