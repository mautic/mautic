<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Segment\Decorator\Date;

use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use PHPUnit\Framework\Attributes\DataProvider;

final class RelativeDateTimezoneFunctionalTest extends MauticMysqlTestCase
{
    private string $originalTimezone;

    protected function setUp(): void
    {
        $timezone                               = (string) $this->providedData()[0];
        $this->originalTimezone                 = (new DateTimeHelper())->getLocalDateTime()->getTimezone()->getName();
        $this->configParams['default_timezone'] = $timezone;

        parent::setUp();

        DateTimeHelper::setLocalTimezone($timezone);
    }

    protected function beforeTearDown(): void
    {
        DateTimeHelper::setLocalTimezone($this->originalTimezone);
    }

    /**
     * Gives relative dates with the start and the length of their period, in two time zones.
     *
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function relativeDateProvider(): iterable
    {
        foreach (['Europe/Madrid', 'America/New_York'] as $timezone) {
            yield 'today in '.$timezone      => [$timezone, 'today', 'midnight today', '+1 day'];
            yield '-4 days in '.$timezone    => [$timezone, '-4 days', 'midnight -4 days', '+1 day'];
            yield 'last week in '.$timezone  => [$timezone, 'last week', 'midnight monday last week', '+1 week'];
            yield 'this month in '.$timezone => [$timezone, 'this month', 'midnight first day of this month', '+1 month'];
            yield 'this year in '.$timezone  => [$timezone, 'this year', 'midnight first day of January this year', '+1 year'];
        }
    }

    /**
     * Checks that a period starts and ends at the midnight of the site's time zone.
     *
     * @param string $timezone     the time zone of the site
     * @param string $relativeDate the value of the filters
     * @param string $periodStart  the start of the period
     * @param string $length       the length of the period
     */
    #[DataProvider('relativeDateProvider')]
    public function testSegmentUsesLocalMidnight(string $timezone, string $relativeDate, string $periodStart, string $length): void
    {
        $localStart = new \DateTimeImmutable($periodStart, new \DateTimeZone($timezone));
        $localEnd   = $localStart->modify($length);

        $this->createContact('Before', $localStart->modify('-1 minute'));
        $this->createContact('First minute', $localStart);
        $this->createContact('Last minute', $localEnd->modify('-1 minute'));
        $this->createContact('After', $localEnd);

        $identifiedSegment    = $this->createSegment('date_identified', 'lead', '=', $relativeDate);
        $notIdentifiedSegment = $this->createSegment('date_identified', 'lead', '!=', $relativeDate);
        $emailNotSentSegment  = $this->createSegment('lead_email_sent_date', 'behaviors', '!=', $relativeDate);
        $this->em->flush();

        $this->testSymfonyCommand('mautic:segments:update');

        if ((new \DateTimeImmutable($periodStart, $localStart->getTimezone()))->getTimestamp() !== $localStart->getTimestamp()) {
            $this->markTestSkipped('The period ended during the test.');
        }

        $this->assertSame(['First minute', 'Last minute'], $this->getMemberNames($identifiedSegment));
        $this->assertSame(['After', 'Before'], $this->getMemberNames($notIdentifiedSegment));
        $this->assertSame(['After', 'Before'], $this->getMemberNames($emailNotSentSegment));
    }

    /**
     * Creates a contact that was identified and got an email at one moment.
     *
     * @param string             $name   the first name of the contact
     * @param \DateTimeImmutable $moment the moment
     */
    private function createContact(string $name, \DateTimeImmutable $moment): void
    {
        $utcDate = \DateTime::createFromImmutable($moment->setTimezone(new \DateTimeZone('UTC')));

        $contact = new Lead();
        $contact->setFirstname($name);
        $contact->setDateIdentified($utcDate);
        $this->em->persist($contact);

        $stat = new Stat();
        $stat->setLead($contact);
        $stat->setEmailAddress('contact@example.com');
        $stat->setDateSent($utcDate);
        $this->em->persist($stat);
    }

    /**
     * Creates a segment with one filter on a date and time field.
     *
     * @param string $field        the field of the filter
     * @param string $object       the object of the field
     * @param string $operator     the operator of the filter
     * @param string $relativeDate the value of the filter
     */
    private function createSegment(string $field, string $object, string $operator, string $relativeDate): LeadList
    {
        $name = $field.' '.$operator.' '.$relativeDate;

        $segment = new LeadList();
        $segment->setName($name);
        $segment->setPublicName($name);
        $segment->setAlias(md5($name));
        $segment->setFilters([
            [
                'glue'       => 'and',
                'field'      => $field,
                'object'     => $object,
                'type'       => 'datetime',
                'operator'   => $operator,
                'properties' => ['filter' => $relativeDate],
            ],
        ]);
        $this->em->persist($segment);

        return $segment;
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
