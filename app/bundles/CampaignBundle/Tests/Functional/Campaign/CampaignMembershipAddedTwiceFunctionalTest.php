<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Functional\Campaign;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Lead as CampaignMember;
use Mautic\CampaignBundle\Membership\Action\Adder;
use Mautic\CampaignBundle\Membership\Exception\ContactCannotBeAddedToCampaignException;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\FormBundle\Entity\Form;
use Mautic\LeadBundle\Entity\Lead;
use Symfony\Component\HttpFoundation\Request;

final class CampaignMembershipAddedTwiceFunctionalTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    /**
     * Two requests add the same contact at the same moment: the form submission adds it first,
     * then the other request, whose lookup found no membership, adds it again.
     */
    public function testASecondAddOfAContactAlreadyInTheCampaignKeepsTheMembershipAndTheEntityManager(): void
    {
        $formId   = $this->createCampaignForm();
        $campaign = new Campaign();
        $campaign->setName('Form campaign');
        $campaign->setIsPublished(true);
        $campaign->addForm($this->em->getReference(Form::class, $formId));
        $this->em->persist($campaign);
        $this->em->flush();
        $campaignId = (int) $campaign->getId();

        $this->client->request(
            Request::METHOD_POST,
            '/form/submit?formId='.$formId,
            ['mauticform' => ['formId' => $formId, 'email' => 'twice@example.com']],
            [],
            ['HTTP_REFERER' => 'https://example.com/landing']
        );
        $this->assertLessThan(400, $this->client->getResponse()->getStatusCode());

        $contactId = (int) $this->connection->fetchOne(
            'SELECT id FROM '.$this->em->getClassMetadata(Lead::class)->getTableName().' WHERE email = ?',
            ['twice@example.com']
        );
        $membershipAdded = $this->fetchMemberships($campaignId, $contactId);
        $this->assertCount(1, $membershipAdded, 'The form submission added the contact to the campaign.');
        $this->assertEquals(0, $membershipAdded[0]['manually_removed']);
        $this->assertEquals(1, $membershipAdded[0]['manually_added']);
        $this->assertNull($membershipAdded[0]['date_last_exited']);
        $this->assertEquals(1, $membershipAdded[0]['rotation']);
        $this->assertEqualsWithDelta(
            time(),
            (new \DateTimeImmutable($membershipAdded[0]['date_added'], new \DateTimeZone('UTC')))->getTimestamp(),
            120,
            'The membership date is saved in UTC.'
        );

        $this->connection->executeStatement(
            'UPDATE '.$this->em->getClassMetadata(CampaignMember::class)->getTableName().' SET date_added = ?, rotation = 2, manually_added = 0 WHERE campaign_id = ? AND lead_id = ?',
            [(new \DateTime('-1 day', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'), $campaignId, $contactId]
        );
        $membershipBefore = $this->fetchMemberships($campaignId, $contactId);
        $this->em->clear();

        try {
            self::getContainer()->get(Adder::class)->createNewMembership(
                $this->em->find(Lead::class, $contactId),
                $this->em->find(Campaign::class, $campaignId),
                true
            );
            $this->fail('A contact already in the campaign must not get a second membership.');
        } catch (ContactCannotBeAddedToCampaignException $exception) {
            $this->assertStringContainsString('already', $exception->getMessage());
        }

        $this->assertTrue($this->em->isOpen(), 'The entity manager stays open for the rest of the request.');
        $this->assertSame($membershipBefore, $this->fetchMemberships($campaignId, $contactId), 'The existing membership is left as it was.');
    }

    /**
     * Creates a campaign form with an email field mapped to the contact, through the API, and returns its ID.
     */
    private function createCampaignForm(): int
    {
        $this->client->request(Request::METHOD_POST, '/api/forms/new', [
            'name'       => 'Campaign source form',
            'formType'   => 'campaign',
            'postAction' => 'return',
            'fields'     => [
                ['label' => 'Email', 'alias' => 'email', 'type' => 'email', 'leadField' => 'email'],
                ['label' => 'Submit', 'alias' => 'submit', 'type' => 'button'],
            ],
        ]);
        $this->assertResponseStatusCodeSame(201);

        return (int) json_decode((string) $this->client->getResponse()->getContent(), true)['form']['id'];
    }

    /**
     * Reads the contact's membership rows in the campaign, straight from the table.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchMemberships(int $campaignId, int $contactId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT date_added, manually_removed, manually_added, date_last_exited, rotation FROM '.$this->em->getClassMetadata(CampaignMember::class)->getTableName().' WHERE campaign_id = ? AND lead_id = ?',
            [$campaignId, $contactId]
        );
    }
}
