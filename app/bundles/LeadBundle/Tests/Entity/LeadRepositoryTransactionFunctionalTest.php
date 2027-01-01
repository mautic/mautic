<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Entity;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Entity\PointsChangeLog;
use Mautic\LeadBundle\Model\LeadModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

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
     * @return iterable<string, array{bool, int|null, int, int, int[]}>
     */
    public static function provideRepeatedSaves(): iterable
    {
        yield 'the same contact is saved again' => [false, null, 10, 15, [10]];
        yield 'the contact is loaded again' => [true, null, 10, 15, [10]];
        yield 'the same contact is saved again, after its points were set' => [false, 20, 10, 30, [10]];
        yield 'the contact is loaded again, after its points were set' => [true, 20, 10, 30, [10]];
        yield 'the same contact is saved again, its points were only set' => [false, 20, 0, 20, []];
        yield 'the same contact is saved again, its points were set and then changed back' => [false, 20, -15, 5, [-15]];
        yield 'the contact is loaded again, its points were set and then changed back' => [true, 20, -15, 5, [-15]];
    }

    /**
     * @param int[] $expectedHistory
     */
    #[DataProvider('provideRepeatedSaves')]
    public function testRepeatedSaveAfterAFailedCustomFieldAddsThePointsOnce(bool $isLoadedAgain, ?int $pointsToSet, int $pointsToAdd, int $expectedPoints, array $expectedHistory): void
    {
        $contact = $this->createContact();
        $this->changePoints($contact, $pointsToSet, $pointsToAdd);
        $contact->addUpdatedField('fax', str_repeat('1', 1000));

        $this->assertNothingIsSaved($contact);
        $this->assertNothingIsSaved($contact);

        if ($isLoadedAgain) {
            $this->em->clear();
            $contact = $this->leadModel->getEntity($contact->getId());
            $this->changePoints($contact, $pointsToSet, $pointsToAdd);
        }

        $contact->addUpdatedField('fax', '1');
        $this->leadModel->saveEntity($contact);

        $this->assertPointsAndHistory($expectedPoints, $expectedHistory);
        $this->assertSame('1', $this->connection->fetchOne('SELECT fax FROM '.MAUTIC_TABLE_PREFIX.'leads'));
    }

    /**
     * Sets the points when a number is given, and adds the other points.
     */
    private function changePoints(Lead $contact, ?int $pointsToSet, int $pointsToAdd): void
    {
        if (null !== $pointsToSet) {
            $contact->setPoints($pointsToSet);
        }

        $this->addPoints($contact, $pointsToAdd);
    }

    /**
     * Saves a contact with 5 stored points and a fax number that does not fit in its column.
     */
    private function assertNothingIsSaved(Lead $contact): void
    {
        try {
            $this->leadModel->saveEntity($contact);
            $this->fail('The value does not fit in the column.');
        } catch (DriverException $exception) {
            $this->assertStringContainsString("column 'fax'", $exception->getMessage());
        }

        $this->assertPointsAndHistory(5, []);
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

    public function testPointsAddedAfterASaveCountBeforeTheNextOne(): void
    {
        $contact = $this->createContact();
        $contact->setPoints(20);
        $this->leadModel->saveEntity($contact);
        $this->addPoints($contact, 10);
        $this->assertSame(30, $contact->getPoints());

        $this->leadModel->saveEntity($contact);

        $this->assertPointsAndHistory(30, [10]);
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

    #[TestWith([10, 15], 'the points change')]
    #[TestWith([0, 5], 'the points stay the same')]
    public function testSaveHooksOfAnExtendedRepositoryRunBeforeAndAfterTheSave(int $pointsToAdd, int $expectedPoints): void
    {
        $contact = $this->createContact();
        $contact->adjustPoints($pointsToAdd);
        $repository = new class(self::getContainer()->get(ManagerRegistry::class), Lead::class) extends LeadRepository {
            /**
             * @var array<string, int>
             */
            public array $storedPointsByHook = [];

            protected function preSaveEntity(object $entity): void
            {
                $this->storedPointsByHook['before the save'] = $this->getStoredPoints();
                $entity->addUpdatedField('fax', '1');
            }

            protected function postSaveEntity($entity): void
            {
                parent::postSaveEntity($entity);
                $this->storedPointsByHook['after the save'] = $this->getStoredPoints();
            }

            private function getStoredPoints(): int
            {
                return (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT points FROM '.MAUTIC_TABLE_PREFIX.'leads');
            }
        };

        $repository->saveEntity($contact);

        $this->assertSame(['before the save' => 5, 'after the save' => $expectedPoints], $repository->storedPointsByHook);
        $this->assertSame('1', $this->connection->fetchOne('SELECT fax FROM '.MAUTIC_TABLE_PREFIX.'leads'));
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
