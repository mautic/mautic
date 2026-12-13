<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Executioner;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadRepository;
use Mautic\CampaignBundle\Executioner\ContactFinder\InactiveContactFinder;
use Mautic\CampaignBundle\Executioner\ContactFinder\Limiter\ContactLimiter;
use Mautic\CampaignBundle\Executioner\EventExecutioner;
use Mautic\CampaignBundle\Executioner\Helper\EventRedirectionHelper;
use Mautic\CampaignBundle\Executioner\Helper\InactiveHelper;
use Mautic\CampaignBundle\Executioner\InactiveExecutioner;
use Mautic\CampaignBundle\Executioner\Result\Counter;
use Mautic\CampaignBundle\Executioner\Scheduler\EventScheduler;
use Mautic\CoreBundle\ProcessSignal\ProcessSignalService;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Output\BufferedOutput;

#[AllowMockObjectsWithoutExpectations]
final class InactiveExecutionerTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CampaignBundle\Executioner\ContactFinder\InactiveContactFinder
     */
    private MockObject $inactiveContactFinder;

    private Stub&Translator $translator;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CampaignBundle\Executioner\Scheduler\EventScheduler
     */
    private MockObject $eventScheduler;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CampaignBundle\Executioner\Helper\InactiveHelper
     */
    private MockObject $inactiveHelper;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CampaignBundle\Executioner\EventExecutioner
     */
    private MockObject $eventExecutioner;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CampaignBundle\Executioner\Helper\EventRedirectionHelper
     */
    private MockObject $redirectionHelper;

    protected function setUp(): void
    {
        $this->inactiveContactFinder = $this->createMock(InactiveContactFinder::class);

        $this->translator = $this->createStub(Translator::class);

        $this->eventScheduler = $this->createMock(EventScheduler::class);

        $this->inactiveHelper = $this->createMock(InactiveHelper::class);

        $this->eventExecutioner = $this->createMock(EventExecutioner::class);
        $this->eventExecutioner->method('getExecutionDate')->willReturn(new \DateTime());

        $this->redirectionHelper = $this->createMock(EventRedirectionHelper::class);

        // Configure the redirection helper mock to return the event it receives
        $this->redirectionHelper->method('handleEventRedirection')
            ->willReturnCallback(fn (Event $event): Event => $event);
    }

    public function testNoContactsFoundResultsInNothingExecuted(): void
    {
        $campaign = new Campaign();

        $this->inactiveContactFinder->expects($this->never())
            ->method('getContactCount');

        $limiter = new ContactLimiter(0, 0, 0, 0);
        $counter = $this->getExecutioner()->execute($campaign, $limiter, new BufferedOutput());
        $this->assertInstanceOf(Counter::class, $counter);

        $this->assertSame(0, $counter->getEvaluated());
    }

    public function testNoEventsFoundResultsInNothingExecuted(): void
    {
        $decision = new Event();
        $decision->setEventType(Event::TYPE_DECISION);
        ReflectionHelper::setEntityId($decision, 1);
        $campaign = new Campaign();
        $campaign->addEvent(0, $decision);

        $this->inactiveContactFinder->expects($this->once())
            ->method('getContactCount')
            ->willReturn(0);

        $limiter = new ContactLimiter(0, 0, 0, 0);
        $counter = $this->getExecutioner()->execute($campaign, $limiter, new BufferedOutput());
        $this->assertInstanceOf(Counter::class, $counter);

        $this->assertSame(0, $counter->getTotalEvaluated());
    }

    public function testNextBatchOfContactsAreExecuted(): void
    {
        $decision = new Event();
        $decision->setEventType(Event::TYPE_DECISION);
        ReflectionHelper::setEntityId($decision, 1);
        $campaign = new Campaign();
        $campaign->addEvent(0, $decision);
        ReflectionHelper::setEntityId($campaign, 1);

        $limiter = new ContactLimiter(0, 0, 0, 0);

        $this->inactiveContactFinder->expects($this->once())
            ->method('getContactCount')
            ->willReturn(2);

        $this->inactiveContactFinder->expects($this->exactly(3))
            ->method('getContacts')
            ->with(1, $decision, $limiter)
            ->willReturnOnConsecutiveCalls(
                new ArrayCollection([3 => new Lead()]),
                new ArrayCollection([10 => new Lead()]),
                new ArrayCollection([])
            );

        $this->inactiveHelper->expects($this->exactly(2))
            ->method('getEarliestInactiveDateTime')
            ->willReturn(new \DateTime());

        $this->eventScheduler->expects($this->exactly(2))
            ->method('getSortedExecutionDates')
            ->willReturn([]);

        $this->getExecutioner()->execute($campaign, $limiter, new BufferedOutput());
    }

    public function testValidationExecutesNothingIfCampaignUnpublished(): void
    {
        $campaign = new Campaign();
        $campaign->setIsPublished(false);

        $event = new Event();
        $event->setCampaign($campaign);

        $this->inactiveHelper->expects($this->once())
            ->method('getCollectionByDecisionId')
            ->with(1)
            ->willReturn(new ArrayCollection([$event]));

        $this->inactiveContactFinder->expects($this->never())
            ->method('getContacts');

        $limiter = new ContactLimiter(0, 0, 0, 0);

        $counter = $this->getExecutioner()->validate(1, $limiter, new BufferedOutput());
        $this->assertInstanceOf(Counter::class, $counter);
        $this->assertSame(0, $counter->getTotalEvaluated());
    }

    public function testValidationEvaluatesFoundEvents(): void
    {
        $campaign = new Campaign();
        $campaign->setIsPublished(true);
        ReflectionHelper::setEntityId($campaign, 1);

        $decision = new Event();
        $decision->setCampaign($campaign);

        $limiter = new ContactLimiter(0, 0, 0, 0);

        $this->inactiveHelper->expects($this->once())
            ->method('getCollectionByDecisionId')
            ->with(1)
            ->willReturn(new ArrayCollection([$decision]));

        $this->inactiveContactFinder->expects($this->once())
            ->method('getContactCount')
            ->willReturn(2);

        $this->inactiveContactFinder->expects($this->exactly(3))
            ->method('getContacts')
            ->with(1, $decision, $limiter)
            ->willReturnOnConsecutiveCalls(
                new ArrayCollection([3 => new Lead()]),
                new ArrayCollection([10 => new Lead()]),
                new ArrayCollection([])
            );

        $this->inactiveHelper->expects($this->exactly(2))
            ->method('getEarliestInactiveDateTime')
            ->willReturn(new \DateTime());

        $this->eventScheduler->expects($this->exactly(2))
            ->method('getSortedExecutionDates')
            ->willReturn([]);

        $this->getExecutioner()->validate(1, $limiter, new BufferedOutput());
    }

    private function getExecutioner(): InactiveExecutioner
    {
        return new InactiveExecutioner(
            $this->inactiveContactFinder,
            new NullLogger(),
            $this->translator,
            $this->eventScheduler,
            $this->inactiveHelper,
            $this->eventExecutioner,
            $this->createStub(ProcessSignalService::class),
            $this->redirectionHelper,
            $this->createStub(LeadRepository::class)
        );
    }
}
