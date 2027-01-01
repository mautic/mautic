<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Command;

use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Command\UpdateLeadListsCommand;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadListRepository;
use Mautic\LeadBundle\Event\ListPreProcessListEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\FlockStore;

final class UpdateLeadListsCommandRebuildIntervalTest extends MauticMysqlTestCase
{
    public function testOnlyDueRebuildsTheSegmentsWhoseIntervalPassed(): void
    {
        $due         = $this->createSegment('due', 1440, '-2 days');
        $neverBuilt  = $this->createSegment('never-built', 1440);
        $notDue      = $this->createSegment('not-due', 1440, '-10 minutes');
        $noInterval  = $this->createSegment('no-interval', null);
        $unpublished = $this->createSegment('unpublished', 30, isPublished: false);
        $this->em->flush();

        $this->assertSame([$due->getId(), $neverBuilt->getId()], $this->getRebuiltIds(['--only-due' => true]));
        $this->assertSame([], $this->getRebuiltIds(['--only-due' => true]));

        $this->assertNull($this->reload($noInterval)->getLastRebuildStartDate());
        $this->assertNull($this->reload($unpublished)->getLastRebuildStartDate());
        $this->assertNull($this->reload($notDue)->getLastBuiltTime());
    }

    public function testEveryOtherRunLeavesOutASegmentWhoseIntervalHasNotPassed(): void
    {
        $due        = $this->createSegment('due', 1440, '-2 days');
        $noInterval = $this->createSegment('no-interval', null);
        $notDue     = $this->createSegment('not-due', 1440, '-10 minutes');
        $this->em->flush();

        $this->assertSame([$due->getId(), $noInterval->getId()], $this->getRebuiltIds());
        $this->assertSame([$noInterval->getId()], $this->getRebuiltIds());
        $this->assertSame([$notDue->getId()], $this->getRebuiltIds(['--list-id' => $notDue->getId()]));
    }

    public function testOnlyDueRebuildsTheSegmentsItReadsFirstAndOnce(): void
    {
        $sharedParent  = $this->createSegment('z-shared-parent', null);
        $dueParent     = $this->createSegment('y-due-parent', 1440, '-2 days');
        $notDueParent  = $this->createSegment('x-not-due-parent', 1440, '-10 minutes');
        $this->em->flush();

        $firstChild  = $this->createSegment('a-first-child', 1440, '-2 days', [$sharedParent, $dueParent, $notDueParent]);
        $secondChild = $this->createSegment('b-second-child', 1440, '-2 days', [$sharedParent]);
        $this->em->flush();

        $this->assertSame(
            [$sharedParent->getId(), $dueParent->getId(), $firstChild->getId(), $secondChild->getId()],
            $this->getRebuiltIds(['--only-due' => true])
        );
    }

    public function testOnlyDueLeavesOutWhatAnUnpublishedSegmentReads(): void
    {
        $parent = $this->createSegment('z-parent', null);
        $this->em->flush();
        $this->createSegment('a-unpublished-child', 30, segmentsToRead: [$parent], isPublished: false);
        $this->em->flush();

        $this->assertSame([], $this->getRebuiltIds(['--only-due' => true]));
    }

    public function testAFailedRebuildWaitsForItsNextTurn(): void
    {
        $broken = $this->createSegment('broken', 1440, '-2 days');
        $broken->setFilters([$this->createFilter('field_that_does_not_exist', 'text', 'anything')]);
        $this->em->flush();

        $this->assertSame([$broken->getId()], $this->getRebuiltIds(['--only-due' => true]));
        $this->assertSame([], $this->getRebuiltIds(['--only-due' => true]));
    }

    public function testASegmentThatReadsAnUnfinishedOneWaitsForItsNextTurn(): void
    {
        $unfinishedParent = $this->createSegment('z-unfinished-parent', 30);
        $unfinishedParent->setFilters([$this->createFilter('field_that_does_not_exist', 'text', 'anything')]);
        $unfinishedParent->setLastBuiltDate(null);
        $this->em->flush();
        $child = $this->createSegment('a-child', 1440, '-2 days', [$unfinishedParent]);
        $this->em->flush();

        $this->assertSame([$unfinishedParent->getId(), $child->getId()], $this->getRebuiltIds(['--only-due' => true]));
        $this->assertNull($this->reload($child)->getLastBuiltDate());
        $this->assertSame([], $this->getRebuiltIds(['--only-due' => true]));
    }

    #[DataProvider('interruptedParentProvider')]
    public function testASegmentThatReadsAnInterruptedOneIsNotComplete(bool $isParentPublished, bool $isChildComplete): void
    {
        $interruptedParent = $this->createSegment('z-interrupted-parent', 1440, '-2 days', isPublished: $isParentPublished);
        $interruptedParent->setLastRebuildStartDate(new \DateTime('-1 minute'));
        $this->em->flush();
        $child = $this->createSegment('a-child', 1440, '-2 days', [$interruptedParent]);
        $this->em->flush();

        $this->assertSame([$child->getId()], $this->getRebuiltIds(['--only-due' => true]));
        $this->assertSame($isChildComplete, null !== $this->reload($child)->getLastBuiltDate());
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function interruptedParentProvider(): iterable
    {
        yield 'parent that will be tried again' => [true, false];
        yield 'unpublished parent, never tried again' => [false, true];
    }

    #[DataProvider('parentIntervalProvider')]
    public function testASegmentThatAnotherRunIsRebuildingIsLeftToThatRun(?int $parentInterval, ?string $parentStart): void
    {
        $parent = $this->createSegment('z-parent', $parentInterval, $parentStart);
        $this->em->flush();
        $child = $this->createSegment('a-child', 1440, '-2 days', [$parent]);
        $this->em->flush();

        $lockOfAnotherRun = $this->lockInAnotherRun($parent);

        $this->assertSame([$child->getId()], $this->getRebuiltIds(['--only-due' => true]));
        $this->assertNull($this->reload($child)->getLastBuiltDate(), 'The child read a parent that was not complete, so it is not complete either.');

        $lockOfAnotherRun->release();

        $this->assertContains($parent->getId(), $this->getRebuiltIds(['--list-id' => $parent->getId()]));
    }

    /**
     * @return iterable<string, array{?int, ?string}>
     */
    public static function parentIntervalProvider(): iterable
    {
        yield 'parent without an interval' => [null, null];
        yield 'parent that is due' => [1440, '-2 days'];
        yield 'parent whose interval has not passed' => [1440, '-1 minute'];
    }

    #[DataProvider('excludedParentProvider')]
    public function testASegmentThatReadsAnExcludedOneIsCompleteUnlessAnotherRunIsRebuildingIt(bool $isRebuiltByAnotherRun, bool $isChildComplete): void
    {
        $excludedParent = $this->createSegment('z-excluded-parent', null);
        $excludedParent->setLastBuiltDate(new \DateTime('-1 day'));
        $this->em->flush();
        $child = $this->createSegment('a-child', 1440, '-2 days', [$excludedParent]);
        $this->em->flush();

        $lockOfAnotherRun = $isRebuiltByAnotherRun ? $this->lockInAnotherRun($excludedParent) : null;

        $this->assertSame([$child->getId()], $this->getRebuiltIds(['--only-due' => true, '--exclude' => [$excludedParent->getId()]]));
        $this->assertSame($isChildComplete, null !== $this->reload($child)->getLastBuiltDate());

        $lockOfAnotherRun?->release();
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function excludedParentProvider(): iterable
    {
        yield 'parent that another run is rebuilding' => [true, false];
        yield 'parent that no run is rebuilding' => [false, true];
    }

    public function testASegmentIsNotCompleteWhenAnotherRunStartsToRebuildTheOneItReads(): void
    {
        $excludedParent = $this->createSegment('z-excluded-parent', 1440, '-2 days');
        $this->em->flush();
        $child = $this->createSegment('a-child', 1440, '-2 days', [$excludedParent]);
        $this->em->flush();

        $this->getService(EventDispatcherInterface::class)->addListener(
            ListPreProcessListEvent::class,
            fn (): int|string => $this->em->getConnection()->update(
                MAUTIC_TABLE_PREFIX.LeadList::TABLE_NAME,
                ['last_rebuild_start_date' => new \DateTime()->format('Y-m-d H:i:s')],
                ['id' => $excludedParent->getId()]
            )
        );

        $this->assertSame([$child->getId()], $this->getRebuiltIds(['--only-due' => true, '--exclude' => [$excludedParent->getId()]]));
        $this->assertNull($this->reload($child)->getLastBuiltDate());
    }

    #[DataProvider('bypassOptionProvider')]
    public function testARunThatBypassesLockingRebuildsASegmentThatAnotherRunLocked(string $bypassOption): void
    {
        $segment = $this->createSegment('locked', null);
        $this->em->flush();
        $lockOfAnotherRun = $this->lockInAnotherRun($segment);

        $this->assertSame([], $this->getRebuiltIds());
        $this->assertSame([$segment->getId()], $this->getRebuiltIds([$bypassOption => true]));

        $lockOfAnotherRun->release();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bypassOptionProvider(): iterable
    {
        yield 'bypass-locking' => ['--bypass-locking'];
        yield 'force, its deprecated name' => ['--force'];
    }

    #[DataProvider('editProvider')]
    public function testOnlyChangedFiltersDoNotWaitForTheInterval(string $field, string $value, bool $isRebuilt): void
    {
        $segment = $this->createSegment('edited', 1440);
        $this->em->flush();
        $this->saveSegmentForm($segment, []);
        $this->assertSame([$segment->getId()], $this->getRebuiltIds(['--only-due' => true]));

        $this->saveSegmentForm($segment, [$field => $value]);

        $this->assertSame($isRebuilt ? [$segment->getId()] : [], $this->getRebuiltIds(['--only-due' => true]));
        $this->assertSame([], $this->getRebuiltIds(['--only-due' => true]));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function editProvider(): iterable
    {
        yield 'filter value' => ['leadlist[filters][0][properties][filter]', 'John', true];
        yield 'name' => ['leadlist[name]', 'New name', false];
    }

    public function testFiltersChangedDuringARebuildAreNotLost(): void
    {
        $segment = $this->createSegment('edited', 1440, '-2 days');
        $this->em->flush();

        $this->getService(EventDispatcherInterface::class)->addListener(
            ListPreProcessListEvent::class,
            fn (): int|string => $this->em->getConnection()->update(MAUTIC_TABLE_PREFIX.LeadList::TABLE_NAME, ['last_rebuild_start_date' => null], ['id' => $segment->getId()])
        );

        $this->assertSame([$segment->getId()], $this->getRebuiltIds(['--only-due' => true]));

        $rebuiltSegment = $this->reload($segment);
        $this->assertNotNull($rebuiltSegment->getLastBuiltTime());
        $this->assertNull($rebuiltSegment->getLastRebuildStartDate(), 'The edit made during the rebuild must be picked up by the next run.');
    }

    public function testASegmentIsNotCompleteWhenTheFiltersOfTheOneItReadsChangeDuringTheRebuild(): void
    {
        $parent = $this->createSegment('z-edited-parent', 1440, '-2 days');
        $this->em->flush();
        $child = $this->createSegment('a-child', 1440, '-2 days', [$parent]);
        $this->em->flush();

        $this->getService(EventDispatcherInterface::class)->addListener(
            ListPreProcessListEvent::class,
            fn (): int|string => $this->em->getConnection()->update(MAUTIC_TABLE_PREFIX.LeadList::TABLE_NAME, ['last_rebuild_start_date' => null], ['id' => $parent->getId()])
        );

        $this->assertSame([$parent->getId(), $child->getId()], $this->getRebuiltIds(['--only-due' => true]));
        $this->assertNull($this->reload($child)->getLastBuiltDate(), 'The child read the members that the old filters of its parent matched.');
    }

    /**
     * The first rebuild of a segment starts after an edit loaded it and before the edit saves the new filters.
     */
    public function testFiltersSavedAfterTheFirstRebuildStartedDoNotWaitForTheInterval(): void
    {
        $segment = $this->createSegment('edited', 1440);
        $this->em->flush();
        $this->em->getConnection()->update(
            MAUTIC_TABLE_PREFIX.LeadList::TABLE_NAME,
            ['last_rebuild_start_date' => gmdate('Y-m-d H:i:s')],
            ['id' => $segment->getId()]
        );

        $segment->setFilters([$this->createFilter('firstname', 'text', 'John')]);
        $this->em->persist($segment);
        $this->em->flush();

        $this->assertSame([$segment->getId()], $this->getRebuiltIds(['--only-due' => true]));
    }

    public function testOnlyDueAddsTheContactsThatMatchNow(): void
    {
        $segment = $this->createSegment('contacts', 1440, '-2 days');
        $contact = new Lead();
        $contact->setFirstname('Anna');
        $this->em->persist($contact);
        $this->em->flush();

        $this->testSymfonyCommand(UpdateLeadListsCommand::NAME, ['--only-due' => true]);

        $this->assertSame(1, $this->getService(LeadListRepository::class)->getLeadCount($segment->getId()));
        $this->assertNotNull($this->reload($segment)->getLastBuiltTime());
    }

    public function testExcludeAppliesToOnlyDue(): void
    {
        $excluded = $this->createSegment('excluded', 30);
        $due      = $this->createSegment('due', 30);
        $this->em->flush();

        $this->assertSame([$due->getId()], $this->getRebuiltIds(['--only-due' => true, '--exclude' => [$excluded->getId()]]));
    }

    public function testOnlyDueRejectsAListId(): void
    {
        $segment = $this->createSegment('segment', 30);
        $this->em->flush();

        $commandTester = $this->testSymfonyCommand(UpdateLeadListsCommand::NAME, ['--only-due' => true, '--list-id' => $segment->getId()]);

        $this->assertSame(Command::INVALID, $commandTester->getStatusCode());
        $this->assertStringContainsString('Use --only-due or --list-id, not both', $commandTester->getDisplay());
        $this->assertNull($this->reload($segment)->getLastRebuildStartDate());
    }

    /**
     * Takes the lock that another run holds while it rebuilds the segment.
     */
    private function lockInAnotherRun(LeadList $segment): LockInterface
    {
        $runDirectory = $this->getService(PathsHelper::class)->getSystemPath('cache').'/../run';
        $this->getService(Filesystem::class)->mkdir($runDirectory);
        $lock = new LockFactory(new FlockStore($runDirectory))->createLock(UpdateLeadListsCommand::SEGMENT_LOCK_KEY_PREFIX.$segment->getId());
        $this->assertTrue($lock->acquire());

        return $lock;
    }

    /**
     * Saves the segment through its form, with the given fields changed.
     *
     * @param array<string, string> $values
     */
    private function saveSegmentForm(LeadList $segment, array $values): void
    {
        $this->em->clear();
        $form = $this->client->request(Request::METHOD_GET, "/s/segments/edit/{$segment->getId()}")->selectButton('leadlist_buttons_apply')->form();
        $form->setValues($values);
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
    }

    /**
     * Runs the command with its locks, which testSymfonyCommand() bypasses, and reads from its output which segments it
     * rebuilt, in order.
     *
     * @param array<string, mixed> $options
     *
     * @return int[]
     */
    private function getRebuiltIds(array $options = []): array
    {
        $this->em->clear();
        $application   = new Application($this->getService(KernelInterface::class));
        $commandTester = new CommandTester($application->find(UpdateLeadListsCommand::NAME));
        $commandTester->execute($options);
        $commandTester->assertCommandIsSuccessful();
        preg_match_all('/Rebuilding contacts for segment (\d+)/', $commandTester->getDisplay(), $matches);

        return array_map(intval(...), $matches[1]);
    }

    /**
     * Creates a segment of contacts named Anna, or of the members of other segments, last rebuilt at the given time.
     *
     * @param LeadList[] $segmentsToRead
     */
    private function createSegment(string $alias, ?int $intervalMinutes, ?string $lastStart = null, array $segmentsToRead = [], bool $isPublished = true): LeadList
    {
        $filters = [] === $segmentsToRead
            ? [$this->createFilter('firstname', 'text', 'Anna', '=')]
            : array_map(fn (LeadList $segment): array => $this->createFilter('leadlist', 'leadlist', [$segment->getId()], 'in'), $segmentsToRead);

        $segment = new LeadList();
        $segment->setName($alias);
        $segment->setPublicName($alias);
        $segment->setAlias($alias);
        $segment->setFilters($filters);
        $segment->setIsPublished($isPublished);
        $segment->setRebuildIntervalMinutes($intervalMinutes);

        if (null !== $lastStart) {
            $segment->setLastRebuildStartDate(new \DateTime($lastStart));
            $segment->setLastBuiltDate(new \DateTime($lastStart));
        }

        $this->em->persist($segment);

        return $segment;
    }

    /**
     * @return array<string, mixed>
     */
    private function createFilter(string $field, string $type, mixed $value, string $operator = '='): array
    {
        return [
            'glue'       => 'and',
            'object'     => 'lead',
            'field'      => $field,
            'type'       => $type,
            'operator'   => $operator,
            'properties' => ['filter' => $value],
        ];
    }

    private function reload(LeadList $segment): LeadList
    {
        $this->em->clear();
        $reloadedSegment = $this->getService(LeadListRepository::class)->getEntity($segment->getId());
        $this->assertInstanceOf(LeadList::class, $reloadedSegment);

        return $reloadedSegment;
    }
}
