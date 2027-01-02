<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\EventListener;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\ReportBundle\Tests\Functional\AbstractReportSubscriberTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ReportSubscriberFunctionalTest extends AbstractReportSubscriberTestCase
{
    public function testLeadReportWithDncListColumn(): void
    {
        $leads[] = $this->createContact('test1@example.com');
        $leads[] = $this->createContact('test2@example.com');
        $leads[] = $this->createContact('test3@example.com');
        $this->em->flush();

        $this->createDnc('email', $leads[0], DoNotContact::BOUNCED);
        $this->createDnc('email', $leads[1], DoNotContact::MANUAL);
        $this->createDnc('email', $leads[2], DoNotContact::UNSUBSCRIBED);
        $this->createDnc('sms', $leads[2], DoNotContact::MANUAL);
        $this->em->flush();

        $report = $this->createReport(
            source: 'leads',
            columns: ['l.id', 'dnc_preferences'],
            order: [['column' => 'l.id', 'direction' => 'ASC']]
        );

        $expectedReport = [
            // id, dnc_preferences
            [(string) $leads[0]->getId(), 'DNC Bounced: Email'],
            [(string) $leads[1]->getId(), 'DNC Manually Unsubscribed: Email'],
            [(string) $leads[2]->getId(), 'DNC Manually Unsubscribed: Text Message, DNC Unsubscribed: Email'],
        ];
        $this->verifyReport($report->getId(), $expectedReport);
        $this->verifyApiReport($report->getId(), $expectedReport);
    }

    public function testLeadReportWithDncListFilterIn(): void
    {
        $leads[] = $this->createContact('test1@example.com');
        $leads[] = $this->createContact('test2@example.com');
        $leads[] = $this->createContact('test3@example.com');
        $this->em->flush();

        $this->createDnc('email', $leads[0], DoNotContact::BOUNCED);
        $this->createDnc('email', $leads[2], DoNotContact::UNSUBSCRIBED);
        $this->createDnc('sms', $leads[2], DoNotContact::MANUAL);
        $this->em->flush();

        $report = $this->createReport(
            source: 'leads',
            columns: ['l.id', 'dnc_preferences'],
            filters: [
                [
                    'column'    => 'dnc_preferences',
                    'glue'      => 'and',
                    'dynamic'   => null,
                    'condition' => 'in',
                    'value'     => [
                        'email:'.DoNotContact::UNSUBSCRIBED,
                        'email:'.DoNotContact::BOUNCED,
                    ],
                ],
            ],
            order: [['column' => 'l.id', 'direction' => 'ASC']]
        );

        $expectedReport = [
            // id, dnc_preferences
            [(string) $leads[0]->getId(), 'DNC Bounced: Email'],
            [(string) $leads[2]->getId(), 'DNC Manually Unsubscribed: Text Message, DNC Unsubscribed: Email'],
        ];
        $this->verifyReport($report->getId(), $expectedReport);
        $this->verifyApiReport($report->getId(), $expectedReport);
    }

    public function testLeadReportWithDncListFilterNotIn(): void
    {
        $leads[] = $this->createContact('test1@example.com');
        $leads[] = $this->createContact('test2@example.com');
        $leads[] = $this->createContact('test3@example.com');
        $this->em->flush();

        $this->createDnc('email', $leads[0], DoNotContact::BOUNCED);
        $this->createDnc('email', $leads[1], DoNotContact::MANUAL);
        $this->createDnc('sms', $leads[2], DoNotContact::MANUAL);
        $this->em->flush();

        $report = $this->createReport(
            source: 'leads',
            columns: ['l.id', 'dnc_preferences'],
            filters: [
                [
                    'column'    => 'dnc_preferences',
                    'glue'      => 'and',
                    'dynamic'   => null,
                    'condition' => 'notIn',
                    'value'     => ['email:'.DoNotContact::BOUNCED], // Exclude bounced emails
                ],
            ],
            order: [['column' => 'l.id', 'direction' => 'ASC']]
        );

        $expectedReport = [
            [(string) $leads[1]->getId(), 'DNC Manually Unsubscribed: Email'],
            [(string) $leads[2]->getId(), 'DNC Manually Unsubscribed: Text Message'],
        ];
        $this->verifyReport($report->getId(), $expectedReport);
        $this->verifyApiReport($report->getId(), $expectedReport);
    }

    public function testLeadReportWithDncListFilterEmpty(): void
    {
        $leads[] = $this->createContact('test1@example.com');
        $leads[] = $this->createContact('test2@example.com');
        $leads[] = $this->createContact('test3@example.com');
        $this->em->flush();

        // Only add DNC for the first two contacts
        $this->createDnc('email', $leads[0], DoNotContact::BOUNCED);
        $this->createDnc('email', $leads[1], DoNotContact::MANUAL);
        $this->em->flush();

        $report = $this->createReport(
            source: 'leads',
            columns: ['l.id', 'dnc_preferences'],
            filters: [
                [
                    'column'    => 'dnc_preferences',
                    'glue'      => 'and',
                    'dynamic'   => null,
                    'condition' => 'empty',
                    'value'     => [], // Empty value as we're looking for contacts without DNC
                ],
            ],
            order: [['column' => 'l.id', 'direction' => 'ASC']]
        );

        $expectedReport = [
            [(string) $leads[2]->getId(), ''], // Only the contact without DNC
        ];
        $this->verifyReport($report->getId(), $expectedReport);
        $this->verifyApiReport($report->getId(), $expectedReport);
    }

    public function testLeadReportWithDncListFilterNotEmpty(): void
    {
        $leads[] = $this->createContact('test1@example.com');
        $leads[] = $this->createContact('test2@example.com');
        $leads[] = $this->createContact('test3@example.com');
        $this->em->flush();

        // Add DNC for the first two contacts
        $this->createDnc('email', $leads[0], DoNotContact::BOUNCED);
        $this->createDnc('email', $leads[1], DoNotContact::MANUAL);
        $this->em->flush();

        $report = $this->createReport(
            source: 'leads',
            columns: ['l.id', 'dnc_preferences'],
            filters: [
                [
                    'column'    => 'dnc_preferences',
                    'glue'      => 'and',
                    'dynamic'   => null,
                    'condition' => 'notEmpty',
                    'value'     => [], // Empty value as we're looking for any contacts with DNC
                ],
            ],
            order: [['column' => 'l.id', 'direction' => 'ASC']]
        );

        $expectedReport = [
            [(string) $leads[0]->getId(), 'DNC Bounced: Email'],
            [(string) $leads[1]->getId(), 'DNC Manually Unsubscribed: Email'],
        ];
        $this->verifyReport($report->getId(), $expectedReport);
        $this->verifyApiReport($report->getId(), $expectedReport);
    }

    public function testLeadReportWithEmailDomainColumn(): void
    {
        $leads[] = $this->createContact('test1@d1.example.com');
        $leads[] = $this->createContact('test2@d2.example.com');
        $leads[] = $this->createContact('test3@d3.example.com');
        $this->em->flush();

        $report = $this->createReport(
            source: 'leads',
            columns: ['l.id', 'l.generated_email_domain'],
            order: [['column' => 'l.id', 'direction' => 'ASC']]
        );

        $expectedReport = [
            // id, generated_email_domain
            [(string) $leads[0]->getId(), 'd1.example.com'],
            [(string) $leads[1]->getId(), 'd2.example.com'],
            [(string) $leads[2]->getId(), 'd3.example.com'],
        ];
        $this->verifyReport($report->getId(), $expectedReport);
        $this->verifyApiReport($report->getId(), $expectedReport);
    }

    /**
     * @param array<int, array{string, string}> $expectedReport
     */
    #[DataProvider('dataAttributionReports')]
    public function testAttributionReportIgnoresDecisionsAfterTheAttributionDate(string $source, array $expectedReport): void
    {
        $contact = $this->createContact('buyer@example.com');
        $this->createDecision($contact, 'A', '-14 days');
        $this->createDecision($contact, 'Scheduled', '-12 days', true);
        $this->createDecision($contact, 'B', '-10 days');
        $this->createDecision($contact, 'Later 1', '-2 days');
        $this->createDecision($contact, 'Later 2', '-1 day');
        $this->em->flush();
        $this->connection->update(
            MAUTIC_TABLE_PREFIX.'leads',
            ['attribution' => 1000, 'attribution_date' => (new \DateTime('-5 days'))->format('Y-m-d')],
            ['id' => $contact->getId()]
        );

        $report = $this->createReport(
            source: $source,
            columns: ['c.name', 'l.attribution'],
            order: [['column' => 'c.name', 'direction' => 'ASC']]
        );

        $this->verifyReport($report->getId(), $expectedReport);
    }

    /**
     * @return iterable<string, array{string, array<int, array{string, string}>}>
     */
    public static function dataAttributionReports(): iterable
    {
        yield 'first touch' => ['contact.attribution.first', [['A', '1,000.0000']]];
        yield 'last touch' => ['contact.attribution.last', [['B', '1,000.0000']]];
        yield 'multi touch' => ['contact.attribution.multi', [['A', '500.0000'], ['B', '500.0000']]];
    }

    private function createDecision(Lead $contact, string $campaignName, string $date, bool $isScheduled = false): void
    {
        $campaign = new Campaign();
        $campaign->setName($campaignName);
        $this->em->persist($campaign);

        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName('Submits form');
        $event->setType('form.submit');
        $event->setEventType('decision');
        $this->em->persist($event);

        $log = new LeadEventLog();
        $log->setLead($contact);
        $log->setCampaign($campaign);
        $log->setEvent($event);
        $log->setDateTriggered(new \DateTime($date.' 12:00', new \DateTimeZone('UTC')));
        $log->setIsScheduled($isScheduled);
        $this->em->persist($log);
    }

    public function createDnc(string $channel, Lead $contact, int $reason): DoNotContact
    {
        $dnc = new DoNotContact();
        $dnc->setChannel($channel);
        $dnc->setLead($contact);
        $dnc->setReason($reason);
        $dnc->setDateAdded(new \DateTime());
        $this->em->persist($dnc);

        return $dnc;
    }

    private function createContact(string $email): Lead
    {
        $lead = new Lead();
        $lead->setEmail($email);
        $this->em->persist($lead);

        return $lead;
    }
}
