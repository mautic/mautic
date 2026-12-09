<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Entity;

use Doctrine\DBAL\Query\QueryBuilder;
use Mautic\ChannelBundle\Entity\MessageQueue;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\DTO\Repository\EmailPendingQueryOptions;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\EmailRepository;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;

final class SegmentPendingLeadsFunctionalTest extends MauticMysqlTestCase
{
    private EmailRepository $emailRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $emailRepository = self::getContainer()->get(EmailRepository::class);
        $this->assertInstanceOf(EmailRepository::class, $emailRepository);
        $this->emailRepository = $emailRepository;
    }

    /**
     * Checks that the segment fetch returns the same contacts as the pending contacts query, in ascending id order.
     */
    public function testReturnsThePendingContactsInIdOrder(): void
    {
        [$email, $segmentId, $contacts] = $this->createSendWithExclusions();

        $leads = $this->emailRepository->getSegmentPendingLeads($this->createOptions($email)->setLimit(100), $segmentId);
        $stock = $this->emailRepository->getEmailPendingLeads($email->getId(), [$email->getId()], [$segmentId], false, 100);

        $ids       = array_keys($leads);
        $stockIds  = array_keys($stock);
        $sortedIds = $ids;
        sort($sortedIds);
        sort($stockIds);

        $this->assertSame($sortedIds, $ids);
        $this->assertSame($stockIds, $ids);
        $this->assertSame($this->getIds([$contacts[0], $contacts[2], $contacts[7], $contacts[8], $contacts[9]]), $ids);
    }

    /**
     * Checks that the segment fetch starts at the lower contact id bound of the options.
     */
    public function testStartsAtTheLowerBound(): void
    {
        [$email, $segmentId, $contacts] = $this->createSendWithExclusions();

        $options = $this->createOptions($email)->setLimit(100)->setMinContactId($this->getIds([$contacts[6]])[0]);
        $leads   = $this->emailRepository->getSegmentPendingLeads($options, $segmentId);

        $this->assertSame($this->getIds([$contacts[7], $contacts[8], $contacts[9]]), array_keys($leads));
    }

    /**
     * Checks that a limited segment fetch returns the lowest pending contact ids.
     */
    public function testLimitKeepsTheLowestIds(): void
    {
        [$email, $segmentId, $contacts] = $this->createSendWithExclusions();

        $leads = $this->emailRepository->getSegmentPendingLeads($this->createOptions($email)->setLimit(3), $segmentId);

        $this->assertSame($this->getIds([$contacts[0], $contacts[2], $contacts[7]]), array_keys($leads));
    }

    /**
     * Checks that the segment fetch keeps the thread filter, so each thread gets its own contacts.
     */
    public function testKeepsTheThreadFilter(): void
    {
        [$email, $segmentId] = $this->createSendWithExclusions();

        $options = $this->createOptions($email)->setLimit(100)->setMaxThreads(2);
        $first   = array_keys($this->emailRepository->getSegmentPendingLeads($options->setThreadId(1), $segmentId));
        $second  = array_keys($this->emailRepository->getSegmentPendingLeads($options->setThreadId(2), $segmentId));
        $all     = array_keys($this->emailRepository->getSegmentPendingLeads($this->createOptions($email)->setLimit(100), $segmentId));
        $merged  = array_merge($first, $second);
        sort($merged);

        $this->assertSame([], array_intersect($first, $second));
        $this->assertSame($all, $merged);
        foreach ($first as $id) {
            $this->assertSame(0, $id % 2);
        }
    }

    /**
     * Checks that a bounded segment fetch bounds its Do Not Contact, sent and queue checks too,
     * so their cost follows the contacts above the bound and not every contact already sent.
     */
    public function testBoundedFetchBoundsItsChecks(): void
    {
        [$email, $segmentId, $contacts] = $this->createSendWithExclusions();

        $options = $this->createOptions($email)->setLimit(100)->setMinContactId($this->getIds([$contacts[2]])[0]);
        $sql     = $this->getSegmentPendingSql($options, $segmentId);

        $this->assertStringContainsString('dnc.lead_id >= :minContactId', $sql);
        $this->assertStringContainsString('stat.lead_id >= :minContactId', $sql);
        $this->assertStringContainsString('mq.lead_id >= :minContactId', $sql);
        $this->assertSame(
            $this->getIds([$contacts[2], $contacts[7], $contacts[8], $contacts[9]]),
            array_keys($this->emailRepository->getSegmentPendingLeads($options, $segmentId))
        );
    }

    /**
     * Checks that a segment fetch from the lowest contact and the stock pending query keep their checks unbounded.
     */
    public function testUnboundedAndStockFetchesKeepTheirChecks(): void
    {
        [$email, $segmentId, $contacts] = $this->createSendWithExclusions();

        $fromLowest = $this->getSegmentPendingSql($this->createOptions($email)->setLimit(100), $segmentId);
        $stock      = $this->emailRepository->getEmailPendingQuery(
            $this->createOptions($email)->setListIds([$segmentId])->setLimit(100)->setMinContactId($this->getIds([$contacts[2]])[0])
        );
        $this->assertInstanceOf(QueryBuilder::class, $stock);

        foreach ([$fromLowest, $stock->getSQL()] as $sql) {
            $this->assertStringNotContainsString('dnc.lead_id >=', $sql);
            $this->assertStringNotContainsString('stat.lead_id >=', $sql);
            $this->assertStringNotContainsString('mq.lead_id >=', $sql);
        }
    }

    /**
     * Checks that the top of a segment is its highest contact id, members removed by hand included.
     */
    public function testSegmentTopCountsRemovedMembers(): void
    {
        [, $segmentId, $contacts] = $this->createSendWithExclusions();
        $this->em->getConnection()->executeStatement(
            'UPDATE '.MAUTIC_TABLE_PREFIX.'lead_lists_leads SET manually_removed = 1 WHERE lead_id = ?',
            [$this->getIds([$contacts[9]])[0]]
        );

        $this->assertSame($this->getIds([$contacts[9]])[0], $this->emailRepository->getSegmentMaxContactId($segmentId));
    }

    /**
     * Checks that the top of a segment ignores other segments, and that an empty segment has none.
     */
    public function testSegmentTopIgnoresOtherSegments(): void
    {
        [$email, $segmentId] = $this->createSendWithExclusions();

        $other = new LeadList();
        $other->setName('Other segment');
        $other->setPublicName('Other segment');
        $other->setAlias('other-segment');
        $this->em->persist($other);

        $contact = new Lead();
        $contact->setEmail('segment.top@example.com');
        $this->em->persist($contact);
        $this->em->flush();

        $reference = new ListLead();
        $reference->setLead($contact);
        $reference->setList($other);
        $reference->setDateAdded(new \DateTime());
        $this->em->persist($reference);

        $empty = new LeadList();
        $empty->setName('Empty segment');
        $empty->setPublicName('Empty segment');
        $empty->setAlias('empty-segment');
        $this->em->persist($empty);
        $this->em->flush();

        $otherId = $other->getId();
        $emptyId = $empty->getId();
        $this->assertIsInt($otherId);
        $this->assertIsInt($emptyId);

        $this->assertLessThan($this->getIds([$contact])[0], $this->emailRepository->getSegmentMaxContactId($segmentId));
        $this->assertSame($this->getIds([$contact])[0], $this->emailRepository->getSegmentMaxContactId($otherId));
        $this->assertSame(0, $this->emailRepository->getSegmentMaxContactId($emptyId));
        $this->assertSame([], $this->emailRepository->getSegmentPendingLeads($this->createOptions($email)->setLimit(10), $emptyId));
    }

    /**
     * Builds the SQL of a segment fetch without running it.
     *
     * @param EmailPendingQueryOptions $options   the options of the fetch
     * @param int                      $segmentId the segment
     *
     * @return string the SQL of the fetch
     */
    private function getSegmentPendingSql(EmailPendingQueryOptions $options, int $segmentId): string
    {
        $query = (new \ReflectionMethod(EmailRepository::class, 'getSegmentPendingQuery'))->invoke($this->emailRepository, $options, $segmentId);
        $this->assertInstanceOf(QueryBuilder::class, $query);

        return $query->getSQL();
    }

    /**
     * Creates the fetch options of an email that sends only itself.
     *
     * @param Email $email the segment email
     *
     * @return EmailPendingQueryOptions the options with the email as its only variant
     */
    private function createOptions(Email $email): EmailPendingQueryOptions
    {
        return (new EmailPendingQueryOptions($email->getId()))->setVariantIds([$email->getId()]);
    }

    /**
     * Creates a segment of ten contacts and an email for it, where five contacts are not pending.
     *
     * The second contact was sent the email, the fourth is in Do Not Contact, the fifth has no email address,
     * the sixth was removed from the segment and the seventh has the email waiting in the message queue.
     *
     * @return array{Email, int, Lead[]} the email, the segment id and the contacts in id order
     */
    private function createSendWithExclusions(): array
    {
        $contacts = [];
        for ($i = 0; $i < 10; ++$i) {
            $contact = new Lead();
            $contact->setEmail(4 === $i ? null : "segment.pending{$i}@example.com");
            $this->em->persist($contact);
            $contacts[] = $contact;
        }
        $this->em->flush();

        $segment = new LeadList();
        $segment->setName('Segment pending');
        $segment->setPublicName('Segment pending');
        $segment->setAlias('segment-pending');
        $this->em->persist($segment);

        foreach ($contacts as $i => $contact) {
            $reference = new ListLead();
            $reference->setLead($contact);
            $reference->setList($segment);
            $reference->setDateAdded(new \DateTime());
            $reference->setManuallyRemoved(5 === $i);
            $this->em->persist($reference);
        }

        $email = new Email();
        $email->setName('Segment pending email');
        $email->setSubject('Segment pending email');
        $email->setEmailType('list');
        $email->addList($segment);
        $this->em->persist($email);
        $this->em->flush();

        $stat = new Stat();
        $stat->setEmail($email);
        $stat->setLead($contacts[1]);
        $stat->setEmailAddress((string) $contacts[1]->getEmail());
        $stat->setDateSent(new \DateTime());
        $this->em->persist($stat);

        $doNotContact = new DoNotContact();
        $doNotContact->setLead($contacts[3]);
        $doNotContact->setChannel('email');
        $doNotContact->setReason(DoNotContact::UNSUBSCRIBED);
        $doNotContact->setDateAdded(new \DateTime());
        $this->em->persist($doNotContact);

        $queued = new MessageQueue();
        $queued->setChannel('email');
        $queued->setChannelId($email->getId());
        $queued->setLead($contacts[6]);
        $queued->setPriority(MessageQueue::PRIORITY_NORMAL);
        $queued->setMaxAttempts(3);
        $queued->setDatePublished(new \DateTime());
        $this->em->persist($queued);
        $this->em->flush();

        $segmentId = $segment->getId();
        $this->assertIsInt($segmentId);

        return [$email, $segmentId, $contacts];
    }

    /**
     * Reads the ids of contacts.
     *
     * @param Lead[] $contacts the contacts
     *
     * @return int[] their ids, in the given order
     */
    private function getIds(array $contacts): array
    {
        $ids = [];
        foreach ($contacts as $contact) {
            $id = $contact->getId();
            $this->assertIsInt($id);
            $ids[] = $id;
        }

        return $ids;
    }
}
