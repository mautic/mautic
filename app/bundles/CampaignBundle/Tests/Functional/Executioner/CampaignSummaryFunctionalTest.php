<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Functional\Executioner;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Entity\SummaryRepository;
use Mautic\CampaignBundle\Model\SummaryModel;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use Symfony\Component\HttpFoundation\Request;

final class CampaignSummaryFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    private Campaign $campaign;

    private Lead $contact;

    private Email $email;

    private Event $sendEmail;

    protected function setUp(): void
    {
        $this->configParams['campaign_use_summary'] = true;

        parent::setUp();

        $this->contact  = $this->createLead('John', '', 'john@example.com');
        $this->campaign = $this->createCampaign('Summary campaign');
        $this->email    = $this->createEmail('Summary email');
        $this->addContactToCampaign($this->contact, $this->campaign);
        $this->em->flush();

        $this->sendEmail = $this->createEvent('Send email', $this->campaign, 'email.send', 'action', ['email' => $this->email->getId()]);
    }

    public function testEmailOpenCountsTheDecisionAndItsActions(): void
    {
        $emailOpen = $this->createChildEvent('Opens email', 'email.open', Event::TYPE_DECISION, $this->sendEmail);
        $addPoints = $this->createChildEvent('Adjust points', 'lead.changepoints', Event::TYPE_ACTION, $emailOpen, Event::PATH_ACTION);
        $this->createExecutedLog($this->sendEmail);

        $stat = new Stat();
        $stat->setEmail($this->email);
        $stat->setLead($this->contact);
        $stat->setEmailAddress('john@example.com');
        $stat->setTrackingHash('summarycampaignopen1');
        $stat->setDateSent(new \DateTime('-1 day'));
        $this->em->persist($stat);
        $this->em->flush();
        $this->em->clear();

        $this->logoutUser();
        $this->client->request(Request::METHOD_GET, '/email/summarycampaignopen1.gif', [], [], [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 (KHTML, like Gecko)',
            'REMOTE_ADDR'     => '203.0.113.80',
        ]);
        $this->assertResponseIsSuccessful();

        $this->assertSummarizedOnce($emailOpen);
        $this->assertSummarizedOnce($addPoints);
    }

    public function testScheduledEventIsCounted(): void
    {
        $addPoints = $this->createChildEvent('Adjust points', 'lead.changepoints', Event::TYPE_ACTION, $this->sendEmail);
        $this->createExecutedLog($this->sendEmail);
        $this->createScheduledLog($addPoints);
        $this->em->flush();
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $this->campaign->getId(), '--scheduled-only' => true]);

        $this->assertSummarizedOnce($addPoints);
    }

    public function testExecutedEventIsNotPendingInTheHourItWasScheduled(): void
    {
        $addPoints = $this->createChildEvent('Adjust points', 'lead.changepoints', Event::TYPE_ACTION, $this->sendEmail);
        $this->createExecutedLog($this->sendEmail);
        $log = $this->createScheduledLog($addPoints);
        $log->setTriggerDate(new \DateTime('+1 hour'));

        $otherContact = $this->createLead('Jane', '', 'jane@example.com');
        $this->addContactToCampaign($otherContact, $this->campaign);
        $otherEvent   = $this->createChildEvent('Adjust more points', 'lead.changepoints', Event::TYPE_ACTION, $this->sendEmail);
        $otherLog     = $this->createScheduledLog($otherEvent);
        $remainingLog = $this->createCampaignLeadEventLog($otherContact, $otherEvent, $this->campaign);
        $remainingLog->setDateTriggered(new \DateTime('-1 day'));
        $remainingLog->setTriggerDate(new \DateTime('+1 hour'));
        $otherLog->setTriggerDate(new \DateTime('+1 hour'));
        $this->em->flush();

        $summaryModel = self::getContainer()->get(SummaryModel::class);
        $summaryModel->updateSummary([$log, $otherLog, $remainingLog]);
        $summaryModel->persistSummaries();
        $this->assertSame([0, 1, 0], $this->getSummary($addPoints));
        $this->assertSame([0, 2, 0], $this->getSummary($otherEvent));

        foreach ([$log, $otherLog] as $dueLog) {
            $this->connection->update(
                MAUTIC_TABLE_PREFIX.'campaign_lead_event_log',
                ['trigger_date' => date('Y-m-d H:i:s', strtotime('-1 minute'))],
                ['id' => $dueLog->getId()]
            );
        }
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $this->campaign->getId(), '--scheduled-only' => true]);

        $this->assertSame([0, 1, 1], $this->getSummary($addPoints));
        $this->assertSame([0, 2, 1], $this->getSummary($otherEvent));
    }

    public function testRedirectedEventIsNotPendingAnyMore(): void
    {
        $deletedEvent = $this->createChildEvent('Deleted points', 'lead.changepoints', Event::TYPE_ACTION, $this->sendEmail);
        $replacement  = $this->createChildEvent('Adjust points', 'lead.changepoints', Event::TYPE_ACTION, $this->sendEmail);
        $deletedEvent->setDeleted(new \DateTime());
        $deletedEvent->setRedirectEvent($replacement);
        $this->createExecutedLog($this->sendEmail);
        $log = $this->createScheduledLog($deletedEvent);
        $this->em->flush();

        $summaryModel = self::getContainer()->get(SummaryModel::class);
        $summaryModel->updateSummary([$log]);
        $summaryModel->persistSummaries();
        $this->assertSame(1, $this->countSummaryRows($deletedEvent));

        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:execute', ['--scheduled-log-ids' => $log->getId()]);

        $this->assertSummarizedOnce($replacement);
        $this->assertSame(0, $this->countSummaryRows($deletedEvent));
    }

    public function testEventRedirectedBeforeTheCampaignIsPublishedIsNotPendingAnyMore(): void
    {
        $deletedEvent = $this->createChildEvent('Deleted points', 'lead.changepoints', Event::TYPE_ACTION, $this->sendEmail);
        $replacement  = $this->createChildEvent('Adjust points', 'lead.changepoints', Event::TYPE_ACTION, $this->sendEmail);
        $deletedEvent->setDeleted(new \DateTime());
        $deletedEvent->setRedirectEvent($replacement);
        $this->campaign->setPublishUp(new \DateTime('+1 day'));
        $this->em->persist($this->campaign);
        $this->createExecutedLog($this->sendEmail);
        $log = $this->createScheduledLog($deletedEvent);
        $this->em->flush();

        $summaryModel = self::getContainer()->get(SummaryModel::class);
        $summaryModel->updateSummary([$log]);
        $summaryModel->persistSummaries();
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:execute', ['--scheduled-log-ids' => $log->getId()]);

        $this->assertSame([0, 1, 0], $this->getSummary($replacement));
        $this->assertSame(0, $this->countSummaryRows($deletedEvent));

        $this->connection->update(MAUTIC_TABLE_PREFIX.'campaigns', ['publish_up' => null], ['id' => $this->campaign->getId()]);
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:execute', ['--scheduled-log-ids' => $log->getId()]);

        $this->assertSummarizedOnce($replacement);
        $this->assertSame(0, $this->countSummaryRows($deletedEvent));
    }

    public function testEventExecutedByLogIdIsCounted(): void
    {
        $addPoints = $this->createChildEvent('Adjust points', 'lead.changepoints', Event::TYPE_ACTION, $this->sendEmail);
        $this->createExecutedLog($this->sendEmail);
        $log = $this->createScheduledLog($addPoints);
        $this->em->flush();
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:execute', ['--scheduled-log-ids' => $log->getId()]);

        $this->assertSummarizedOnce($addPoints);
    }

    public function testInactiveEventIsCounted(): void
    {
        $emailOpen = $this->createChildEvent('Opens email', 'email.open', Event::TYPE_DECISION, $this->sendEmail);
        $addPoints = $this->createChildEvent('Adjust points', 'lead.changepoints', Event::TYPE_ACTION, $emailOpen, Event::PATH_INACTION);
        $this->createExecutedLog($this->sendEmail);
        $this->em->flush();
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:trigger', ['--campaign-id' => $this->campaign->getId(), '--inactive-only' => true]);

        $this->assertSummarizedOnce($addPoints);
    }

    public function testResumedEventIsCounted(): void
    {
        $addPoints = $this->createChildEvent('Adjust points', 'lead.changepoints', Event::TYPE_ACTION, $this->sendEmail);
        $addPoints->setDateLinked(new \DateTime('-2 days'));
        $this->createExecutedLog($this->sendEmail);
        $this->em->flush();
        $this->em->clear();

        $this->testSymfonyCommand('mautic:campaigns:resume-stuck', ['campaign-id' => $this->campaign->getId()]);

        $this->assertSummarizedOnce($addPoints);
    }

    private function createChildEvent(string $name, string $type, string $eventType, Event $parent, ?string $decisionPath = null): Event
    {
        $event = $this->createEvent($name, $this->campaign, $type, $eventType, Event::TYPE_ACTION === $eventType ? ['points' => 5] : []);
        $event->setParent($parent);
        $event->setDecisionPath($decisionPath);
        $parent->addChild($event);

        return $event;
    }

    private function createExecutedLog(Event $event): LeadEventLog
    {
        $log = $this->createCampaignLeadEventLog($this->contact, $event, $this->campaign);
        $log->setDateTriggered(new \DateTime('-1 day'));

        return $log;
    }

    private function createScheduledLog(Event $event): LeadEventLog
    {
        $log = $this->createCampaignLeadEventLog($this->contact, $event, $this->campaign);
        $log->setDateTriggered(new \DateTime('-1 day'));
        $log->setTriggerDate(new \DateTime('-1 minute'));

        return $log;
    }

    private function countSummaryRows(Event $event): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'campaign_summary WHERE event_id = :eventId',
            ['eventId' => $event->getId()]
        );
    }

    private function assertSummarizedOnce(Event $event): void
    {
        $this->assertSame(1, $this->getSummary($event)[2], sprintf('"%s" should be counted as completed once.', $event->getName()));
    }

    /**
     * @return array<int|string, int|string>
     */
    private function getSummary(Event $event): array
    {
        $counts = self::getContainer()->get(SummaryRepository::class)->getCampaignLogCounts($this->campaign->getId());

        $this->assertArrayHasKey($event->getId(), $counts, sprintf('"%s" has no summary.', $event->getName()));

        return $counts[$event->getId()];
    }
}
