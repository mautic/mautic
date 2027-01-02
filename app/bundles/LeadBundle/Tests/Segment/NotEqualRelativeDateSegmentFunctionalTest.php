<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Segment;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\LeadBundle\Event\SegmentDictionaryGenerationEvent;
use Mautic\LeadBundle\LeadEvents;
use Mautic\LeadBundle\Segment\Query\Filter\ForeignValueFilterQueryBuilder;
use Mautic\PageBundle\Entity\Hit;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class NotEqualRelativeDateSegmentFunctionalTest extends MauticMysqlTestCase
{
    private string $startDay;

    protected function setUp(): void
    {
        parent::setUp();

        $this->startDay = gmdate('Y-m-d');
    }

    /**
     * Gives each filter with each period and a moment inside that period.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function filterAndPeriodProvider(): iterable
    {
        foreach (['lead_email_sent_date', 'hit_url_date'] as $field) {
            yield $field.' today' => [$field, 'today', 'today 12:00'];
            yield $field.' last week' => [$field, 'last week', 'monday last week +2 days 12:00'];
            yield $field.' this week' => [$field, 'this week', 'monday this week +2 days 12:00'];
            yield $field.' next week' => [$field, 'next week', 'monday next week +2 days 12:00'];
        }
    }

    /**
     * Checks that only contacts without an email or a page hit in the period are in the segment.
     *
     * @param string $field          the filter under test
     * @param string $period         the relative date of the filter
     * @param string $momentInPeriod a moment inside that period
     */
    #[DataProvider('filterAndPeriodProvider')]
    public function testSegmentHasOnlyContactsWithNothingInThePeriod(string $field, string $period, string $momentInPeriod): void
    {
        $this->createContactWithActivity('Only in the period', [$momentInPeriod]);
        $this->createContactWithActivity('In the period and earlier', [$momentInPeriod, '-1 year']);
        $this->createContactWithActivity('Only earlier', ['-1 year']);
        $this->createContactWithActivity('Never', []);

        $segment = $this->createNotEqualSegment($field, $period);
        $this->buildSegment($segment);

        $this->assertSame(['Never', 'Only earlier'], $this->getMemberNames($segment));
    }

    /**
     * Checks that an empty date is in no week. Only a plugin can add a filter for a date that can be empty.
     */
    public function testEmptyDateIsNotInTheWeek(): void
    {
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            LeadEvents::SEGMENT_DICTIONARY_ON_GENERATE,
            static function (SegmentDictionaryGenerationEvent $event): void {
                $event->addTranslation('page_left_date', [
                    'type'          => ForeignValueFilterQueryBuilder::getServiceId(),
                    'foreign_table' => 'page_hits',
                    'field'         => 'date_left',
                ]);
            }
        );
        $this->createContactWithActivity('Earlier and an empty date', ['-1 year', null]);
        $this->createContactWithActivity('In the week and an empty date', ['monday this week +2 days 12:00', null]);
        $this->createContactWithActivity('Only an empty date', [null]);

        $segment = $this->createNotEqualSegment('page_left_date', 'this week');
        $this->buildSegment($segment);

        $this->assertSame(['Earlier and an empty date', 'Only an empty date'], $this->getMemberNames($segment));
    }

    /**
     * Creates a contact with one sent email and one page hit at each moment.
     *
     * @param string             $name    the first name of the contact
     * @param array<string|null> $moments the moments in UTC, or null for one a year ago whose page hit has no date of leaving
     */
    private function createContactWithActivity(string $name, array $moments): void
    {
        $contact = new Lead();
        $contact->setFirstname($name);
        $this->em->persist($contact);

        foreach ($moments as $moment) {
            $date = new \DateTime($moment ?? '-1 year', new \DateTimeZone('UTC'));

            $stat = new Stat();
            $stat->setLead($contact);
            $stat->setEmailAddress('contact@example.com');
            $stat->setDateSent($date);
            $this->em->persist($stat);

            $hit = new Hit();
            $hit->setLead($contact);
            $hit->setDateHit($date);
            $hit->setDateLeft(null === $moment ? null : $date);
            $hit->setCode(200);
            $hit->setTrackingId('tracking-id');
            $this->em->persist($hit);
        }

        $this->em->flush();
    }

    /**
     * Creates a segment that filters a date by "not equal" and a relative date.
     *
     * @param string $field  the filter
     * @param string $period the relative date
     */
    private function createNotEqualSegment(string $field, string $period): LeadList
    {
        $segment = new LeadList();
        $segment->setName('Not equal '.$period);
        $segment->setPublicName('Not equal '.$period);
        $segment->setAlias('not-equal-relative-date');
        $segment->setFilters([
            [
                'glue'       => 'and',
                'field'      => $field,
                'object'     => 'behaviors',
                'type'       => 'datetime',
                'operator'   => '!=',
                'properties' => ['filter' => $period],
            ],
        ]);
        $this->em->persist($segment);
        $this->em->flush();

        return $segment;
    }

    /**
     * Builds a segment. Skips the test if the day has ended since its start, because then the contacts are in another period.
     *
     * @param LeadList $segment the segment
     */
    private function buildSegment(LeadList $segment): void
    {
        $this->testSymfonyCommand('mautic:segments:update', ['-i' => $segment->getId()]);

        if (gmdate('Y-m-d') !== $this->startDay) {
            $this->markTestSkipped('The day ended during the test.');
        }
    }

    /**
     * Returns the first names of the members of a segment in alphabetical order.
     *
     * @param LeadList $segment the segment
     *
     * @return string[]
     */
    private function getMemberNames(LeadList $segment): array
    {
        $names = array_map(
            static fn (ListLead $member): string => (string) $member->getLead()->getFirstname(),
            $this->em->getRepository(ListLead::class)->findBy(['list' => $segment->getId()])
        );
        sort($names);

        return $names;
    }
}
