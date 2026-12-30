<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Executioner;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Entity\LeadEventLogRepository;
use Mautic\CampaignBundle\Entity\LeadRepository;
use Mautic\CampaignBundle\Executioner\ContactFinder\InactiveContactFinder;
use Mautic\CampaignBundle\Executioner\ContactFinder\Limiter\ContactLimiter;
use Mautic\CampaignBundle\Executioner\ContactFinder\ScheduledContactFinder;
use Mautic\CampaignBundle\Executioner\EventExecutioner;
use Mautic\CampaignBundle\Executioner\Helper\EventRedirectionHelper;
use Mautic\CampaignBundle\Executioner\Helper\InactiveHelper;
use Mautic\CampaignBundle\Executioner\InactiveExecutioner;
use Mautic\CampaignBundle\Executioner\ScheduledExecutioner;
use Mautic\CampaignBundle\Executioner\Scheduler\EventScheduler;
use Mautic\CoreBundle\Command\ModeratedCommand;
use Mautic\CoreBundle\Event\JobExtendTimeEvent;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\ProcessSignal\ProcessSignalService;
use Mautic\CoreBundle\Tests\Unit\Command\src\FakeModeratedCommand;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\PdoStore;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PhaseLockRenewalTest extends TestCase
{
    #[DataProvider('phases')]
    public function testBatchesRenewCommandAndEmailLeases(string $phase): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('SQLite is required for a real expiring lock store.');
        }
        $store = new PdoStore(new \PDO('sqlite::memory:'), [], 0.0, 4);
        $factory = new LockFactory($store);
        $command = new FakeModeratedCommand($this->createStub(PathsHelper::class), $this->createStub(CoreParametersHelper::class));
        $locks = [];
        foreach (['command', 'campaign-email'] as $name) {
            $locks[$name] = $factory->createLock($name, 4);
            $this->assertTrue($locks[$name]->acquire());
        }
        (new \ReflectionProperty(ModeratedCommand::class, 'locks'))->setValue($command, $locks);
        (new \ReflectionProperty(ModeratedCommand::class, 'lockExpiration'))->setValue($command, 4);
        $dispatcher = new EventDispatcher();
        $renewals = 0;
        $dispatcher->addListener(JobExtendTimeEvent::class, static function () use ($command, &$renewals): void {
            $command->refreshLocks();
            ++$renewals;
        });
        $campaign = $this->createStub(Campaign::class);
        $campaign->method('getId')->willReturn(1);
        $campaign->method('isPublished')->willReturn(true);
        $event = $this->createStub(Event::class);
        $event->method('getId')->willReturn(1);
        $event->method('getCampaign')->willReturn($campaign);
        $event->method('getNegativeChildren')->willReturn(new ArrayCollection());
        $redirect = $this->createStub(EventRedirectionHelper::class);
        $redirect->method('handleEventRedirection')->willReturn($event);
        $scheduler = $this->createStub(EventScheduler::class);
        $scheduler->method('validateExecutionDateTime')->willReturn(new \DateTime());
        $executor = $this->createMock(EventExecutioner::class);
        $executor->method('getExecutionDate')->willReturn(new \DateTime());
        $limiter = new ContactLimiter(1, 0, 0, 0);
        $wait = static function (): void {
            usleep(1_500_000);
        };
        try {
            if ('scheduled' === $phase) {
                $log = $this->createStub(LeadEventLog::class);
                $log->method('getEvent')->willReturn($event);
                $repo = $this->createStub(LeadEventLogRepository::class);
                $repo->method('getScheduledCounts')->willReturn([1 => 3]);
                $repo->method('getScheduled')->willReturnOnConsecutiveCalls(new ArrayCollection([$log]), new ArrayCollection([$log]), new ArrayCollection([$log]), new ArrayCollection());
                $finder = $this->createStub(ScheduledContactFinder::class);
                $finder->method('hydrateContacts')->willReturn(new ArrayCollection());
                $executor->expects($this->exactly(3))->method('executeLogs')->willReturnCallback($wait);
                $executioner = new ScheduledExecutioner($repo, new NullLogger(), $this->createStub(TranslatorInterface::class), $executor, $scheduler, $finder, $this->createStub(ProcessSignalService::class), $this->createStub(EntityManagerInterface::class), $redirect, $this->createStub(LeadRepository::class), $dispatcher);
            } else {
                $original = $event;
                if ('redirected' === $phase) {
                    $original = $this->createStub(Event::class);
                    $original->method('getId')->willReturn(2);
                    $executor->expects($this->exactly(3))->method('executeEventsForContacts')->willReturnCallback($wait);
                }
                $campaign->method('getEventsByType')->willReturn(new ArrayCollection([$original]));
                $finder = $this->createStub(InactiveContactFinder::class);
                $finder->method('getContacts')->willReturnOnConsecutiveCalls(new ArrayCollection([1 => new Lead()]), new ArrayCollection([2 => new Lead()]), new ArrayCollection([3 => new Lead()]), new ArrayCollection());
                $helper = $this->createMock(InactiveHelper::class);
                $helper->expects('redirected' === $phase ? $this->never() : $this->exactly(3))->method('getEarliestInactiveDateTime')->willReturnCallback(static function () use ($wait): \DateTime {
                    $wait();

                    return new \DateTime();
                });
                $scheduler->method('getSortedExecutionDates')->willReturn([]);
                $executioner = new InactiveExecutioner($finder, new NullLogger(), $this->createStub(TranslatorInterface::class), $scheduler, $helper, $executor, $this->createStub(ProcessSignalService::class), $redirect, $this->createStub(LeadRepository::class), $dispatcher);
            }
            $started = microtime(true);
            $executioner->execute($campaign, $limiter);
            $this->assertGreaterThan(4, microtime(true) - $started);
            $this->assertSame(3, $renewals);
            foreach (array_keys($locks) as $name) {
                $this->assertFalse($factory->createLock($name, 4)->acquire(), $name.' lease must remain owned after work longer than its original TTL');
            }
        } finally {
            $command->forceCompleteRun();
        }
        foreach (array_keys($locks) as $name) {
            $next = $factory->createLock($name, 4);
            $this->assertTrue($next->acquire());
            $next->release();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function phases(): iterable
    {
        yield 'scheduled batches' => ['scheduled'];
        yield 'inactive batches' => ['inactive'];
        yield 'redirected inactive batches' => ['redirected'];
    }
}
