<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Entity;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Model\LeadModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

final class LeadRepositoryFunctionalTest extends MauticMysqlTestCase
{
    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        $this->lead = $this->createLead();
    }

    public function testPointsAreAdded(): void
    {
        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);

        $this->lead->adjustPoints(100);

        $model->saveEntity($this->lead);

        $this->assertEquals(200, $this->lead->getPoints());

        $changes = $this->lead->getChanges(true);
        $this->assertEquals(200, $changes['points'][1]);
    }

    public function testPointsAreSubtracted(): void
    {
        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);

        $this->lead->adjustPoints(100, Lead::POINTS_SUBTRACT);

        $model->saveEntity($this->lead);

        $this->assertEquals(0, $this->lead->getPoints());

        $changes = $this->lead->getChanges(true);
        $this->assertEquals(0, $changes['points'][1]);
    }

    public function testPointsAreMultiplied(): void
    {
        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);

        $this->lead->adjustPoints(2, Lead::POINTS_MULTIPLY);

        $model->saveEntity($this->lead);

        $this->assertEquals(200, $this->lead->getPoints());

        $changes = $this->lead->getChanges(true);
        $this->assertEquals(200, $changes['points'][1]);
    }

    public function testPointsAreDivided(): void
    {
        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);

        $this->lead->adjustPoints(2, Lead::POINTS_DIVIDE);

        $model->saveEntity($this->lead);

        $this->assertEquals(50, $this->lead->getPoints());

        $changes = $this->lead->getChanges(true);
        $this->assertEquals(50, $changes['points'][1]);
    }

    public function testMixedOperatorPointsAreCalculated(): void
    {
        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);

        $this->lead->adjustPoints(100, Lead::POINTS_SUBTRACT);
        $this->lead->adjustPoints(120, Lead::POINTS_ADD);
        $this->lead->adjustPoints(2, Lead::POINTS_MULTIPLY);
        $this->lead->adjustPoints(4, Lead::POINTS_DIVIDE);

        $model->saveEntity($this->lead);

        $this->assertEquals(60, $this->lead->getPoints());

        $changes = $this->lead->getChanges(true);
        $this->assertEquals(60, $changes['points'][1]);
    }

    public function testMixedModelAndRepositorySavesDoNotDoublePoints(): void
    {
        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);
        $this->lead->adjustPoints(120, Lead::POINTS_ADD);
        $model->saveEntity($this->lead);
        // Changes should be stored with points
        $changes = $this->lead->getChanges(true);
        $this->assertEquals(220, $changes['points'][1]);
        // Points should now not be in changes
        $model->saveEntity($this->lead);
        $changes = $this->lead->getChanges(true);
        $this->assertArrayNotHasKey('points', $changes);
        // Points should remain the same
        $model->saveEntity($this->lead);
        self::getContainer()->get(LeadRepository::class)->saveEntity($this->lead);
        $this->assertEquals(220, $this->lead->getPoints());
    }

    /**
     * @param mixed[] $contactIds
     */
    #[DataProvider('dataForGetContacts')]
    public function testGetContacts(array $contactIds, bool $includeLead, int $expectedCount): void
    {
        if ($includeLead) {
            $contactIds[] = $this->lead->getId();
        }

        /** @var LeadRepository $repo */
        $repo     = $this->em->getRepository(Lead::class);
        $contacts = $repo->getContacts($contactIds);

        $this->assertCount($expectedCount, $contacts);
    }

    /**
     * @return iterable<string, mixed>
     */
    public static function dataForGetContacts(): iterable
    {
        yield 'No ids' => [
            [],
            false,
            0,
        ];

        yield 'Random ids only' => [
            [99999, 0],
            false,
            0,
        ];

        yield 'Random ids with lead' => [
            [99999],
            true,
            1,
        ];
    }

    /**
     * @param string[]|string $emails
     */
    #[DataProvider('dataForTestAjaxGetLeadsByFieldValue')]
    public function testAjaxGetLeadsByFieldValue(string|array $emails, bool $createFlag, int $expectedCount): void
    {
        $this->createLeads($emails, $createFlag);

        $payload = [
            'action' => 'lead:getLeadIdsByFieldValue',
            'field'  => 'email',
            'value'  => $emails,
        ];

        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax', $payload);
        $this->assertResponseIsSuccessful();
        $contentArray = json_decode($this->client->getResponse()->getContent(), true);

        $this->assertCount($expectedCount, $contentArray['items']);
    }

    #[DataProvider('dataForRejectedLeadFields')]
    public function testAjaxGetLeadsByFieldValueRejectsInvalidField(string $field): void
    {
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax', [
            'action' => 'lead:getLeadIdsByFieldValue',
            'field'  => $field,
            'value'  => 'a',
        ]);

        $this->assertResponseIsSuccessful();
        $contentArray = json_decode($this->client->getResponse()->getContent(), true);

        $this->assertSame([], $contentArray['items']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dataForRejectedLeadFields(): iterable
    {
        yield 'SQL injection payload' => ['email OR 1=1-- -'];
        yield 'non-unique field' => ['firstname'];
    }

    /**
     * @return iterable<string, array<int, int|string|bool|string[]>>
     */
    public static function dataForTestAjaxGetLeadsByFieldValue(): iterable
    {
        yield 'Email passed as string with associated contact' => [
            'john@doe.com', // Email
            true,
            1, // Count
        ];

        yield 'Email passed as string without associated contact' => [
            'john@doe.com', // Email
            false,
            0, // Count
        ];

        yield 'Email passed as array with associated contacts' => [
            ['john@doe.com', 'doe@doe.com'], // Email
            true,
            2, // Count
        ];

        yield 'Email passed as array without associated contacts' => [
            ['john@doe.com', 'doe@doe.com'], // Email
            false,
            0, // Count
        ];
    }

    /**
     * @param string[]|string $emails
     */
    private function createLeads(string|array $emails, bool $flag): void
    {
        if (!$flag) {
            return;
        }

        if (!is_array($emails)) {
            $emails = [$emails];
        }

        foreach ($emails as $email) {
            $this->createLead($email);
        }
    }

    /**
     * @param string[] $storedEmails
     * @param string[] $expectedEmails
     */
    #[DataProvider('dataForGetContactsByEmail')]
    public function testGetContactsByEmailTriesTheAddressWithoutSuffixLast(string $email, array $storedEmails, array $expectedEmails): void
    {
        $this->createLeads($storedEmails, true);

        $leadRepository = $this->em->getRepository(Lead::class);
        $this->assertInstanceOf(LeadRepository::class, $leadRepository);

        $this->assertSame($expectedEmails, array_map(static fn (Lead $contact): ?string => $contact->getEmail(), array_values($leadRepository->getContactsByEmail($email))));
    }

    /**
     * @return iterable<string, array{string, string[], string[]}>
     */
    public static function dataForGetContactsByEmail(): iterable
    {
        yield 'a contact has the address with the suffix' => ['john+news@doe.com', ['john+news@doe.com', 'john@doe.com'], ['john+news@doe.com']];
        yield 'two contacts have the address without the suffix' => ['john+news@doe.com', ['john@doe.com', 'john@doe.com', 'doe@doe.com'], ['john@doe.com', 'john@doe.com']];
        yield 'the address has no suffix' => ['john@doe.com', ['john+news@doe.com'], []];
    }

    public function testIfLeadExists(): void
    {
        /** @var LeadRepository $repo */
        $repo = $this->em->getRepository(Lead::class);

        $this->assertFalse($repo->exists('654'));

        $lead = $this->createLead();

        $this->assertTrue($repo->exists((string) $lead->getId()));
    }

    public function testGetFieldValuesReturnEmptyArrayIfLeadDoesNotExist(): void
    {
        $leadRepository = $this->em->getRepository(Lead::class);
        $this->assertInstanceOf(LeadRepository::class, $leadRepository);

        $this->assertSame([], $leadRepository->getFieldValues(999));
    }

    private function createLead(string $email = ''): Lead
    {
        $lead = new Lead();
        $lead->setPoints(100);

        if ($email) {
            $lead->setEmail($email);
        }

        $this->em->persist($lead);
        $this->em->flush();

        return $lead;
    }
}
