<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Mautic\CacheBundle\Cache\CacheProviderInterface;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\DTO\SendCursor;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Helper\SendCursorStore;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Console\Output\BufferedOutput;

final class BroadcastSendCursorTest extends MauticMysqlTestCase
{
    /**
     * A rescan interval longer than any test, so consecutive runs share one rescan slot.
     */
    private const int RESCAN_INTERVAL = PHP_INT_MAX;

    /**
     * A rescan interval shorter than the time left before an end date two years ahead, so a run with that end date starts from the cursor.
     */
    private const int END_DATE_RESCAN_INTERVAL = 31536000;

    private const array TESTS_WITH_AN_END_DATE = [
        'testPassReadsBelowTheCursorBeforeItEndsWhenTheEmailHasAnEndDate',
        'testFinishedEmailIsReadFromTheLowestContactOncePerInterval',
        'testFinishedEmailSendsToNewContactsAtOnce',
    ];

    /**
     * Enables the query logger, so the tests can read the bounds of each fetch.
     *
     * @var array<string, mixed>
     */
    protected array $clientOptions = ['debug' => true];

    private DebugDataHolder $debugDataHolder;

    private EmailModel $emailModel;

    protected function setUp(): void
    {
        if ('testCursorIsOffByDefault' !== $this->name()) {
            $this->configParams['email_broadcast_cursor_enabled'] = true;
        }
        $this->configParams['email_broadcast_cursor_rescan_interval'] = in_array($this->name(), self::TESTS_WITH_AN_END_DATE, true) ? self::END_DATE_RESCAN_INTERVAL : self::RESCAN_INTERVAL;

        parent::setUp();

        self::getContainer()->get(CacheProviderInterface::class)->clear();

        $debugDataHolder = self::getContainer()->get('doctrine.debug_data_holder');
        $this->assertInstanceOf(DebugDataHolder::class, $debugDataHolder);
        $this->debugDataHolder = $debugDataHolder;

        $this->emailModel = self::getContainer()->get(EmailModel::class);
    }

    /**
     * Checks that each batch of a run starts right above the highest contact the previous batch sent.
     */
    public function testEachBatchStartsAboveTheLastContactSent(): void
    {
        [$email, $segment, $contactIds] = $this->createSend(25);

        $this->debugDataHolder->reset();
        [$sentCount] = $this->emailModel->sendEmailToLists($email, [$segment], 25, 10, new BufferedOutput());

        $this->assertSame(25, $sentCount);
        $this->assertSame([25, 25], $this->countStats($email));
        $this->assertSame([null, $contactIds[9] + 1, $contactIds[19] + 1], $this->getCursorFetchBounds());
    }

    /**
     * Checks that two threads with the cursor send every contact exactly once between them.
     */
    public function testThreadsSendEachContactOnce(): void
    {
        [$email, $segment] = $this->createSend(25);

        [$first]  = $this->emailModel->sendEmailToLists($email, [$segment], null, 10, new BufferedOutput(), null, null, 2, 1);
        [$second] = $this->emailModel->sendEmailToLists($email, [$segment], null, 10, new BufferedOutput(), null, null, 2, 2);

        $this->assertSame(25, $first + $second);
        $this->assertSame([25, 25], $this->countStats($email));
    }

    /**
     * Checks that each run continues where the previous run of the same thread stopped, and sends each contact once.
     */
    public function testRunsContinueWhereTheLastRunStopped(): void
    {
        [$email, $segment, $contactIds] = $this->createSend(25);

        [$first] = $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());
        $this->debugDataHolder->reset();
        [$second] = $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());
        $bounds   = $this->getCursorFetchBounds();
        [$third]  = $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());

        $this->assertSame([10, 10, 5], [$first, $second, $third]);
        $this->assertSame([25, 25], $this->countStats($email));
        $this->assertSame($contactIds[9] + 1, $bounds[0]);
    }

    /**
     * Checks that a contact that becomes pending below the cursor waits for the next rescan, and is sent once it is due.
     */
    public function testContactsBelowTheCursorWaitForTheRescan(): void
    {
        [$email, $segment, $contactIds] = $this->createSend(25);

        $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());
        $this->deleteStat($email, $contactIds[2]);
        $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());

        $this->assertFalse($this->hasStat($email, $contactIds[2]));

        $this->ageStoredCursor($email, $segment);
        $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());

        $this->assertTrue($this->hasStat($email, $contactIds[2]));
        $this->assertSame([25, 25], $this->countStats($email));
    }

    /**
     * Checks that every run reads the segment from its lowest contact when the email stops sending within one rescan interval.
     */
    public function testEveryRunRescansNearTheEndOfTheSend(): void
    {
        [$email, $segment, $contactIds] = $this->createSend(25);
        $email->setPublishDown(new \DateTime('+1 minute'));
        $this->em->flush();

        $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());
        $this->deleteStat($email, $contactIds[2]);
        $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());

        $this->assertTrue($this->hasStat($email, $contactIds[2]));
    }

    /**
     * Checks that once a pass is drained the next run starts above the top of the segment, past excluded members at the top.
     */
    public function testDrainedPassJumpsToTheSegmentTop(): void
    {
        [$email, $segment, $contactIds] = $this->createSend(25);
        $this->addDoNotContact(array_slice($contactIds, 22));

        [$first]      = $this->emailModel->sendEmailToLists($email, [$segment], 30, 10, new BufferedOutput());
        $newContactId = $this->addContactToSegment($segment);
        $this->debugDataHolder->reset();
        [$second] = $this->emailModel->sendEmailToLists($email, [$segment], 30, 10, new BufferedOutput());

        $this->assertSame([22, 1], [$first, $second]);
        $this->assertSame($contactIds[24] + 1, $this->getCursorFetchBounds()[0]);
        $this->assertTrue($this->hasStat($email, $newContactId));
    }

    /**
     * Checks that a run stopped by its limit does not jump, so the contacts cut from its last batch go out on the next run.
     */
    public function testRunStoppedByTheLimitDoesNotJump(): void
    {
        [$email, $segment] = $this->createSend(25);

        [$first]  = $this->emailModel->sendEmailToLists($email, [$segment], 15, 10, new BufferedOutput());
        [$second] = $this->emailModel->sendEmailToLists($email, [$segment], 15, 10, new BufferedOutput());

        $this->assertSame([15, 10], [$first, $second]);
        $this->assertSame([25, 25], $this->countStats($email));
    }

    /**
     * Checks that once a run from the cursor up finds nothing left, the next run reads from the lowest contact at once,
     * and that a finished email does not keep doing so.
     */
    public function testRescansAtOnceAfterThePassEnds(): void
    {
        [$email, $segment, $contactIds] = $this->createSend(25);

        $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());
        $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());
        $this->deleteStat($email, $contactIds[2]);
        [$third] = $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());

        $this->assertSame(5, $third);
        $this->assertFalse($this->hasStat($email, $contactIds[2]));

        [$fourth] = $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());

        $this->assertSame(1, $fourth);
        $this->assertTrue($this->hasStat($email, $contactIds[2]));

        $this->addContactToSegment($segment);
        $this->debugDataHolder->reset();
        [$fifth] = $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());

        $this->assertSame(1, $fifth);
        $this->assertSame($contactIds[24] + 1, $this->getCursorFetchBounds()[0]);
    }

    /**
     * Checks that a pass from the cursor up reads once from the lowest contact before it ends when the email has an end date,
     * because no run comes after the end date to do that read.
     */
    public function testPassReadsBelowTheCursorBeforeItEndsWhenTheEmailHasAnEndDate(): void
    {
        [$email, $segment, $contactIds] = $this->createSend(25);
        $email->setPublishDown(new \DateTime('+2 years'));
        $this->em->flush();

        $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());
        $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());
        $this->deleteStat($email, $contactIds[2]);
        [$third] = $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());

        $this->assertSame(6, $third);
        $this->assertTrue($this->hasStat($email, $contactIds[2]));
        $this->assertSame([25, 25], $this->countStats($email));
    }

    /**
     * Checks that a pass from the lowest contact reads from the lowest contact once more before it ends when the email has an end date,
     * so a contact that became pending behind the cursor during the pass is read before the email expires.
     */
    public function testEndDatedPassFromTheLowestContactReadsItAgainBeforeItEnds(): void
    {
        [$email, $segment, $contactIds] = $this->createSend(25);
        $email->setPublishDown(new \DateTime('+1 minute'));
        $this->em->flush();

        $this->debugDataHolder->reset();
        [$sentCount] = $this->emailModel->sendEmailToLists($email, [$segment], null, 10, new BufferedOutput());

        $this->assertSame(25, $sentCount);
        $this->assertSame([null, $contactIds[9] + 1, $contactIds[19] + 1, $contactIds[24] + 1, null], $this->getCursorFetchBounds());
    }

    /**
     * @return iterable<string, array{?string}> the end date of the email
     */
    public static function provideEndDates(): iterable
    {
        yield 'no end date' => [null];
        yield 'end date in two years' => ['+2 years'];
    }

    /**
     * Checks that once a read from the lowest contact finds nothing to send, the next runs read only above the cursor until the next rescan.
     */
    #[DataProvider('provideEndDates')]
    public function testFinishedEmailIsReadFromTheLowestContactOncePerInterval(?string $endDate): void
    {
        [$email, $segment, $contactIds] = $this->createFinishedSend($endDate);
        $this->deleteStat($email, $contactIds[2]);

        $this->debugDataHolder->reset();
        for ($run = 1; $run <= 3; ++$run) {
            $this->assertSame([0, 0, []], $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput()));
        }
        $this->assertSame(array_fill(0, 3, $contactIds[4] + 1), $this->getCursorFetchBounds());

        $this->ageStoredCursor($email, $segment);
        [$sentCount] = $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());

        $this->assertSame(1, $sentCount);
        $this->assertTrue($this->hasStat($email, $contactIds[2]));
    }

    /**
     * Checks that a new contact above the cursor of a finished email is sent on the next run, and that a read from the lowest contact follows again.
     */
    #[DataProvider('provideEndDates')]
    public function testFinishedEmailSendsToNewContactsAtOnce(?string $endDate): void
    {
        [$email, $segment, $contactIds] = $this->createFinishedSend($endDate);
        $newContactId                   = $this->addContactToSegment($segment);
        $this->deleteStat($email, $contactIds[2]);

        $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());
        $this->assertTrue($this->hasStat($email, $newContactId));

        $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());
        $this->assertTrue($this->hasStat($email, $contactIds[2]));
    }

    /**
     * Checks that a cursor run counts no pending contacts, and prints the email's name once it sends.
     */
    public function testCursorRunsSkipThePendingCount(): void
    {
        [$email, $segment] = $this->createSend(25);
        $output            = new BufferedOutput();

        $this->debugDataHolder->reset();
        [$sentCount] = $this->emailModel->sendEmailToLists($email, [$segment], 25, 10, $output);

        $this->assertSame(25, $sentCount);
        $this->assertSame(0, $this->countPendingCounts());
        $this->assertStringContainsString('Cursor email', $output->fetch());
    }

    /**
     * Checks that the progress of a cursor run stopped by its limit counts the last batch sent.
     */
    public function testCursorRunProgressCountsTheLastBatch(): void
    {
        [$email, $segment] = $this->createSend(25);
        $output            = new BufferedOutput();

        [$sentCount] = $this->emailModel->sendEmailToLists($email, [$segment], 25, 10, $output);

        $this->assertSame(25, $sentCount);
        $this->assertMatchesRegularExpression('/^ *25\b/m', $output->fetch());
    }

    /**
     * Checks that a cursor run over a finished email sends nothing and prints nothing.
     */
    public function testCursorRunOverAFinishedEmailIsSilent(): void
    {
        [$email, $segment] = $this->createSend(5);
        $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());

        $output = new BufferedOutput();
        $result = $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, $output);

        $this->assertSame([0, 0, []], $result);
        $this->assertSame('', $output->fetch());
    }

    /**
     * Checks that sends keep the stock fetch and the pending count while the cursor is not enabled.
     */
    public function testCursorIsOffByDefault(): void
    {
        [$email, $segment] = $this->createSend(25);

        $this->debugDataHolder->reset();
        [$sentCount] = $this->emailModel->sendEmailToLists($email, [$segment], 25, 10, new BufferedOutput());

        $this->assertSame(25, $sentCount);
        $this->assertSame([], $this->getCursorFetchBounds());
        $this->assertSame(1, $this->countPendingCounts());
    }

    /**
     * Creates a segment of contacts and a published segment email for it.
     *
     * @param int $contactCount how many contacts the segment holds
     *
     * @return array{Email, LeadList, int[]} the email, the segment and the contact ids in ascending order
     */
    private function createSend(int $contactCount): array
    {
        $segment = new LeadList();
        $segment->setName('Cursor segment');
        $segment->setPublicName('Cursor segment');
        $segment->setAlias('cursor-segment');
        $this->em->persist($segment);

        $contacts = [];
        for ($i = 0; $i < $contactCount; ++$i) {
            $contact = new Lead();
            $contact->setEmail("cursor{$i}@example.com");
            $this->em->persist($contact);
            $contacts[] = $contact;
        }
        $this->em->flush();

        $contactIds = [];
        foreach ($contacts as $contact) {
            $reference = new ListLead();
            $reference->setLead($contact);
            $reference->setList($segment);
            $reference->setDateAdded(new \DateTime());
            $this->em->persist($reference);

            $contactId = $contact->getId();
            $this->assertIsInt($contactId);
            $contactIds[] = $contactId;
        }

        $email = new Email();
        $email->setName('Cursor email');
        $email->setSubject('Cursor email');
        $email->setCustomHtml('Cursor email content');
        $email->setEmailType('list');
        $email->setPublishUp(new \DateTime('-1 day'));
        $email->setContinueSending(true);
        $email->setIsPublished(true);
        $email->addList($segment);
        $this->em->persist($email);
        $this->em->flush();

        sort($contactIds);

        return [$email, $segment, $contactIds];
    }

    /**
     * Creates a segment email that all its 5 contacts got, and runs it until a read from the lowest contact found nothing to send.
     *
     * @param string|null $endDate the end date of the email, null for none
     *
     * @return array{Email, LeadList, int[]} the email, the segment and the contact ids in ascending order
     */
    private function createFinishedSend(?string $endDate): array
    {
        [$email, $segment, $contactIds] = $this->createSend(5);
        $email->setPublishDown($endDate ? new \DateTime($endDate) : null);
        $this->em->flush();

        for ($run = 1; $run <= 3; ++$run) {
            $this->emailModel->sendEmailToLists($email, [$segment], 10, 10, new BufferedOutput());
        }
        $this->assertSame([5, 5], $this->countStats($email));

        return [$email, $segment, $contactIds];
    }

    /**
     * Counts the email's sent rows and the distinct contacts they belong to.
     *
     * @param Email $email the segment email
     *
     * @return array{int, int} the number of sent rows and the number of distinct contacts
     */
    private function countStats(Email $email): array
    {
        $row = $this->connection->fetchNumeric(
            'SELECT COUNT(*), COUNT(DISTINCT lead_id) FROM '.MAUTIC_TABLE_PREFIX.'email_stats WHERE email_id = ?',
            [$email->getId()]
        );
        $this->assertIsArray($row);

        return [(int) $row[0], (int) $row[1]];
    }

    /**
     * Puts contacts in the email Do Not Contact list.
     *
     * @param int[] $contactIds the contacts
     */
    private function addDoNotContact(array $contactIds): void
    {
        foreach ($contactIds as $contactId) {
            $contact = $this->em->getReference(Lead::class, $contactId);
            $this->assertInstanceOf(Lead::class, $contact);

            $doNotContact = new DoNotContact();
            $doNotContact->setLead($contact);
            $doNotContact->setChannel('email');
            $doNotContact->setReason(DoNotContact::UNSUBSCRIBED);
            $doNotContact->setDateAdded(new \DateTime());
            $this->em->persist($doNotContact);
        }

        $this->em->flush();
    }

    /**
     * Adds a new contact to a segment, so it gets a contact id above every member so far.
     *
     * @param LeadList $segment the segment
     *
     * @return int the id of the new contact
     */
    private function addContactToSegment(LeadList $segment): int
    {
        $contact = new Lead();
        $contact->setEmail('cursor.new@example.com');
        $this->em->persist($contact);
        $this->em->flush();

        $reference = new ListLead();
        $reference->setLead($contact);
        $reference->setList($segment);
        $reference->setDateAdded(new \DateTime());
        $this->em->persist($reference);
        $this->em->flush();

        $contactId = $contact->getId();
        $this->assertIsInt($contactId);

        return $contactId;
    }

    /**
     * Removes the sent row of one contact, so the contact is pending again.
     *
     * @param Email $email     the segment email
     * @param int   $contactId the contact
     */
    private function deleteStat(Email $email, int $contactId): void
    {
        $this->connection->executeStatement(
            'DELETE FROM '.MAUTIC_TABLE_PREFIX.'email_stats WHERE email_id = ? AND lead_id = ?',
            [$email->getId(), $contactId]
        );
    }

    /**
     * Tells whether a contact has a sent row for the email.
     *
     * @param Email $email     the segment email
     * @param int   $contactId the contact
     *
     * @return bool true when the contact was sent the email
     */
    private function hasStat(Email $email, int $contactId): bool
    {
        return 0 < (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'email_stats WHERE email_id = ? AND lead_id = ?',
            [$email->getId(), $contactId]
        );
    }

    /**
     * Moves the stored cursor of the unthreaded send to an earlier rescan slot, so the next run rescans.
     *
     * @param Email    $email   the segment email
     * @param LeadList $segment the segment
     */
    private function ageStoredCursor(Email $email, LeadList $segment): void
    {
        $store = self::getContainer()->get(SendCursorStore::class);

        $segmentId = $segment->getId();
        $this->assertIsInt($segmentId);

        $key    = $store->getKey($email->getId(), $segmentId, null, null);
        $stored = $store->load($key);
        $store->save($key, new SendCursor($stored->getContactId(), $stored->getRescanSlot() - 1, $stored->isExhausted(), $stored->isFinished()));
    }

    /**
     * Counts the pending contact counts the logger recorded.
     *
     * @return int the number of pending count statements
     */
    private function countPendingCounts(): int
    {
        $counts = 0;
        foreach ($this->debugDataHolder->getData()['default'] ?? [] as $query) {
            if (str_starts_with($query['sql'], 'SELECT count(*) as count FROM '.MAUTIC_TABLE_PREFIX.'leads l')) {
                ++$counts;
            }
        }

        return $counts;
    }

    /**
     * Reads the lower contact id bound of every cursor fetch the logger recorded, in order.
     *
     * The bound on the segment is the last condition of the fetch, so it is its last parameter.
     *
     * @return array<int|null> the bound of each cursor fetch, null when it read from the lowest contact
     */
    private function getCursorFetchBounds(): array
    {
        $bounds = [];
        foreach ($this->debugDataHolder->getData()['default'] ?? [] as $query) {
            if (!str_contains($query['sql'], 'ORDER BY ll.lead_id')) {
                continue;
            }
            if (!str_contains($query['sql'], 'll.lead_id >=')) {
                $bounds[] = null;
                continue;
            }
            $params   = array_values($query['params']);
            $bounds[] = (int) end($params);
        }

        return $bounds;
    }
}
