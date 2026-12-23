<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Deduplicate;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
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

    private function getDispatcher(): EventDispatcherInterface
    {
        return self::getContainer()->get(EventDispatcherInterface::class);
    }

    private function createContact(string $email): Lead
    {
        $contact = (new Lead())->setEmail($email);
        $this->em->persist($contact);
        $this->em->flush();

        return $contact;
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
