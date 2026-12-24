<?php

declare(strict_types=1);

namespace Mautic\DynamicContentBundle\Tests\Controller;

use Mautic\CoreBundle\Helper\ClickthroughHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\DynamicContentBundle\Entity\DynamicContent;
use Mautic\DynamicContentBundle\Entity\DynamicContentLeadData;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Helper\ContactTrackingPreferenceHelper;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class DynamicContentApiControllerFunctionalTest extends MauticMysqlTestCase
{
    private const string SLOT = 'slot-b';

    private const string TRACKING_HASH = 'tracking-hash-2';

    // the /dwc endpoint defines the global MAUTIC_NON_TRACKABLE_REQUEST constant
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testDwcGetEndpointForNoSlotNorContact(): void
    {
        $this->client->request(Request::METHOD_GET, '/dwc/slot-a');

        self::assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getContent());
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testDwcGetEndpointForASlotAndContact(): void
    {
        $contact = new Lead();
        $contact->setEmail('johana@doe.email');

        $dwc = new DynamicContent();
        $dwc->setContent('<some>content</some>');
        $dwc->setName('Slot A');
        $dwc->setSlotName('slot-a');

        $dwcContact = new DynamicContentLeadData();
        $dwcContact->setDateAdded(new \DateTime());
        $dwcContact->setDynamicContent($dwc);
        $dwcContact->setLead($contact);
        $dwcContact->setSlot($dwc->getSlotName());

        $stat = new Stat();
        $stat->setLead($contact);
        $stat->setTrackingHash('tracking-hash-1');
        $stat->setEmailAddress($contact->getEmail());
        $stat->setDateSent(new \DateTime());

        $this->em->persist($contact);
        $this->em->persist($stat);
        $this->em->persist($dwc);
        $this->em->persist($dwcContact);
        $this->em->flush();

        $ct = ClickthroughHelper::encodeArrayForUrl(['stat' => 'tracking-hash-1']);

        $this->client->request(Request::METHOD_GET, "/dwc/slot-a?ct={$ct}");

        self::assertResponseIsSuccessful($this->client->getResponse()->getContent());

        $responseArray = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('<some>content</some>', $responseArray['content']);
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testDwcHandsNoIdentifiersToAContactWhoTurnedTrackingOff(): void
    {
        $response = $this->requestSlotAsContact($this->createContactWithTrackingChoice(false));

        $this->assertSame('<some>content</some>', $response['content'], 'the content is still shown');
        $this->assertNull($response['id'], 'the contact ID is not handed back to the script');
        $this->assertNull($response['sid']);
        $this->assertNull($response['device_id'], 'no device ID is handed back to the script');
    }

    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testDwcStillHandsIdentifiersToAContactWhoAllowsTracking(): void
    {
        $contact  = $this->createContactWithTrackingChoice(true);
        $response = $this->requestSlotAsContact($contact);

        $this->assertSame($contact->getId(), $response['id']);
        $this->assertNotEmpty($response['device_id']);
    }

    public function testCreateDwc(): void
    {
        $payload = [
            'name'    => 'API test',
            'content' => 'API test',
        ];

        $this->client->request(Request::METHOD_POST, '/api/dynamiccontents/new', $payload);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $this->client->getResponse()->getContent());
    }

    private function createContactWithTrackingChoice(bool $allowsTracking): Lead
    {
        $contact = new Lead();
        $contact->setEmail('tracking-choice@doe.email');
        $this->em->persist($contact);
        $this->em->flush();

        self::getContainer()->get(ContactTrackingPreferenceHelper::class)->setActivityTracking($contact, $allowsTracking, 'test');

        return $contact;
    }

    /**
     * @return array<string, mixed>
     */
    private function requestSlotAsContact(Lead $contact): array
    {
        $dwc = new DynamicContent();
        $dwc->setContent('<some>content</some>');
        $dwc->setName('Slot A');
        $dwc->setSlotName(self::SLOT);

        $dwcContact = new DynamicContentLeadData();
        $dwcContact->setDateAdded(new \DateTime());
        $dwcContact->setDynamicContent($dwc);
        $dwcContact->setLead($contact);
        $dwcContact->setSlot(self::SLOT);

        $stat = new Stat();
        $stat->setLead($contact);
        $stat->setTrackingHash(self::TRACKING_HASH);
        $stat->setEmailAddress($contact->getEmail());
        $stat->setDateSent(new \DateTime());

        $this->em->persist($stat);
        $this->em->persist($dwc);
        $this->em->persist($dwcContact);
        $this->em->flush();

        // The tracking script calls this endpoint as a visitor, a Mautic user is never given identifiers
        $this->logoutUser();
        $this->client->request(
            Request::METHOD_GET,
            sprintf('/dwc/%s?ct=%s', self::SLOT, ClickthroughHelper::encodeArrayForUrl(['stat' => self::TRACKING_HASH]))
        );
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
