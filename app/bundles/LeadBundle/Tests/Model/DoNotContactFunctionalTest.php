<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Model;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\LeadModel;

final class DoNotContactFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    private DoNotContact $doNotContactModel;

    private LeadModel $leadModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->doNotContactModel = self::getContainer()->get(DoNotContact::class);
        $this->leadModel         = self::getContainer()->get(LeadModel::class);
    }

    /**
     * An import blocks an existing contact and then saves it. That adds one entry, so removing it makes the contact contactable.
     */
    public function testImportAddsOneEntryToAnExistingContact(): void
    {
        $lead = $this->createStoredLead();
        $this->leadModel->import(['email' => 'email', 'blocked' => 'doNotEmail'], ['email' => 'blocked@example.com', 'blocked' => '1']);
        $this->assertSame([DNC::MANUAL], $this->fetchReasons($lead));

        $this->em->clear();
        $this->assertTrue($this->doNotContactModel->removeDncForContact($lead->getId(), 'email'));
        $this->assertSame([], $this->fetchReasons($lead));
    }

    /**
     * A second bounce of the same contact in one process adds no entry.
     */
    public function testSecondBounceAddsNoEntry(): void
    {
        $lead = $this->createStoredLead();
        $this->doNotContactModel->addDncForContact($lead->getId(), 'email', DNC::BOUNCED);
        $this->doNotContactModel->addDncForContact($lead->getId(), 'email', DNC::BOUNCED);

        $this->assertSame([DNC::BOUNCED], $this->fetchReasons($lead));
    }

    /**
     * An entry whose reason changed is not added again by the next save of the contact, and the contact still shows it.
     */
    public function testSaveAfterAChangedReasonAddsNoEntry(): void
    {
        $lead = $this->createStoredLead();
        $this->doNotContactModel->addDncForContact($lead->getId(), 'email', DNC::BOUNCED);
        $this->doNotContactModel->addDncForContact($lead->getId(), 'email', DNC::UNSUBSCRIBED);

        $savedLead = $this->leadModel->getEntity($lead->getId());
        $this->assertInstanceOf(Lead::class, $savedLead);
        $savedLead->adjustPoints(1);
        $this->leadModel->saveEntity($savedLead);

        $this->assertSame([DNC::UNSUBSCRIBED], $this->fetchReasons($lead));
        $this->assertCount(1, $savedLead->getDoNotContact());
    }

    /**
     * Creates a contact that is stored but not in memory any more.
     */
    private function createStoredLead(): Lead
    {
        $lead = $this->createLead('Blocked', '', 'blocked@example.com');
        $this->em->flush();
        $this->em->clear();

        return $lead;
    }

    /**
     * Returns the reason of each stored entry of the contact.
     *
     * @return int[]
     */
    private function fetchReasons(Lead $lead): array
    {
        $table = $this->em->getClassMetadata(DNC::class)->getTableName();

        return array_map(intval(...), $this->connection->fetchFirstColumn("SELECT reason FROM {$table} WHERE lead_id = ?", [$lead->getId()]));
    }
}
