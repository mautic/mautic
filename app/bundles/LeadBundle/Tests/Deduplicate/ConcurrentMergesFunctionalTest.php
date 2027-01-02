<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Deduplicate;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Deduplicate\ContactDeduper;
use Mautic\LeadBundle\Deduplicate\ContactMerger;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\MergeRecord;
use Mautic\LeadBundle\LeadEvents;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class ConcurrentMergesFunctionalTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    private Connection $otherConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->otherConnection = DriverManager::getConnection($this->connection->getParams());
        $this->otherConnection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
    }

    protected function beforeTearDown(): void
    {
        $this->otherConnection->close();
    }

    /**
     * Two merges that both lock the end of the merge records before they add their own record wait for each other in a
     * deadlock, and one of them is lost.
     */
    public function testAMergeDoesNotBlockTheMergeRecordOfOtherContacts(): void
    {
        $winner      = $this->createContact('winner@example.com');
        $loser       = $this->createContact('loser@example.com');
        $otherWinner = $this->createContact('other-winner@example.com');
        $isStored    = false;

        $this->getDispatcher()->addListener(LeadEvents::LEAD_POST_MERGE, function () use ($otherWinner, &$isStored): void {
            $isStored = $this->storeMergeRecordOfAnotherMerge($otherWinner);
        });

        self::getContainer()->get(ContactMerger::class)->merge($winner, $loser);

        $this->assertTrue($isStored, 'The other merge can store its record while this merge is running.');
    }

    /**
     * Two merges that both store a record for a contact before they update that contact wait for each other in a
     * deadlock. So the first one must keep the second one waiting from its start.
     */
    public function testAMergeBlocksOtherMergesOfItsContactsFromItsStart(): void
    {
        $contacts          = ['winner' => $this->createContact('winner@example.com'), 'loser' => $this->createContact('loser@example.com')];
        $unblockedContacts = null;

        $this->getDispatcher()->addListener(LeadEvents::LEAD_PRE_MERGE, function () use ($contacts, &$unblockedContacts): void {
            $unblockedContacts = array_keys(array_filter($contacts, $this->storeMergeRecordOfAnotherMerge(...)));
        });

        self::getContainer()->get(ContactMerger::class)->merge($contacts['winner'], $contacts['loser']);

        $this->assertSame([], $unblockedContacts, 'Another merge of the winner or of the loser waits.');
        $this->assertTrue($this->storeMergeRecordOfAnotherMerge($contacts['winner']), 'The other merge continues once this one is done.');
    }

    /**
     * Another request merged the same two contacts after this one loaded them. This merge must not add the points and
     * the merge record again.
     */
    public function testAMergeThatAnotherRequestAlreadyDidIsSkipped(): void
    {
        $winner = $this->createContact('winner@example.com', 10);
        $loser  = $this->createContact('loser@example.com', 5);
        $this->mergeInAnotherRequest($winner, $loser);

        $this->assertSame($winner, self::getContainer()->get(ContactMerger::class)->merge($winner, $loser));

        $this->assertEquals([['id' => $winner->getId(), 'points' => 15, 'city' => null]], $this->fetchContacts());
        $this->assertSame(1, $this->em->getRepository(MergeRecord::class)->count([]));
    }

    /**
     * A form compares the fields of the returned contact with the submitted ones, and point triggers read its points, so
     * they must be those that the other request saved. The unsaved changes of this request stay.
     */
    public function testASkippedMergeReturnsTheFieldsAndPointsThatTheOtherRequestSaved(): void
    {
        $winner = $this->em->getRepository(Lead::class)->getEntity($this->createContact('winner@example.com', 10)->getId());
        $loser  = $this->createContact('loser@example.com', 5);
        $winner->addUpdatedField('firstname', 'Jane');
        $this->mergeInAnotherRequest($winner, $loser, 'Madrid');

        $contact = self::getContainer()->get(ContactMerger::class)->merge($winner, $loser);

        $fields = $contact->getProfileFields();
        $this->assertSame(['Madrid', 'Jane', 15], [$fields['city'], $fields['firstname'], $contact->getPoints()]);
    }

    /**
     * Points that this request added before the skipped merge are added to the ones that the other request saved.
     */
    public function testASkippedMergeKeepsThePointsThatAreNotSavedYet(): void
    {
        $winner = $this->createContact('winner@example.com', 10);
        $loser  = $this->createContact('loser@example.com', 5);
        $winner->adjustPoints(3);
        $this->mergeInAnotherRequest($winner, $loser);

        $contact = self::getContainer()->get(ContactMerger::class)->merge($winner, $loser);
        $this->em->getRepository(Lead::class)->saveEntity($contact);

        $this->assertSame(18, $contact->getPoints());
        $this->assertEquals([['id' => $winner->getId(), 'points' => 18, 'city' => null]], $this->fetchContacts());
    }

    /**
     * Another request merged the first of three duplicates into the second one. The third one must still get the points
     * and the city of the first one.
     */
    public function testDuplicatesKeepWhatAnotherRequestMerged(): void
    {
        $firstContact  = $this->createContact('first@example.com', 5);
        $secondContact = $this->createContact('second@example.com', 10);
        $thirdContact  = $this->createContact('third@example.com');
        $this->mergeInAnotherRequest($secondContact, $firstContact, 'Madrid');

        self::getContainer()->get(ContactDeduper::class)->mergeContacts([$firstContact, $secondContact, $thirdContact]);

        $this->assertEquals([['id' => $thirdContact->getId(), 'points' => 15, 'city' => 'Madrid']], $this->fetchContacts());
    }

    /**
     * Another request merged the same two contacts in the other direction, so only the loser is left.
     */
    public function testAMergeReturnsTheLoserWhenAnotherRequestDeletedTheWinner(): void
    {
        $winner = $this->createContact('winner@example.com', 10);
        $loser  = $this->createContact('loser@example.com', 5);
        $this->mergeInAnotherRequest($loser, $winner, 'Madrid');

        $contact = self::getContainer()->get(ContactMerger::class)->merge($winner, $loser);

        $this->assertSame($loser, $contact);
        $this->assertSame(['Madrid', 15], [$contact->getProfileFields()['city'], $contact->getPoints()]);
        $this->assertEquals([['id' => $loser->getId(), 'points' => 15, 'city' => 'Madrid']], $this->fetchContacts());
    }

    /**
     * Another request merged the second of three duplicates into the first one. The third one must still get the points
     * and the city of both.
     */
    public function testDuplicatesAreMergedWhenAnotherRequestDeletedOneInTheMiddle(): void
    {
        $firstContact  = $this->createContact('first@example.com', 5);
        $secondContact = $this->createContact('second@example.com', 10);
        $thirdContact  = $this->createContact('third@example.com');
        $this->mergeInAnotherRequest($firstContact, $secondContact, 'Madrid');

        self::getContainer()->get(ContactDeduper::class)->mergeContacts([$firstContact, $secondContact, $thirdContact]);

        $this->assertEquals([['id' => $thirdContact->getId(), 'points' => 15, 'city' => 'Madrid']], $this->fetchContacts());
    }

    private function getDispatcher(): EventDispatcherInterface
    {
        return self::getContainer()->get(EventDispatcherInterface::class);
    }

    private function createContact(string $email, int $points = 0): Lead
    {
        $contact = (new Lead())->setEmail($email)->setPoints($points);
        $this->em->persist($contact);
        $this->em->flush();

        return $contact;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetchContacts(): array
    {
        return $this->connection->fetchAllAssociative('SELECT id, points, city FROM '.$this->em->getClassMetadata(Lead::class)->getTableName());
    }

    /**
     * Does through the other connection what a merge does: it adds the points and the city of the loser to the winner,
     * stores the merge record and deletes the loser.
     */
    private function mergeInAnotherRequest(Lead $winner, Lead $loser, ?string $city = null): void
    {
        $contactTable = $this->em->getClassMetadata(Lead::class)->getTableName();

        $this->otherConnection->executeStatement("UPDATE {$contactTable} SET points = points + ?, city = ? WHERE id = ?", [$loser->getPoints(), $city, $winner->getId()]);
        $this->assertTrue($this->storeMergeRecordOfAnotherMerge($winner));
        $this->otherConnection->delete($contactTable, ['id' => $loser->getId()]);
    }

    /**
     * Stores a merge record of the contact through the other connection. Returns false when it has to wait for a lock.
     */
    private function storeMergeRecordOfAnotherMerge(Lead $winner): bool
    {
        try {
            $this->otherConnection->insert($this->em->getClassMetadata(MergeRecord::class)->getTableName(), [
                'contact_id' => $winner->getId(),
                'date_added' => '2026-01-01 00:00:00',
                'name'       => 'Other contact',
                'merged_id'  => 0,
            ]);
        } catch (LockWaitTimeoutException) {
            return false;
        }

        return true;
    }
}
