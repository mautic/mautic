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
use PHPUnit\Framework\Attributes\DataProvider;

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

    public function testRepeatedSaveAfterAFailedPointsQuerySavesTheHistoryEntryToo(): void
    {
        $contact = $this->createContact();
        $this->addPoints($contact, 10);
        $this->updateStoredPoints(2147483647);

        try {
            $this->leadModel->saveEntity($contact);
            $this->fail('The points do not fit in the column.');
        } catch (DriverException $exception) {
            $this->assertStringContainsString("column 'points'", $exception->getMessage());
        }

        $this->assertPointsAndHistory(2147483647, []);

        $this->updateStoredPoints(5);
        $this->leadModel->saveEntity($contact);

        $this->assertPointsAndHistory(15, [10]);
    }

    /**
     * @return iterable<string, array{bool, int|null, int}>
     */
    public static function provideRepeatedSaves(): iterable
    {
        yield 'the same contact is saved again' => [false, null, 15];
        yield 'the contact is loaded again' => [true, null, 15];
        yield 'the same contact is saved again, after its points were set' => [false, 20, 30];
        yield 'the contact is loaded again, after its points were set' => [true, 20, 30];
    }

    #[DataProvider('provideRepeatedSaves')]
    public function testRepeatedSaveAfterAFailedCustomFieldAddsThePointsOnce(bool $isLoadedAgain, ?int $pointsToSet, int $expectedPoints): void
    {
        $contact = $this->createContact();
        $this->changePoints($contact, $pointsToSet);
        $contact->addUpdatedField('fax', str_repeat('1', 1000));

        try {
            $this->leadModel->saveEntity($contact);
            $this->fail('The value does not fit in the column.');
        } catch (DriverException $exception) {
            $this->assertStringContainsString("column 'fax'", $exception->getMessage());
        }

        $this->assertPointsAndHistory(5, []);

        if ($isLoadedAgain) {
            $this->em->clear();
            $contact = $this->leadModel->getEntity($contact->getId());
            $this->changePoints($contact, $pointsToSet);
        }

        $contact->addUpdatedField('fax', '1');
        $this->leadModel->saveEntity($contact);

        $this->assertPointsAndHistory($expectedPoints, [10]);
        $this->assertSame('1', $this->connection->fetchOne('SELECT fax FROM '.MAUTIC_TABLE_PREFIX.'leads'));
    }

    /**
     * Sets the points when a number is given, and adds 10 points.
     */
    private function changePoints(Lead $contact, ?int $pointsToSet): void
    {
        if (null !== $pointsToSet) {
            $contact->setPoints($pointsToSet);
        }

        $this->addPoints($contact, 10);
    }

    public function testPointsOfANewContactAreSavedWithTheirHistoryEntry(): void
    {
        $contact = new Lead();
        $this->addPoints($contact, 10);
        $this->leadModel->saveEntity($contact);

        $this->assertPointsAndHistory(10, [10]);
        $this->assertSame(10, $contact->getPoints());
    }

    public function testPointsAddedToPointsThatWereJustSetAreSaved(): void
    {
        $contact = $this->createContact();
        $contact->setPoints(20);
        $this->addPoints($contact, 10);
        $this->leadModel->saveEntity($contact);

        $this->assertPointsAndHistory(30, [10]);
        $this->assertSame(30, $contact->getPoints());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function provideChangesBackToTheLoadedPoints(): iterable
    {
        yield 'the points are set and subtracted, as two actions of a form do' => [15, -10];
        yield 'the points are set' => [5, 0];
    }

    /**
     * The contact was loaded with 5 points and has 15 after the first save.
     */
    #[DataProvider('provideChangesBackToTheLoadedPoints')]
    public function testPointsChangedBackToTheLoadedPointsAreSaved(int $pointsToSet, int $pointsToAdd): void
    {
        $contact = $this->createContact();
        $contact->adjustPoints(10);
        $this->leadModel->saveEntity($contact);
        $this->assertPointsAndHistory(15, []);

        $contact->setPoints($pointsToSet);
        $contact->adjustPoints($pointsToAdd);
        $this->leadModel->saveEntity($contact);

        $this->assertPointsAndHistory(5, []);
        $this->assertSame(5, $contact->getPoints());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function providePointsToDivide(): iterable
    {
        yield 'half a point' => [21, 11];
        yield 'half a point below zero' => [-21, -11];
        yield 'no remainder' => [20, 10];
    }

    /**
     * The points are rounded as the database rounds them when it divides the stored points.
     */
    #[DataProvider('providePointsToDivide')]
    public function testPointsDividedAfterTheyWereJustSetAreRounded(int $points, int $expectedPoints): void
    {
        $contact = $this->createContact();
        $contact->setPoints($points);
        $contact->adjustPoints(2, Lead::POINTS_DIVIDE);
        $this->leadModel->saveEntity($contact);

        $this->assertPointsAndHistory($expectedPoints, []);
        $this->assertSame($expectedPoints, $contact->getPoints());

        $contact->setPoints($points);
        $this->leadModel->saveEntity($contact);
        $contact->adjustPoints(2, Lead::POINTS_DIVIDE);
        $this->leadModel->saveEntity($contact);

        $this->assertPointsAndHistory($expectedPoints, []);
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

    private function updateStoredPoints(int $points): void
    {
        $this->connection->executeStatement('UPDATE '.MAUTIC_TABLE_PREFIX.'leads SET points = ?', [$points]);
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
