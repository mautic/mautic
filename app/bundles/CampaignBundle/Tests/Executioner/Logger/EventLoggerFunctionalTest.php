<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Executioner\Logger;

use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\Lead as CampaignMember;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Executioner\Logger\EventLogger;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Traits\LoggerTrait;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class EventLoggerFunctionalTest extends MauticMysqlTestCase
{
    use LoggerTrait;

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideMomentsOfDeletion(): iterable
    {
        yield 'after its first step ran' => [CampaignEvents::ON_EVENT_EXECUTED_BATCH];
        yield 'before its last step is saved' => [CampaignEvents::ON_EVENT_SCHEDULED];
    }

    /**
     * A contact deleted while campaigns run is left out, and the other contacts of each campaign get their next steps.
     */
    #[DataProvider('provideMomentsOfDeletion')]
    public function testOtherContactsGoOnWhenAContactIsDeletedDuringTheRun(string $deletionEventName): void
    {
        $contacts                 = [$this->createContact(), $this->createContact(), $this->createContact()];
        $lastStepOfFirstCampaign  = $this->createLastStep($this->createCampaign($contacts));
        $lastStepOfSecondCampaign = $this->createLastStep($this->createCampaign($contacts));
        $this->em->flush();
        $this->em->clear();
        [$firstContactId, $deletedContactId, $lastContactId] = array_map(static fn (Lead $contact): int => $contact->getId(), $contacts);

        self::getContainer()->get(EventDispatcherInterface::class)->addListener($deletionEventName, function () use ($deletedContactId): void {
            $this->connection->delete($this->em->getClassMetadata(Lead::class)->getTableName(), ['id' => $deletedContactId]);
        });
        $this->testSymfonyCommand('mautic:campaigns:trigger');

        $this->assertSame([$firstContactId, $lastContactId], $this->getContactIdsWaitingForStep($lastStepOfFirstCampaign));
        $this->assertSame([$firstContactId, $lastContactId], $this->getContactIdsWaitingForStep($lastStepOfSecondCampaign));
        $this->assertTrue($this->testHandler->hasNoticeThatContains(sprintf('Contact ID# %d was deleted', $deletedContactId)));
    }

    /**
     * A log whose step is missing is still an error, and the next campaign of the run gets only its own logs.
     */
    public function testLogOfAMissingStepIsAnErrorAndLeavesNothingForTheNextCampaign(): void
    {
        $contact            = $this->createContact();
        $campaign           = $this->createCampaign([$contact]);
        $existingStep       = $this->createStep($campaign);
        $missingStep        = $this->createStep($campaign);
        $stepOfNextCampaign = $this->createStep($this->createCampaign([$contact]));
        $this->em->flush();
        $this->connection->delete($this->em->getClassMetadata(Event::class)->getTableName(), ['id' => $missingStep->getId()]);

        $eventLogger = self::getContainer()->get(EventLogger::class);
        for ($rotation = 1; $rotation <= 20; ++$rotation) {
            $eventLogger->queueToPersist($eventLogger->buildLogEntry($existingStep, $contact)->setRotation($rotation));
        }
        $eventLogger->queueToPersist($eventLogger->buildLogEntry($missingStep, $contact));

        try {
            $eventLogger->persistQueuedLogs();
            $this->fail('The log of a missing step was left out without an error.');
        } catch (ForeignKeyConstraintViolationException) {
        }

        $logOfNextCampaign = $eventLogger->buildLogEntry($stepOfNextCampaign, $contact);
        $eventLogger->queueToPersist($logOfNextCampaign);
        $logIdsOfNextCampaign = $eventLogger->persistQueuedLogs()->getKeys();

        $this->assertSame([$logOfNextCampaign->getId()], $logIdsOfNextCampaign);
    }

    private function createContact(): Lead
    {
        $contact = new Lead();
        $this->em->persist($contact);

        return $contact;
    }

    /**
     * @param Lead[] $contacts
     */
    private function createCampaign(array $contacts): Campaign
    {
        $campaign = new Campaign();
        $campaign->setName('Campaign');
        $campaign->setIsPublished(true);
        $this->em->persist($campaign);

        foreach ($contacts as $contact) {
            $member = new CampaignMember();
            $member->setCampaign($campaign);
            $member->setLead($contact);
            $member->setDateAdded(new \DateTime());
            $this->em->persist($member);
        }

        return $campaign;
    }

    /**
     * Adds three steps to the campaign, two that run at once and a last one that runs a day later, and returns the last one.
     */
    private function createLastStep(Campaign $campaign): Event
    {
        $lastStep = $this->createStep($campaign, $this->createStep($campaign, $this->createStep($campaign)));
        $lastStep->setTriggerMode(Event::TRIGGER_MODE_INTERVAL);
        $lastStep->setTriggerInterval(1);
        $lastStep->setTriggerIntervalUnit('d');

        return $lastStep;
    }

    private function createStep(Campaign $campaign, ?Event $previousStep = null): Event
    {
        $step = new Event();
        $step->setCampaign($campaign);
        $step->setParent($previousStep);
        $step->setName('Remove Do Not Contact');
        $step->setType('lead.removednc');
        $step->setEventType(Event::TYPE_ACTION);
        $step->setTriggerMode(Event::TRIGGER_MODE_IMMEDIATE);
        $step->setProperties(['channels' => ['email']]);
        $this->em->persist($step);

        return $step;
    }

    /**
     * @return int[]
     */
    private function getContactIdsWaitingForStep(Event $step): array
    {
        $logTable = $this->em->getClassMetadata(LeadEventLog::class)->getTableName();

        return array_map(intval(...), $this->connection->fetchFirstColumn("SELECT lead_id FROM {$logTable} WHERE event_id = ? AND is_scheduled = 1 ORDER BY lead_id", [$step->getId()]));
    }
}
