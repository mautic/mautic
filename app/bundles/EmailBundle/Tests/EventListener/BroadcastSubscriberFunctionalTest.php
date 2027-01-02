<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\EventListener;

use Mautic\ChannelBundle\Event\ChannelBroadcastEvent;
use Mautic\CoreBundle\Helper\CacheStorageHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\EventListener\BroadcastSubscriber;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class BroadcastSubscriberFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    /**
     * Enables the DBAL query logger, to read the statements a broadcast run executes.
     *
     * @var array<string, mixed>
     */
    protected array $clientOptions = ['debug' => true];

    /**
     * Checks that a run of thread 2 counts no pending contacts for the whole email, since only thread 1 may unpublish it.
     *
     * @param int $contactCount the number of contacts in the segment
     */
    #[DataProvider('segmentSizeProvider')]
    public function testThreadTwoRunsNoFullPendingCount(int $contactCount): void
    {
        $email = $this->createStopAtEndEmail('Thread two', $contactCount);
        $event = $this->createEvent($email, 2, 2);

        $this->getDebugDataHolder()->reset();
        $this->getSubscriber()->onBroadcast($event);

        $this->assertSame(0, $this->countFullPendingCounts());
    }

    /**
     * Provides segment sizes for a run of thread 2, with and without contacts to send.
     *
     * @return iterable<string, array{int}>
     */
    public static function segmentSizeProvider(): iterable
    {
        yield 'contacts to send' => [4];
        yield 'nothing to send' => [0];
    }

    /**
     * Checks that a run of thread 2 in which every send failed clears the cached pending count, since contacts with bad addresses stop being pending.
     */
    public function testThreadTwoRunWhereEverySendFailedClearsTheCachedPendingCount(): void
    {
        $email    = $this->createStopAtEndEmail('Thread two failed', 4, '');
        $cacheKey = sprintf('email|%d|pending', $email->getId());
        $this->getCacheStorage()->set($cacheKey, 4);
        $event = $this->createEvent($email, 2, 2);

        $this->getSubscriber()->onBroadcast($event);

        $result = $this->getResultForEmailName($event->getResults(), 'Thread two failed');
        $this->assertNotNull($result);
        $this->assertSame(0, $result['success']);
        $this->assertGreaterThan(0, $result['failed']);
        $this->assertFalse($this->getCacheStorage()->get($cacheKey));
    }

    /**
     * Checks that a run that sent contacts counts no pending contacts and clears the cached pending count, so the next page counts it again.
     */
    public function testRunThatSentContactsClearsTheCachedPendingCount(): void
    {
        $email    = $this->createStopAtEndEmail('Sent some', 10);
        $cacheKey = sprintf('email|%d|pending', $email->getId());
        $this->getCacheStorage()->set($cacheKey, 10);
        $event = $this->createEvent($email, 1, 1);
        $event->setLimit(3);

        $this->getDebugDataHolder()->reset();
        $this->getSubscriber()->onBroadcast($event);

        $this->assertSame(0, $this->countFullPendingCounts());
        $this->assertFalse($this->getCacheStorage()->get($cacheKey));
        $this->assertTrue($this->reloadEmail($email)->isPublished());
    }

    /**
     * Checks that a pending count a page caches while a run sends, already without the contacts that run sent, is cleared and not lowered again.
     */
    public function testRunClearsAPendingCountCachedWhileItSends(): void
    {
        $email        = $this->createStopAtEndEmail('Cached while sending', 10);
        $cacheKey     = sprintf('email|%d|pending', $email->getId());
        $cacheStorage = $this->getCacheStorage();
        $this->getEventDispatcher()->addListener(
            EmailEvents::EMAIL_ON_SEND,
            static function () use ($cacheStorage, $cacheKey): void {
                $cacheStorage->set($cacheKey, 7);
            }
        );
        $event = $this->createEvent($email, 1, 1);
        $event->setLimit(3);

        $this->getSubscriber()->onBroadcast($event);

        $this->assertFalse($cacheStorage->get($cacheKey));
    }

    /**
     * Checks that a run of thread 1 that sent nothing counts the pending contacts once and unpublishes the email when none are left.
     */
    public function testRunThatSentNothingCountsOnceAndUnpublishes(): void
    {
        $email = $this->createStopAtEndEmail('Sent all', 0);
        $event = $this->createEvent($email, 1, 1);

        $this->getDebugDataHolder()->reset();
        $this->getSubscriber()->onBroadcast($event);

        $this->assertSame(1, $this->countFullPendingCounts());
        $this->assertFalse($this->reloadEmail($email)->isPublished());
    }

    /**
     * Checks that a run of thread 1 with nobody left to send to keeps the email published while a contact of thread 2 is pending.
     */
    public function testThreadOneWithNobodyToSendToKeepsTheEmailPublishedWhileContactsArePending(): void
    {
        $email    = $this->createStopAtEndEmail('Other thread pending', 2);
        $firstRun = $this->createEvent($email, 1, 2);
        $nextRun  = $this->createEvent($email, 1, 2);

        $this->getSubscriber()->onBroadcast($firstRun);
        $this->getSubscriber()->onBroadcast($nextRun);

        $firstResult = $this->getResultForEmailName($firstRun->getResults(), 'Other thread pending');
        $nextResult  = $this->getResultForEmailName($nextRun->getResults(), 'Other thread pending');
        $this->assertNotNull($firstResult);
        $this->assertNotNull($nextResult);
        $this->assertSame([1, 0], [$firstResult['success'], $firstResult['failed']]);
        $this->assertSame([0, 0], [$nextResult['success'], $nextResult['failed']]);
        $this->assertTrue($this->reloadEmail($email)->isPublished());
    }

    /**
     * Checks that a run of thread 1 in which every send failed still counts the pending contacts and unpublishes the email when none are left.
     */
    public function testRunWhereEverySendFailedUnpublishes(): void
    {
        $email = $this->createStopAtEndEmail('All failed', 2, '');
        $event = $this->createEvent($email, 1, 1);

        $this->getSubscriber()->onBroadcast($event);

        $result = $this->getResultForEmailName($event->getResults(), 'All failed');
        $this->assertNotNull($result);
        $this->assertSame(0, $result['success']);
        $this->assertSame(2, $result['failed']);
        $this->assertFalse($this->reloadEmail($email)->isPublished());
    }

    public function testOnBroadcastResetsEventDefaultsPerEmailWhenAbTestingMutatesParameters(): void
    {
        $abSegment      = $this->createSegment('ab-segment-functional', []);
        $regularSegment = $this->createSegment('regular-segment-functional', []);

        $abLeadA = $this->createLead('Ab', 'One', 'ab.one@example.com');
        $abLeadB = $this->createLead('Ab', 'Two', 'ab.two@example.com');

        $regularLeadA = $this->createLead('Regular', 'One', 'regular.one@example.com');
        $regularLeadB = $this->createLead('Regular', 'Two', 'regular.two@example.com');
        $regularLeadC = $this->createLead('Regular', 'Three', 'regular.three@example.com');
        $regularLeadD = $this->createLead('Regular', 'Four', 'regular.four@example.com');

        $membershipDate = new \DateTime('-1 day');
        $this->addLeadToSegment($abSegment, $abLeadA, $membershipDate);
        $this->addLeadToSegment($abSegment, $abLeadB, $membershipDate);

        $this->addLeadToSegment($regularSegment, $regularLeadA, $membershipDate);
        $this->addLeadToSegment($regularSegment, $regularLeadB, $membershipDate);
        $this->addLeadToSegment($regularSegment, $regularLeadC, $membershipDate);
        $this->addLeadToSegment($regularSegment, $regularLeadD, $membershipDate);

        // Persist segments and memberships before broadcasting.
        $this->em->flush();

        $abParentEmail = $this->createListEmail('AB Parent Functional', $abSegment);
        $abParentEmail->setVariantSettings([
            'enableAbTest'    => true,
            'totalWeight'     => 90,
            'winnerCriteria'  => 'email.openrate',
            'sendWinnerDelay' => 1,
        ]);

        $regularEmail = $this->createListEmail('Regular Broadcast Functional', $regularSegment);

        $this->em->persist($abParentEmail);
        $this->em->persist($regularEmail);
        $this->em->flush();

        $this->em->clear();

        $event = new ChannelBroadcastEvent('email', null, new BufferedOutput());
        $event->setLimit(5);
        $event->setBatch(10);
        $event->setThreadId(1);
        $event->setMaxThreads(1);

        $subscriber = self::getContainer()->get(BroadcastSubscriber::class);
        $this->assertInstanceOf(BroadcastSubscriber::class, $subscriber);

        $subscriber->onBroadcast($event);
        $results = $event->getResults();
        $this->assertNotEmpty($results);

        $abResult      = $this->getResultForEmailName($results, 'AB Parent Functional');
        $regularResult = $this->getResultForEmailName($results, 'Regular Broadcast Functional');

        $this->assertNotNull($abResult, print_r(array_keys($results), true));
        $this->assertNotNull($regularResult);

        $this->assertSame(2, (int) $abResult['success'] + (int) $abResult['failed']);
        $this->assertSame(4, (int) $regularResult['success'] + (int) $regularResult['failed']);
    }

    private function createListEmail(string $name, LeadList $segment): Email
    {
        $email = $this->createEmail($name);
        $email->setEmailType('list');
        $email->setPublishUp(new \DateTime());
        $email->addList($segment);

        return $email;
    }

    private function addLeadToSegment(LeadList $segment, Lead $lead, \DateTime $dateAdded): void
    {
        $listLead = new ListLead();
        $listLead->setList($segment);
        $listLead->setLead($lead);
        $listLead->setDateAdded($dateAdded);

        $this->em->persist($listLead);
    }

    /**
     * Creates a published segment email that stops at the end of its segment and has already reached some contacts.
     *
     * @param string $name          the email name
     * @param int    $contactCount  the number of contacts to add to its segment before the email was published
     * @param string $addressSuffix the text after each contact's unique name in its email address, empty for addresses no send can reach
     *
     * @return Email the email
     */
    private function createStopAtEndEmail(string $name, int $contactCount, string $addressSuffix = '@example.com'): Email
    {
        $segment = $this->createSegment(uniqid('segment-'), []);

        for ($i = 1; $i <= $contactCount; ++$i) {
            $this->addLeadToSegment($segment, $this->createLead('Contact', (string) $i, uniqid('contact-').$addressSuffix), new \DateTime('-1 day'));
        }

        $email = $this->createListEmail($name, $segment);
        $email->setContinueSending(false);
        $email->setSentCount(5);
        $this->em->flush();
        $this->em->clear();

        return $email;
    }

    /**
     * Creates a broadcast event for one email and one thread, in batches of 10.
     *
     * @param Email $email      the email to send
     * @param int   $threadId   the thread of this run
     * @param int   $maxThreads the number of threads
     *
     * @return ChannelBroadcastEvent the event
     */
    private function createEvent(Email $email, int $threadId, int $maxThreads): ChannelBroadcastEvent
    {
        $event = new ChannelBroadcastEvent('email', $email->getId(), new BufferedOutput());
        $event->setBatch(10);
        $event->setThreadId($threadId);
        $event->setMaxThreads($maxThreads);

        return $event;
    }

    /**
     * Counts the executed statements that count the pending contacts of the whole email, with no thread condition.
     *
     * @return int the number of such statements
     */
    private function countFullPendingCounts(): int
    {
        $statements = array_column($this->getDebugDataHolder()->getData()['default'] ?? [], 'sql');

        return count(array_filter(
            $statements,
            static fn (string $sql): bool => str_contains($sql, 'count(*) as count') && !str_contains($sql, 'MOD(')
        ));
    }

    /**
     * Loads an email again from the database.
     *
     * @param Email $email the email
     *
     * @return Email the email as stored
     */
    private function reloadEmail(Email $email): Email
    {
        $this->em->clear();
        $storedEmail = $this->em->find(Email::class, $email->getId());
        $this->assertInstanceOf(Email::class, $storedEmail);

        return $storedEmail;
    }

    /**
     * Returns the broadcast subscriber from the container.
     *
     * @return BroadcastSubscriber the subscriber
     */
    private function getSubscriber(): BroadcastSubscriber
    {
        $subscriber = self::getContainer()->get(BroadcastSubscriber::class);
        $this->assertInstanceOf(BroadcastSubscriber::class, $subscriber);

        return $subscriber;
    }

    /**
     * Returns the logger that holds the executed statements.
     *
     * @return DebugDataHolder the debug data holder
     */
    private function getDebugDataHolder(): DebugDataHolder
    {
        $debugDataHolder = self::getContainer()->get('doctrine.debug_data_holder');
        $this->assertInstanceOf(DebugDataHolder::class, $debugDataHolder);

        return $debugDataHolder;
    }

    /**
     * Returns the event dispatcher from the container.
     *
     * @return EventDispatcherInterface the event dispatcher
     */
    private function getEventDispatcher(): EventDispatcherInterface
    {
        $eventDispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $this->assertInstanceOf(EventDispatcherInterface::class, $eventDispatcher);

        return $eventDispatcher;
    }

    /**
     * Returns the cache storage that holds the pending counts.
     *
     * @return CacheStorageHelper the cache storage service
     */
    private function getCacheStorage(): CacheStorageHelper
    {
        $cacheStorage = self::getContainer()->get(CacheStorageHelper::class);
        $this->assertInstanceOf(CacheStorageHelper::class, $cacheStorage);

        return $cacheStorage;
    }

    /**
     * @param array<string, array{success:int, failed:int, failedRecipientsByList:array<int, array<int, string>>}> $results
     *
     * @return array<string, int|array<int, array<int, string>>>|null
     */
    private function getResultForEmailName(array $results, string $emailName): ?array
    {
        foreach ($results as $channelLabel => $counts) {
            if (str_contains($channelLabel, $emailName)) {
                return $counts;
            }
        }

        return null;
    }
}
