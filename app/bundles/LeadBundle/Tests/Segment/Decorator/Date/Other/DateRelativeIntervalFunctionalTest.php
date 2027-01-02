<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Segment\Decorator\Date\Other;

use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\LeadBundle\Tests\Traits\LeadFieldTestTrait;

final class DateRelativeIntervalFunctionalTest extends MauticMysqlTestCase
{
    use LeadFieldTestTrait;

    protected $useCleanupRollback = false;

    private string $originalTimezone;

    private \DateTimeZone $timezone;

    protected function setUp(): void
    {
        $this->timezone                         = $this->getTimezoneWithAnotherDay();
        $this->originalTimezone                 = (new DateTimeHelper())->getLocalDateTime()->getTimezone()->getName();
        $this->configParams['default_timezone'] = $this->timezone->getName();

        parent::setUp();

        DateTimeHelper::setLocalTimezone($this->timezone->getName());
    }

    protected function beforeTearDown(): void
    {
        DateTimeHelper::setLocalTimezone($this->originalTimezone);
    }

    /**
     * Checks that a number of days is counted from the day of the site's time zone, on both kinds of field.
     */
    public function testSegmentUsesLocalDays(): void
    {
        $this->createField(['alias' => 'visit_day', 'type' => 'date']);
        $this->createField(['alias' => 'visit_time', 'type' => 'datetime']);

        $this->createContact('1. End of 4 days ago', '-3 days midnight', '-1 minute');
        $this->createContact('2. Start of 3 days ago', '-3 days midnight');
        $this->createContact('3. Start of today', 'midnight');
        $this->createContact('4. End of today', '+1 day midnight', '-1 minute');
        $this->createContact('5. End of day 3', '+4 days midnight', '-1 minute');
        $this->createContact('6. Start of day 4', '+4 days midnight');

        $threeDays = ['interval' => '3', 'unit' => 'day'];
        $segments  = [
            'date equal to -3 days'       => $this->createSegment('visit_day', 'date', '=', '-3 days'),
            'date in the last 3 days'     => $this->createSegment('visit_day', 'date', 'inLast', $threeDays),
            'date in the next 3 days'     => $this->createSegment('visit_day', 'date', 'inNext', $threeDays),
            'datetime in the last 3 days' => $this->createSegment('visit_time', 'datetime', 'inLast', $threeDays),
            'datetime in the next 3 days' => $this->createSegment('visit_time', 'datetime', 'inNext', $threeDays),
        ];
        $this->em->flush();

        $this->testSymfonyCommand('mautic:segments:update');

        $lastThreeDays = ['2. Start of 3 days ago', '3. Start of today', '4. End of today'];
        $nextThreeDays = ['3. Start of today', '4. End of today', '5. End of day 3'];

        $this->assertSame(
            [
                'date equal to -3 days'       => ['2. Start of 3 days ago'],
                'date in the last 3 days'     => $lastThreeDays,
                'date in the next 3 days'     => $nextThreeDays,
                'datetime in the last 3 days' => $lastThreeDays,
                'datetime in the next 3 days' => $nextThreeDays,
            ],
            array_map($this->getMemberNames(...), $segments)
        );
    }

    /**
     * Returns a time zone where the date is not the date in UTC now, and where the next midnight is at least one hour away.
     */
    private function getTimezoneWithAnotherDay(): \DateTimeZone
    {
        return new \DateTimeZone((int) gmdate('G') < 10 ? 'Pacific/Pago_Pago' : 'Pacific/Kiritimati');
    }

    /**
     * Creates a contact with the same moment in the date field and in the date and time field.
     *
     * @param string $name     the first name of the contact
     * @param string $midnight a local midnight
     * @param string $shift    the time between that midnight and the moment
     */
    private function createContact(string $name, string $midnight, string $shift = '+0 minutes'): void
    {
        $moment = (new \DateTimeImmutable($midnight, $this->timezone))->modify($shift);

        $contact = new Lead();
        $contact->setFirstname($name);
        $contact->addUpdatedField('visit_day', $moment->format('Y-m-d'));
        $contact->addUpdatedField('visit_time', $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        $this->em->getRepository(Lead::class)->saveEntity($contact);
    }

    /**
     * Creates a segment with one filter on a contact field.
     *
     * @param string                                       $field       the alias of the field
     * @param string                                       $fieldType   the type of the field
     * @param string                                       $operator    the operator of the filter
     * @param string|array{interval: string, unit: string} $filterValue the value of the filter
     */
    private function createSegment(string $field, string $fieldType, string $operator, string|array $filterValue): LeadList
    {
        $name = $field.' '.$operator;

        $segment = new LeadList();
        $segment->setName($name);
        $segment->setPublicName($name);
        $segment->setAlias(md5($name));
        $segment->setFilters([
            [
                'glue'       => 'and',
                'field'      => $field,
                'object'     => 'lead',
                'type'       => $fieldType,
                'operator'   => $operator,
                'properties' => ['filter' => $filterValue],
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
