<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Controller\Api;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Entity\Download;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\Lead as CampaignLead;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Test\Session\FixedMockFileSessionStorage;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\CoreBundle\Tests\Functional\UserEntityTrait;
use Mautic\DynamicContentBundle\Entity\Stat as StatDC;
use Mautic\EmailBundle\Entity\Stat as StatEmail;
use Mautic\LeadBundle\Deduplicate\ContactMerger;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadNote;
use Mautic\LeadBundle\Entity\StagesChangeLogRepository;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\StageBundle\Entity\Stage;
use Mautic\UserBundle\Entity\Permission;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

final class LeadApiControllerFunctionalTest extends MauticMysqlTestCase
{
    use ApiTestUserTrait;
    use CreateTestEntitiesTrait;
    use UserEntityTrait;

    protected function setUp(): void
    {
        // Disable API just for specific test.
        $this->configParams['api_enabled'] = 'testDisabledApi' !== $this->name();

        self::getContainer()->set(
            'session',
            new Session(
                new class() extends FixedMockFileSessionStorage {
                    public function start(): bool
                    {
                        throw new \RuntimeException('Session cannot be started during API call. It must be stateless.');
                    }
                }
            )
        );

        parent::setUp();
    }

    public function testDisabledApi(): void
    {
        $this->client->request(Request::METHOD_POST, '/api/contacts/new', ['email' => 'apiemail1@email.com']);
        $clientResponse = $this->client->getResponse();
        $this->assertEquals(Response::HTTP_FORBIDDEN, $clientResponse->getStatusCode(), $clientResponse->getContent());
        $this->assertEquals(
            '{"errors":[{"message":"API disabled. You need to enable the API in the API settings of Mautic\u0027s Configuration.","code":403,"type":"api_disabled"}]}',
            $clientResponse->getContent()
        );
    }

    public function testActivityApi(): void
    {
        $this->client->request(Request::METHOD_GET, '/api/contacts/activity');
        self::assertResponseIsSuccessful();
        $this->assertArrayHasKey('events', json_decode($this->client->getResponse()->getContent(), true));
        $this->assertArrayHasKey('filters', json_decode($this->client->getResponse()->getContent(), true));
        $this->assertArrayHasKey('order', json_decode($this->client->getResponse()->getContent(), true));
        $this->assertArrayHasKey('types', json_decode($this->client->getResponse()->getContent(), true));
        $this->assertArrayHasKey('total', json_decode($this->client->getResponse()->getContent(), true));
        $this->assertArrayHasKey('page', json_decode($this->client->getResponse()->getContent(), true));
        $this->assertArrayHasKey('limit', json_decode($this->client->getResponse()->getContent(), true));
        $this->assertArrayHasKey('maxPages', json_decode($this->client->getResponse()->getContent(), true));
    }

    public function testSingleEndpointCanHandleMergedContactsPost(): void
    {
        $this->doTestSingleEndpointCanHandleMergedContacts(
            'POST',
            'batchemail202-updated@email.com',
            Response::HTTP_CREATED,
            function (Response $clientResponse, int $contactId1, int $contactId2): void {
                $responseArray = json_decode($clientResponse->getContent(), true);

                // POST should not update by ID but always create new contact.
                // It would merge with existing contact by email if those would be the same.
                $this->assertNotEquals($contactId1, $responseArray['contact']['id'], $clientResponse->getContent());
                $this->assertNotEquals($contactId2, $responseArray['contact']['id'], $clientResponse->getContent());
                $this->assertEquals(null, $responseArray['contact']['fields']['all']['firstname'], $clientResponse->getContent());
                $this->assertEquals('batchemail202-updated@email.com', $responseArray['contact']['fields']['all']['email'], $clientResponse->getContent());
                $this->assertEquals('Prčice', $responseArray['contact']['fields']['all']['city'], $clientResponse->getContent());
            }
        );
    }

    public function testSingleEndpointCanHandleMergedContactsPostSameEmail(): void
    {
        $this->doTestSingleEndpointCanHandleMergedContacts(
            'POST',
            'batchemail202@email.com',
            Response::HTTP_OK,
            function (Response $clientResponse, int $contactId1): void {
                $responseArray = json_decode($clientResponse->getContent(), true);

                // POST should not update by ID but always create new contact.
                // But in this case it will merge by email which is unique identifier.
                $this->assertEquals($contactId1, $responseArray['contact']['id'], $clientResponse->getContent());
                $this->assertEquals('BatchUpdate2', $responseArray['contact']['fields']['all']['firstname'], $clientResponse->getContent());
                $this->assertEquals('batchemail202@email.com', $responseArray['contact']['fields']['all']['email'], $clientResponse->getContent());
                $this->assertEquals('Prčice', $responseArray['contact']['fields']['all']['city'], $clientResponse->getContent());
            }
        );
    }

    public function testSingleEndpointCanHandleMergedContactsPut(): void
    {
        $this->doTestSingleEndpointCanHandleMergedContacts(
            'PUT',
            'batchemail202-updated@email.com',
            Response::HTTP_OK,
            function (Response $clientResponse, int $contactId1): void {
                $responseArray = json_decode($clientResponse->getContent(), true);

                // PUT should update by ID and overwrite the original contact values.
                $this->assertEquals($contactId1, $responseArray['contact']['id'], $clientResponse->getContent());
                $this->assertEquals(null, $responseArray['contact']['fields']['all']['firstname'], $clientResponse->getContent());
                $this->assertEquals('batchemail202-updated@email.com', $responseArray['contact']['fields']['all']['email'], $clientResponse->getContent());
                $this->assertEquals('Prčice', $responseArray['contact']['fields']['all']['city'], $clientResponse->getContent());
            }
        );
    }

    public function testSingleEndpointCanHandleMergedContactsPatch(): void
    {
        $this->doTestSingleEndpointCanHandleMergedContacts(
            'PATCH',
            'batchemail202-updated@email.com',
            Response::HTTP_OK,
            function (Response $clientResponse, int $contactId1): void {
                $responseArray = json_decode($clientResponse->getContent(), true);

                // PATCH should update by ID and leave the original contact values.
                $this->assertEquals($contactId1, $responseArray['contact']['id'], $clientResponse->getContent());
                $this->assertEquals('BatchUpdate2', $responseArray['contact']['fields']['all']['firstname'], $clientResponse->getContent());
                $this->assertEquals('batchemail202-updated@email.com', $responseArray['contact']['fields']['all']['email'], $clientResponse->getContent());
                $this->assertEquals('Prčice', $responseArray['contact']['fields']['all']['city'], $clientResponse->getContent());
            }
        );
    }

    public function testUnrelatedPatchDoesNotCreateStageChangeAfterMerge(): void
    {
        $stage = new Stage();
        $stage->setName('Inherited stage');

        $winner = new Lead();
        $winner->setEmail('stage-merge-winner@example.com');

        $loser = new Lead();
        $loser->setEmail('stage-merge-loser@example.com');

        /** @var LeadModel $leadModel */
        $leadModel = self::getContainer()->get(LeadModel::class);
        $leadModel->addToStage($loser, $stage, 'Test setup');

        $this->em->persist($stage);
        $this->em->persist($winner);
        $this->em->persist($loser);
        $this->em->flush();

        $winnerId = $winner->getId();
        $stageId  = (int) $stage->getId();

        /** @var ContactMerger $contactMerger */
        $contactMerger = self::getContainer()->get(ContactMerger::class);
        $contactMerger->merge($winner, $loser);

        /** @var StagesChangeLogRepository $stagesChangeLogRepository */
        $stagesChangeLogRepository = self::getContainer()->get(StagesChangeLogRepository::class);
        $countStageChanges         = fn (): int => (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'lead_stages_change_log WHERE lead_id = ?',
            [$winnerId]
        );

        $this->assertSame($stageId, $stagesChangeLogRepository->getCurrentLeadStage($winnerId));
        $this->assertSame(1, $countStageChanges());

        $this->client->request(
            Request::METHOD_PATCH,
            "/api/contacts/{$winnerId}/edit",
            ['firstname' => 'Updated firstname']
        );

        $this->assertResponseIsSuccessful();
        $response = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('Updated firstname', $response['contact']['fields']['all']['firstname']);
        $this->assertSame($stageId, $stagesChangeLogRepository->getCurrentLeadStage($winnerId));
        $this->assertSame(1, $countStageChanges());
    }

    private function doTestSingleEndpointCanHandleMergedContacts(string $method, string $email, int $expectedStatusCode, callable $assertResponse): void
    {
        $contact1 = new Lead();
        $contact1->setEmail('batchemail201@email.com');
        $contact1->setFirstname('BatchUpdate1');

        $contact2 = new Lead();
        $contact2->setEmail('batchemail202@email.com');
        $contact2->setFirstname('BatchUpdate2');

        $this->em->persist($contact1);
        $this->em->persist($contact2);
        $this->em->flush();

        $contactMerger = $this->getService(ContactMerger::class);

        $contactMerger->merge($contact1, $contact2);

        // Update the contact 202 that was merged into 201.
        $payload = [
            'id'    => $contact2->deletedId,
            'email' => $email,
            'city'  => 'Prčice',
        ];

        $route = 'POST' === $method ? '/api/contacts/new' : "/api/contacts/{$contact2->deletedId}/edit";

        $this->client->request($method, $route, $payload);

        $this->assertResponseStatusCodeSame($expectedStatusCode);
        $assertResponse($this->client->getResponse(), $contact1->getId(), $contact2->deletedId);
    }

    public function testBatchPutEndpointCanHandleMergedContacts(): void
    {
        // Create contacts.
        $payload = [
            [
                'email'     => 'batchemail101@email.com',
                'firstname' => 'BatchUpdate1',
                'lastname'  => '101',
            ],
            [
                'email'     => 'batchemail102@email.com',
                'firstname' => 'BatchUpdate2',
                'lastname'  => '102',
            ],
            [
                'email'     => 'batchemail103@email.com',
                'firstname' => 'BatchUpdate3',
                'lastname'  => '103',
            ],
            [
                'email'     => 'batchemail104@email.com',
                'firstname' => 'BatchUpdate4',
                'lastname'  => '104',
            ],
        ];

        $this->client->request(Request::METHOD_POST, '/api/contacts/batch/new', $payload);
        $clientResponse = $this->client->getResponse();

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $response = json_decode($clientResponse->getContent(), true);

        $this->assertEquals(Response::HTTP_CREATED, $response['statusCodes'][0]);
        $contactId1Created = $response['contacts'][0]['id'];
        $this->assertEquals(Response::HTTP_CREATED, $response['statusCodes'][1]);
        $contactId2Created = $response['contacts'][1]['id'];
        $this->assertEquals(Response::HTTP_CREATED, $response['statusCodes'][2]);
        $contactId3Created = $response['contacts'][2]['id'];
        $this->assertEquals(Response::HTTP_CREATED, $response['statusCodes'][3]);
        $contactId4Created = $response['contacts'][3]['id'];

        $contactMerger = $this->getService(ContactMerger::class);

        // Merge contact 102 into 101.
        $contactMerger->merge(
            $this->em->find(Lead::class, $contactId1Created),
            $this->em->find(Lead::class, $contactId2Created)
        );

        // Merge contact 104 into 103.
        $contactMerger->merge(
            $this->em->find(Lead::class, $contactId3Created),
            $this->em->find(Lead::class, $contactId4Created)
        );

        // Update both contacts created above without knowing they were merged afterwards.
        $payload = [
            // This will update contact 101.
            [
                'id'    => $contactId1Created,
                'email' => 'batchemail101-updated@email.com',
                'city'  => 'Prčice',
            ],
            // This will update contact 103 because contact 104 was merged into 103.
            [
                'id'    => $contactId4Created,
                'email' => 'batchemail104-updated@email.com',
                'city'  => 'Brno',
            ],
            // But it will be overwritten by this contact update that was merged into 101.
            [
                'id'    => $contactId2Created,
                'email' => 'batchemail102-updated@email.com',
                'city'  => 'Pičín',
            ],
        ];

        $this->client->request(Request::METHOD_PUT, '/api/contacts/batch/edit', $payload);
        $clientResponse = $this->client->getResponse();

        $this->assertResponseIsSuccessful();

        $response = json_decode($clientResponse->getContent(), true);

        $this->assertCount(3, $response['contacts']);
        $this->assertEquals(Response::HTTP_OK, $response['statusCodes'][0]);
        $this->assertEquals($contactId1Created, $response['contacts'][0]['id']);
        $this->assertEquals(Response::HTTP_OK, $response['statusCodes'][1]);
        $this->assertEquals($contactId3Created, $response['contacts'][1]['id']);
        $this->assertEquals(Response::HTTP_OK, $response['statusCodes'][2]);
        $this->assertEquals($contactId1Created, $response['contacts'][2]['id']);

        $this->assertEquals('batchemail102-updated@email.com', $response['contacts'][0]['fields']['all']['email']);
    }

    public function testBatchNewEndpointDoesNotCreateDuplicates(): void
    {
        $companyA = $this->createCompany('CompanyA corp', 'contact@companya.corp');
        $companyB = $this->createCompany('CompanyB corp', 'contact@companya.corp');
        $this->em->flush();
        $payload  = [
            [
                'email'            => 'batchemail1@email.com',
                'firstname'        => 'BatchUpdate',
                'points'           => 4,
                'tags'             => ['batchtest', 'testbatch'],
                'city'             => 'Houston',
                'state'            => 'Texas',
                'country'          => 'United States',
                'preferred_locale' => 'es_SV',
                'timezone'         => 'America/Chicago',
                'owner'            => 1,
                'company'          => $companyA->getId(),
            ],
            [
                'email'            => 'batchemail2@email.com',
                'firstname'        => 'BatchUpdate2',
                'tags'             => ['batchtest', 'testbatch', 'batchremovetest'],
                'city'             => 'Boston',
                'state'            => 'Massachusetts',
                'country'          => 'United States',
                'preferred_locale' => 'en_GB',
                'timezone'         => 'America/New_York',
            ],
            [
                'email'     => 'batchemail3@email.com',
                'firstname' => 'BatchUpdate3',
            ],
        ];

        $this->client->request(Request::METHOD_POST, '/api/contacts/batch/new', $payload);
        $clientResponse = $this->client->getResponse();

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $clientResponse->getContent());

        $response = json_decode($clientResponse->getContent(), true);

        // Assert status codes
        $this->assertEquals(Response::HTTP_CREATED, $response['statusCodes'][0]);
        $contactId1 = $response['contacts'][0]['id'];
        $this->assertEquals(Response::HTTP_CREATED, $response['statusCodes'][1]);
        $contactId2 = $response['contacts'][1]['id'];
        $this->assertEquals(Response::HTTP_CREATED, $response['statusCodes'][2]);
        $contactId3 = $response['contacts'][2]['id'];

        // Assert email
        $this->assertEquals($payload[0]['email'], $response['contacts'][0]['fields']['all']['email']);
        $this->assertEquals($payload[1]['email'], $response['contacts'][1]['fields']['all']['email']);
        $this->assertEquals($payload[2]['email'], $response['contacts'][2]['fields']['all']['email']);

        // Assert firstname
        $this->assertEquals($payload[0]['firstname'], $response['contacts'][0]['fields']['all']['firstname']);
        $this->assertEquals($payload[1]['firstname'], $response['contacts'][1]['fields']['all']['firstname']);
        $this->assertEquals($payload[2]['firstname'], $response['contacts'][2]['fields']['all']['firstname']);

        // Assert points while also testing empty precision as points is treated as a custom field
        $this->assertSame(4, $response['contacts'][0]['points']);
        $this->assertSame(4, $response['contacts'][0]['fields']['all']['points']);
        $this->assertSame(0, $response['contacts'][1]['points']);
        $this->assertSame(0, $response['contacts'][2]['points']);
        $this->assertSame(0, $response['contacts'][2]['fields']['all']['points']);

        // Assert tags
        $this->assertCount(2, $response['contacts'][0]['tags']);
        $this->assertCount(3, $response['contacts'][1]['tags']);
        $this->assertCount(0, $response['contacts'][2]['tags']);

        // Assert city
        $this->assertEquals($payload[0]['city'], $response['contacts'][0]['fields']['all']['city']);
        $this->assertEquals($payload[1]['city'], $response['contacts'][1]['fields']['all']['city']);
        $this->assertEquals('', $response['contacts'][2]['fields']['all']['city']);

        // Assert state
        $this->assertEquals($payload[0]['state'], $response['contacts'][0]['fields']['all']['state']);
        $this->assertEquals($payload[1]['state'], $response['contacts'][1]['fields']['all']['state']);
        $this->assertEquals('', $response['contacts'][2]['fields']['all']['state']);

        // Assert country
        $this->assertEquals($payload[0]['country'], $response['contacts'][0]['fields']['all']['country']);
        $this->assertEquals($payload[1]['country'], $response['contacts'][1]['fields']['all']['country']);
        $this->assertEquals('', $response['contacts'][2]['fields']['all']['country']);

        // Assert preferred_locale
        $this->assertEquals($payload[0]['preferred_locale'], $response['contacts'][0]['fields']['all']['preferred_locale']);
        $this->assertEquals($payload[1]['preferred_locale'], $response['contacts'][1]['fields']['all']['preferred_locale']);
        $this->assertEquals('', $response['contacts'][2]['fields']['all']['preferred_locale']);

        // Assert timezone
        $this->assertEquals($payload[0]['timezone'], $response['contacts'][0]['fields']['all']['timezone']);
        $this->assertEquals($payload[1]['timezone'], $response['contacts'][1]['fields']['all']['timezone']);
        $this->assertEquals('', $response['contacts'][2]['fields']['all']['timezone']);

        // Assert owner
        $this->assertEquals($payload[0]['owner'], $response['contacts'][0]['owner']['id']);
        $this->assertEquals(null, $response['contacts'][1]['owner']);
        $this->assertEquals(null, $response['contacts'][2]['owner']);

        // Assert company
        $this->assertEquals($companyA->getId(), (int) $response['contacts'][0]['fields']['all']['company']);
        $this->assertEquals(null, $response['contacts'][1]['fields']['all']['company']);
        $this->assertEquals(null, $response['contacts'][2]['fields']['all']['company']);

        // Assert date modified
        $this->assertNotEmpty($response['contacts'][0]['dateModified']);
        $this->assertNotEmpty($response['contacts'][1]['dateModified']);
        $this->assertNotEmpty($response['contacts'][2]['dateModified']);

        // Assert date added
        $this->assertNotEmpty($response['contacts'][0]['dateAdded']);
        $this->assertNotEmpty($response['contacts'][1]['dateAdded']);
        $this->assertNotEmpty($response['contacts'][2]['dateAdded']);

        // Emulate an unsanitized email to ensure that doesn't cause duplicates
        $payload[0]['email'] = 'batchemail1@email.com,';

        // Set first name as null - Mautic should keep the value
        $payload[0]['firstname'] = null;

        // Remove tags from contact 1 to see if they will stick in the database
        unset($payload[0]['tags']);

        // Update others
        $payload[0]['city']             = 'Sunnyvale';
        $payload[0]['state']            = 'California';
        $payload[0]['timezone']         = 'America/Los_Angeles';
        $payload[0]['preferred_locale'] = 'en_US';
        $payload[0]['company']          = $companyB->getId();

        // Update owner
        $payload[0]['owner'] = null;
        $payload[1]['owner'] = 1;

        // Set some tags to contact 2 to see if tags update
        $payload[1]['tags'] = ['testbatch1', 'testbatch2', '-batchremovetest'];

        // Set some points to contact 2 to see if they update
        $payload[1]['points'] = 3;

        // Update the 3 contacts
        $this->client->request(Request::METHOD_POST, '/api/contacts/batch/new', $payload);
        $clientResponse = $this->client->getResponse();

        self::assertResponseStatusCodeSame(Response::HTTP_CREATED, $clientResponse->getContent());

        $response = json_decode($clientResponse->getContent(), true);

        $this->assertEquals(Response::HTTP_OK, $response['statusCodes'][0]);
        $this->assertEquals($contactId1, $response['contacts'][0]['id']);
        $this->assertEquals(Response::HTTP_OK, $response['statusCodes'][1]);
        $this->assertEquals($contactId2, $response['contacts'][1]['id']);
        $this->assertEquals(Response::HTTP_OK, $response['statusCodes'][2]);
        $this->assertEquals($contactId3, $response['contacts'][2]['id']);

        // Assert email
        $this->assertEquals('batchemail1@email.com', $response['contacts'][0]['fields']['all']['email']);
        $this->assertEquals($payload[1]['email'], $response['contacts'][1]['fields']['all']['email']);
        $this->assertEquals($payload[2]['email'], $response['contacts'][2]['fields']['all']['email']);

        // Assert firstname
        $this->assertEquals('BatchUpdate', $response['contacts'][0]['fields']['all']['firstname']);
        $this->assertEquals($payload[1]['firstname'], $response['contacts'][1]['fields']['all']['firstname']);
        $this->assertEquals($payload[2]['firstname'], $response['contacts'][2]['fields']['all']['firstname']);

        // Assert points
        $this->assertSame(4, $response['contacts'][0]['points']);
        $this->assertSame(4, $response['contacts'][0]['fields']['all']['points']);
        $this->assertSame(3, $response['contacts'][1]['points']);
        $this->assertSame(3, $response['contacts'][1]['fields']['all']['points']);
        $this->assertSame(0, $response['contacts'][2]['points']);
        $this->assertSame(0, $response['contacts'][2]['fields']['all']['points']);

        // Assert tags
        $this->assertCount(2, $response['contacts'][0]['tags']);
        $this->assertCount(4, $response['contacts'][1]['tags']);
        $this->assertCount(0, $response['contacts'][2]['tags']);

        // Assert city
        $this->assertEquals($payload[0]['city'], $response['contacts'][0]['fields']['all']['city']);
        $this->assertEquals($payload[1]['city'], $response['contacts'][1]['fields']['all']['city']);
        $this->assertEquals('', $response['contacts'][2]['fields']['all']['city']);

        // Assert state
        $this->assertEquals($payload[0]['state'], $response['contacts'][0]['fields']['all']['state']);
        $this->assertEquals($payload[1]['state'], $response['contacts'][1]['fields']['all']['state']);
        $this->assertEquals('', $response['contacts'][2]['fields']['all']['state']);

        // Assert country
        $this->assertEquals($payload[0]['country'], $response['contacts'][0]['fields']['all']['country']);
        $this->assertEquals($payload[1]['country'], $response['contacts'][1]['fields']['all']['country']);
        $this->assertEquals('', $response['contacts'][2]['fields']['all']['country']);

        // Assert preferred_locale
        $this->assertEquals($payload[0]['preferred_locale'], $response['contacts'][0]['fields']['all']['preferred_locale']);
        $this->assertEquals($payload[1]['preferred_locale'], $response['contacts'][1]['fields']['all']['preferred_locale']);
        $this->assertEquals('', $response['contacts'][2]['fields']['all']['preferred_locale']);

        // Assert timezone
        $this->assertEquals($payload[0]['timezone'], $response['contacts'][0]['fields']['all']['timezone']);
        $this->assertEquals($payload[1]['timezone'], $response['contacts'][1]['fields']['all']['timezone']);
        $this->assertEquals('', $response['contacts'][2]['fields']['all']['timezone']);

        // Assert owner
        $this->assertEquals(null, $response['contacts'][0]['owner']);
        $this->assertEquals($payload[1]['owner'], $response['contacts'][1]['owner']['id']);
        $this->assertEquals(null, $response['contacts'][2]['owner']);

        // Assert company
        $this->assertEquals($companyB->getId(), (int) $response['contacts'][0]['fields']['all']['company']);
        $this->assertEquals(null, $response['contacts'][1]['fields']['all']['company']);
        $this->assertEquals(null, $response['contacts'][2]['fields']['all']['company']);
    }

    /**
     * If there are some entities to return then the response returns a hash table (JSON object),
     * So for response with no entities we must also return a JSON object because some languages
     * decode it differently then emtpty array.
     */
    public function testEmptyResponseReturnsJsonObject(): void
    {
        $this->client->request(Request::METHOD_GET, '/api/contacts?where[0][val]=unicorn&where[0][col]=email&where[0][expr]=eq');
        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        $this->assertEquals('{"total":"0","contacts":{}}', $clientResponse->getContent());
    }

    public function testGetEntitiesReturnsContactsForViewOwnUserBasedOnPermissionUser(): void
    {
        /** @var User $adminUser */
        $adminUser = $this->getService(UserRepository::class)->findOneBy(['username' => 'admin']);

        $role = new Role();
        $role->setName('View own contacts');
        $role->setIsAdmin(false);
        $this->em->persist($role);

        $permission = new Permission();
        $permission->setBundle('lead');
        $permission->setName('leads');
        $permission->setRole($role);
        $permission->setBitwise(2);
        $this->em->persist($permission);

        $user = $this->createApiUser(
            $role,
            'api-owner',
            'api-owner@test.com',
            'API',
            'Owner'
        );

        $otherOwner = $this->createApiUser(
            $role,
            'api-other-owner',
            'api-other-owner@test.com',
            'Other',
            'Owner'
        );

        $this->em->flush();

        $ownedLead = new Lead();
        $ownedLead->setEmail('api-view-own-scope-owned@test.com');
        $ownedLead->setFirstname('Owned');
        $ownedLead->setOwner($user);
        $ownedLead->setCreatedBy($adminUser);
        $this->em->persist($ownedLead);

        $createdByLead = new Lead();
        $createdByLead->setEmail('api-view-own-scope-created@test.com');
        $createdByLead->setFirstname('Created');
        $createdByLead->setCreatedBy($user);
        $this->em->persist($createdByLead);

        $ownedByOtherLead = new Lead();
        $ownedByOtherLead->setEmail('api-view-own-scope-owned-by-other@test.com');
        $ownedByOtherLead->setFirstname('Owned by other');
        $ownedByOtherLead->setOwner($otherOwner);
        $ownedByOtherLead->setCreatedBy($user);
        $this->em->persist($ownedByOtherLead);

        $unrelatedLead = new Lead();
        $unrelatedLead->setEmail('api-view-own-scope-unrelated@test.com');
        $unrelatedLead->setFirstname('Unrelated');
        $unrelatedLead->setCreatedBy($adminUser);
        $this->em->persist($unrelatedLead);

        $this->em->flush();
        $this->em->clear();

        /** @var User $apiUser */
        $apiUser = $this->getService(UserRepository::class)->findOneBy(['username' => 'api-owner']);

        $this->loginUser($apiUser);
        $this->client->setServerParameter('PHP_AUTH_USER', $apiUser->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', $this->getUserPlainPassword());

        $this->client->request('GET', '/api/contacts?search=api-view-own-scope-');
        $clientResponse = $this->client->getResponse();
        self::assertResponseIsSuccessful($clientResponse->getContent());

        $response = json_decode($clientResponse->getContent(), true);
        $this->assertSame('2', $response['total']);

        $emails = array_map(
            static fn (array $contact): string => $contact['fields']['all']['email'],
            array_values($response['contacts'])
        );

        $this->assertContains('api-view-own-scope-owned@test.com', $emails);
        $this->assertContains('api-view-own-scope-created@test.com', $emails);
        $this->assertNotContains('api-view-own-scope-owned-by-other@test.com', $emails);
        $this->assertNotContains('api-view-own-scope-unrelated@test.com', $emails);
    }

    public function testBatchEditEndpoint(): void
    {
        $contact = new Lead();
        $contact->setEmail('batcheditcontact1@gmail.com');

        $this->em->persist($contact);
        $this->em->flush();
        $this->em->clear();

        $payload = [
            ['email' => 'batcheditcontact1-updated@gmail.com', 'id' => $contact->getId()],
        ];

        $this->client->request(Request::METHOD_PUT, '/api/contacts/batch/edit', $payload);
        $clientResponse = $this->client->getResponse();

        self::assertResponseIsSuccessful($clientResponse->getContent());

        $response= json_decode($clientResponse->getContent(), true);

        $this->assertEquals(Response::HTTP_OK, $response['statusCodes'][0]);
        $this->assertEquals($contact->getId(), $response['contacts'][0]['id']);
        $this->assertEquals('batcheditcontact1-updated@gmail.com', $response['contacts'][0]['fields']['all']['email']);
    }

    public function testBatchEditEndpointWithRubbishId(): void
    {
        $payload = [
            ['email' => 'batchemail1@email.com', 'id' => 'rubbish'],
        ];

        $this->client->request(Request::METHOD_PUT, '/api/contacts/batch/edit', $payload);
        $clientResponse = $this->client->getResponse();

        self::assertResponseIsSuccessful($clientResponse->getContent());

        $response = json_decode($clientResponse->getContent(), true);

        $this->assertEquals(Response::HTTP_CREATED, $response['statusCodes'][0]);
        $this->assertGreaterThanOrEqual(1, $response['contacts'][0]['id']);
        $this->assertEquals('batchemail1@email.com', $response['contacts'][0]['fields']['all']['email']);
    }

    public function testSearchContactsWithSpecialCharacters(): void
    {
        $contact = new Lead();
        $contact->setFirstname("O'neal");

        $this->em->persist($contact);
        $this->em->flush();

        // Test with an apostropy with URL encoding.
        $this->client->request(
            Request::METHOD_GET,
            '/api/contacts',
            [
                'where' => [
                    [
                        'val'  => "O'neal",
                        'col'  => 'firstname',
                        'expr' => 'eq',
                    ],
                ],
            ]
        );
        $clientResponse = $this->client->getResponse();
        self::assertResponseIsSuccessful();
        $payload = json_decode($clientResponse->getContent(), true);
        $this->assertEquals(1, $payload['total']);
        $contactFromApi = $payload['contacts'][$contact->getId()];
        $this->assertEquals($contact->getId(), $contactFromApi['id']);
        $this->assertEquals($contact->getFirstname(), $contactFromApi['fields']['all']['firstname']);
    }

    public function testSingleNewEndpointCreateAndUpdate(): void
    {
        $payload = [
            'email'            => 'apiemail1@email.com',
            'firstname'        => 'API',
            'lastname'         => 'Update',
            'points'           => 4,
            'tags'             => ['apitest', 'testapi'],
            'city'             => 'Houston',
            'state'            => 'Texas',
            'country'          => 'United States',
            'preferred_locale' => 'es_SV',
            'timezone'         => 'America/Chicago',
            'owner'            => 1,
        ];

        $this->client->request(Request::METHOD_POST, '/api/contacts/new', $payload);
        $clientResponse = $this->client->getResponse();

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED, $clientResponse->getContent());

        $response  = json_decode($clientResponse->getContent(), true);
        $contactId = $response['contact']['id'];

        $this->assertEquals($payload['email'], $response['contact']['fields']['all']['email']);
        $this->assertEquals($payload['firstname'], $response['contact']['fields']['all']['firstname']);
        $this->assertEquals($payload['lastname'], $response['contact']['fields']['all']['lastname']);
        $this->assertEquals(4, $response['contact']['points']);
        $this->assertCount(2, $response['contact']['tags']);
        $this->assertEquals($payload['city'], $response['contact']['fields']['all']['city']);
        $this->assertEquals($payload['state'], $response['contact']['fields']['all']['state']);
        $this->assertEquals($payload['country'], $response['contact']['fields']['all']['country']);
        $this->assertEquals($payload['preferred_locale'], $response['contact']['fields']['all']['preferred_locale']);
        $this->assertEquals($payload['timezone'], $response['contact']['fields']['all']['timezone']);
        $this->assertEquals($payload['owner'], $response['contact']['owner']['id']);

        // without overwriteWithBlank lastname is not set empty
        $payload['lastname'] = '';

        // Lets try to create the same contact to see that the values are not re-setted
        $this->client->request(Request::METHOD_POST, '/api/contacts/new', $payload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contact']['id']);
        $this->assertEquals($payload['email'], $response['contact']['fields']['all']['email']);
        $this->assertEquals($payload['firstname'], $response['contact']['fields']['all']['firstname']);
        $this->assertNotEmpty($response['contact']['fields']['all']['lastname']);
        $this->assertEquals(4, $response['contact']['points']);
        $this->assertCount(2, $response['contact']['tags']);

        // with overwriteWithBlank lastname is empty
        $payload['overwriteWithBlank'] = true;
        $payload['lastname']           = '';

        // Lets try to create the same contact to see that the values are not re-setted
        $this->client->request(Request::METHOD_POST, '/api/contacts/new', $payload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contact']['id']);
        $this->assertEquals($payload['email'], $response['contact']['fields']['all']['email']);
        $this->assertEquals($payload['firstname'], $response['contact']['fields']['all']['firstname']);
        $this->assertEmpty($response['contact']['fields']['all']['lastname']);
        $this->assertSame(4, $response['contact']['points']);
        $this->assertSame(4, $response['contact']['fields']['all']['points']);
        $this->assertCount(2, $response['contact']['tags']);
        $this->assertEquals($payload['city'], $response['contact']['fields']['all']['city']);
        $this->assertEquals($payload['state'], $response['contact']['fields']['all']['state']);
        $this->assertEquals($payload['country'], $response['contact']['fields']['all']['country']);
        $this->assertEquals($payload['preferred_locale'], $response['contact']['fields']['all']['preferred_locale']);
        $this->assertEquals($payload['timezone'], $response['contact']['fields']['all']['timezone']);
        $this->assertEquals($payload['owner'], $response['contact']['owner']['id']);

        // Lets try to create the same contact and it should merge based on unique identifier (email)
        $updatedValues = [
            'email'    => 'apiemail1@email.com',
            'lastname' => 'Update',
            'city'     => 'Boston',
            'state'    => 'Massachusetts',
            'owner'    => 2,
        ];

        $this->client->request(Request::METHOD_POST, '/api/contacts/new', $updatedValues);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contact']['id']);
        $this->assertEquals($updatedValues['email'], $response['contact']['fields']['all']['email']);
        $this->assertEquals($payload['firstname'], $response['contact']['fields']['all']['firstname']);
        $this->assertEquals($updatedValues['lastname'], $response['contact']['fields']['all']['lastname']);
        $this->assertSame(4, $response['contact']['points']);
        $this->assertSame(4, $response['contact']['fields']['all']['points']);
        $this->assertCount(2, $response['contact']['tags']);
        $this->assertEquals($updatedValues['city'], $response['contact']['fields']['all']['city']);
        $this->assertEquals($updatedValues['state'], $response['contact']['fields']['all']['state']);
        $this->assertEquals($payload['country'], $response['contact']['fields']['all']['country']);
        $this->assertEquals($payload['preferred_locale'], $response['contact']['fields']['all']['preferred_locale']);
        $this->assertEquals($payload['timezone'], $response['contact']['fields']['all']['timezone']);
        $this->assertEquals($updatedValues['owner'], $response['contact']['owner']['id']);

        // test: create the same contact, merge it based on unique identifier (email) - without loosing the owner and stage
        unset($updatedValues['owner']);

        $this->client->request(Request::METHOD_POST, '/api/contacts/new', $updatedValues);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contact']['id']);
        $this->assertEquals($updatedValues['email'], $response['contact']['fields']['all']['email']);
        $this->assertEquals($payload['firstname'], $response['contact']['fields']['all']['firstname']);
        $this->assertEquals($updatedValues['lastname'], $response['contact']['fields']['all']['lastname']);
        $this->assertSame(4, $response['contact']['points']);
        $this->assertNull($response['contact']['stage']); // stage was not set on the contact
        $this->assertSame(2, $response['contact']['owner']['id']);

        // set the owner again for the other tests to work
        $updatedValues['owner'] = 2;

        // Test getting a contact
        $this->client->request(Request::METHOD_GET, '/api/contacts/'.$contactId);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contact']['id']);
        $this->assertEquals($payload['email'], $response['contact']['fields']['all']['email']);
        $this->assertEquals($payload['firstname'], $response['contact']['fields']['all']['firstname']);
        $this->assertSame(4, $response['contact']['points']);
        $this->assertSame(4, $response['contact']['fields']['all']['points']);
        $this->assertCount(2, $response['contact']['tags']);
        $this->assertEquals($updatedValues['city'], $response['contact']['fields']['all']['city']);
        $this->assertEquals($updatedValues['state'], $response['contact']['fields']['all']['state']);
        $this->assertEquals($payload['country'], $response['contact']['fields']['all']['country']);
        $this->assertEquals($payload['preferred_locale'], $response['contact']['fields']['all']['preferred_locale']);
        $this->assertEquals($payload['timezone'], $response['contact']['fields']['all']['timezone']);
        $this->assertEquals($updatedValues['owner'], $response['contact']['owner']['id']);

        // Test fetching the batch of contacts
        $this->client->request(Request::METHOD_GET, '/api/contacts');
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertArrayHasKey($contactId, $response['contacts']);
        $contact = $response['contacts'][$contactId];
        $this->assertEquals($contactId, $contact['id']);
        $this->assertEquals($payload['email'], $contact['fields']['all']['email']);
        $this->assertEquals($payload['firstname'], $contact['fields']['all']['firstname']);
        $this->assertSame(4, $contact['points']);
        $this->assertSame(4, $contact['fields']['all']['points']);
        $this->assertCount(2, $contact['tags']);
        $this->assertEquals($updatedValues['city'], $contact['fields']['all']['city']);
        $this->assertEquals($updatedValues['state'], $contact['fields']['all']['state']);
        $this->assertEquals($payload['country'], $contact['fields']['all']['country']);
        $this->assertEquals($payload['preferred_locale'], $contact['fields']['all']['preferred_locale']);
        $this->assertEquals($payload['timezone'], $contact['fields']['all']['timezone']);
        $this->assertEquals($updatedValues['owner'], $contact['owner']['id']);

        // Test patch and values should be updated
        $updatedValues = [
            'email'  => 'apiemail1@email.com',
            'city'   => 'Boston',
            'state'  => 'Massachusetts',
            'owner'  => 2,
            'points' => 1,
        ];

        $this->client->request(
            Request::METHOD_PATCH,
            sprintf('/api/contacts/%d/edit', $contactId),
            $updatedValues
        );
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contact']['id']);
        $this->assertEquals($updatedValues['email'], $response['contact']['fields']['all']['email']);
        $this->assertEquals($payload['firstname'], $response['contact']['fields']['all']['firstname']);
        $this->assertSame(1, $response['contact']['points']);
        $this->assertSame(1, $response['contact']['fields']['all']['points']);
        $this->assertCount(2, $response['contact']['tags']);
        $this->assertEquals($updatedValues['city'], $response['contact']['fields']['all']['city']);
        $this->assertEquals($updatedValues['state'], $response['contact']['fields']['all']['state']);
        $this->assertEquals($payload['country'], $response['contact']['fields']['all']['country']);
        $this->assertEquals($payload['preferred_locale'], $response['contact']['fields']['all']['preferred_locale']);
        $this->assertEquals($payload['timezone'], $response['contact']['fields']['all']['timezone']);
        $this->assertEquals($updatedValues['owner'], $response['contact']['owner']['id']);
    }

    /**
     * Test creating a new contact with doNotContact information.
     * The API response should include DNC information.
     */
    public function testSingleNewEndpointCreateAndDeleteWithDnc(): void
    {
        $payload = [
            'email'            => 'apidnc@email.com',
            'firstname'        => 'API',
            'lastname'         => 'DNC test',
            'points'           => 4,
            'tags'             => ['apitest', 'testapi'],
            'city'             => 'Houston',
            'state'            => 'Texas',
            'country'          => 'United States',
            'preferred_locale' => 'es_SV',
            'timezone'         => 'America/Chicago',
            'owner'            => 1,
            'doNotContact'     => [
                [
                    'channel' => 'email',
                    'reason'  => DoNotContact::BOUNCED,
                ],
            ],
        ];
        $this->client->request(Request::METHOD_POST, '/api/contacts/new', $payload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);
        $contactId      = $response['contact']['id'];

        $this->assertCount(1, $response['contact']['doNotContact']);
        $this->assertEquals($payload['doNotContact'][0]['channel'], $response['contact']['doNotContact'][0]['channel']);
        $this->assertEquals($payload['doNotContact'][0]['reason'], $response['contact']['doNotContact'][0]['reason']);

        // Remove contact
        $this->client->request(Request::METHOD_DELETE, "/api/contacts/{$contactId}/delete");
        $this->assertResponseIsSuccessful();
    }

    public function testBatchNewEndpointCreateAndUpdate(): void
    {
        $payload = [
            [
                'email'            => 'apiemail1@email.com',
                'firstname'        => 'API',
                'lastname'         => 'Update',
                'points'           => 4,
                'tags'             => ['apitest', 'testapi'],
                'city'             => 'Houston',
                'state'            => 'Texas',
                'country'          => 'United States',
                'preferred_locale' => 'es_SV',
                'timezone'         => 'America/Chicago',
                'owner'            => 1,
            ], [
                'email'            => 'apiemail2@email.com',
                'firstname'        => 'API2',
                'lastname'         => 'Update2',
                'points'           => 3,
            ],
        ];

        $this->client->request(Request::METHOD_POST, '/api/contacts/batch/new', $payload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);
        $contactId      = $response['contacts'][0]['id'];

        $this->assertEquals($payload[0]['email'], $response['contacts'][0]['fields']['all']['email']);
        $this->assertEquals($payload[0]['firstname'], $response['contacts'][0]['fields']['all']['firstname']);
        $this->assertEquals($payload[0]['lastname'], $response['contacts'][0]['fields']['all']['lastname']);
        $this->assertSame(4, $response['contacts'][0]['points']);
        $this->assertSame(4, $response['contacts'][0]['fields']['all']['points']);
        $this->assertCount(2, $response['contacts'][0]['tags']);
        $this->assertEquals($payload[0]['city'], $response['contacts'][0]['fields']['all']['city']);
        $this->assertEquals($payload[0]['state'], $response['contacts'][0]['fields']['all']['state']);
        $this->assertEquals($payload[0]['country'], $response['contacts'][0]['fields']['all']['country']);
        $this->assertEquals($payload[0]['preferred_locale'], $response['contacts'][0]['fields']['all']['preferred_locale']);
        $this->assertEquals($payload[0]['timezone'], $response['contacts'][0]['fields']['all']['timezone']);
        $this->assertEquals($payload[0]['owner'], $response['contacts'][0]['owner']['id']);

        // without overwriteWithBlank lastname is not set empty
        $payload[0]['lastname'] = '';

        // Lets try to create the same contact to see that the values are not re-setted
        $this->client->request(Request::METHOD_POST, '/api/contacts/batch/new', $payload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contacts'][0]['id']);
        $this->assertEquals($payload[0]['email'], $response['contacts'][0]['fields']['all']['email']);
        $this->assertEquals($payload[0]['firstname'], $response['contacts'][0]['fields']['all']['firstname']);
        $this->assertNotEmpty($response['contacts'][0]['fields']['all']['lastname']);
        $this->assertEquals(4, $response['contacts'][0]['points']);
        $this->assertSame(4, $response['contacts'][0]['fields']['all']['points']);
        $this->assertCount(2, $response['contacts'][0]['tags']);
        $this->assertEquals($payload[0]['city'], $response['contacts'][0]['fields']['all']['city']);
        $this->assertEquals($payload[0]['state'], $response['contacts'][0]['fields']['all']['state']);
        $this->assertEquals($payload[0]['country'], $response['contacts'][0]['fields']['all']['country']);
        $this->assertEquals($payload[0]['preferred_locale'], $response['contacts'][0]['fields']['all']['preferred_locale']);
        $this->assertEquals($payload[0]['timezone'], $response['contacts'][0]['fields']['all']['timezone']);
        $this->assertEquals($payload[0]['owner'], $response['contacts'][0]['owner']['id']);

        // with overwriteWithBlank lastname is empty
        $payload[0]['overwriteWithBlank'] = true;
        $payload[0]['lastname']           = '';

        // Lets try to create the same contact to see that the values are not re-setted
        $this->client->request(Request::METHOD_POST, '/api/contacts/batch/new', $payload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contacts'][0]['id']);
        $this->assertEquals($payload[0]['email'], $response['contacts'][0]['fields']['all']['email']);
        $this->assertEquals($payload[0]['firstname'], $response['contacts'][0]['fields']['all']['firstname']);
        $this->assertEmpty($response['contacts'][0]['fields']['all']['lastname']);
        $this->assertEquals(4, $response['contacts'][0]['points']);
        $this->assertSame(4, $response['contacts'][0]['fields']['all']['points']);
        $this->assertCount(2, $response['contacts'][0]['tags']);

        // with overwriteWithBlank lastname is empty
        $payload[0]['overwriteWithBlank'] = true;
        $payload[0]['lastname']           = '';

        // Lets try to create the same contact to see that the values are not re-setted
        $this->client->request(Request::METHOD_POST, '/api/contacts/batch/new', $payload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contacts'][0]['id']);
        $this->assertEquals($payload[0]['email'], $response['contacts'][0]['fields']['all']['email']);
        $this->assertEquals($payload[0]['firstname'], $response['contacts'][0]['fields']['all']['firstname']);
        $this->assertEmpty($response['contacts'][0]['fields']['all']['lastname']);
        $this->assertSame(4, $response['contacts'][0]['points']);
        $this->assertSame(4, $response['contacts'][0]['fields']['all']['points']);
        $this->assertCount(2, $response['contacts'][0]['tags']);
        $this->assertEquals($payload[0]['city'], $response['contacts'][0]['fields']['all']['city']);
        $this->assertEquals($payload[0]['state'], $response['contacts'][0]['fields']['all']['state']);
        $this->assertEquals($payload[0]['country'], $response['contacts'][0]['fields']['all']['country']);
        $this->assertEquals($payload[0]['preferred_locale'], $response['contacts'][0]['fields']['all']['preferred_locale']);
        $this->assertEquals($payload[0]['timezone'], $response['contacts'][0]['fields']['all']['timezone']);
        $this->assertEquals($payload[0]['owner'], $response['contacts'][0]['owner']['id']);

        // Lets try to create the same contact and it should merge based on unique identifier (email)
        $updatedValues = [
            [
                'email'    => 'apiemail1@email.com',
                'lastname' => 'Update',
                'city'     => 'Boston',
                'state'    => 'Massachusetts',
                'owner'    => 2,
            ],
        ];

        $this->client->request(Request::METHOD_POST, '/api/contacts/batch/new', $updatedValues);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contacts'][0]['id']);
        $this->assertEquals($updatedValues[0]['email'], $response['contacts'][0]['fields']['all']['email']);
        $this->assertEquals($payload[0]['firstname'], $response['contacts'][0]['fields']['all']['firstname']);
        $this->assertEquals($updatedValues[0]['lastname'], $response['contacts'][0]['fields']['all']['lastname']);
        $this->assertSame(4, $response['contacts'][0]['points']);
        $this->assertSame(4, $response['contacts'][0]['fields']['all']['points']);
        $this->assertCount(2, $response['contacts'][0]['tags']);
        $this->assertEquals($updatedValues[0]['city'], $response['contacts'][0]['fields']['all']['city']);
        $this->assertEquals($updatedValues[0]['state'], $response['contacts'][0]['fields']['all']['state']);
        $this->assertEquals($payload[0]['country'], $response['contacts'][0]['fields']['all']['country']);
        $this->assertEquals($payload[0]['preferred_locale'], $response['contacts'][0]['fields']['all']['preferred_locale']);
        $this->assertEquals($payload[0]['timezone'], $response['contacts'][0]['fields']['all']['timezone']);
        $this->assertEquals($updatedValues[0]['owner'], $response['contacts'][0]['owner']['id']);

        // Test getting a contact
        $this->client->request(Request::METHOD_GET, '/api/contacts/'.$contactId);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contact']['id']);
        $this->assertEquals($payload[0]['email'], $response['contact']['fields']['all']['email']);
        $this->assertEquals($payload[0]['firstname'], $response['contact']['fields']['all']['firstname']);
        $this->assertSame(4, $response['contact']['points']);
        $this->assertSame(4, $response['contact']['fields']['all']['points']);
        $this->assertCount(2, $response['contact']['tags']);
        $this->assertEquals($updatedValues[0]['city'], $response['contact']['fields']['all']['city']);
        $this->assertEquals($updatedValues[0]['state'], $response['contact']['fields']['all']['state']);
        $this->assertEquals($payload[0]['country'], $response['contact']['fields']['all']['country']);
        $this->assertEquals($payload[0]['preferred_locale'], $response['contact']['fields']['all']['preferred_locale']);
        $this->assertEquals($payload[0]['timezone'], $response['contact']['fields']['all']['timezone']);
        $this->assertEquals($updatedValues[0]['owner'], $response['contact']['owner']['id']);

        // Test fetching the batch of contacts
        $this->client->request(
            Request::METHOD_GET,
            '/api/contacts'
        );
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertArrayHasKey($contactId, $response['contacts']);
        $contact = $response['contacts'][$contactId];
        $this->assertEquals($contactId, $contact['id']);
        $this->assertEquals($payload[0]['email'], $contact['fields']['all']['email']);
        $this->assertEquals($payload[0]['firstname'], $contact['fields']['all']['firstname']);
        $this->assertSame(4, $contact['points']);
        $this->assertSame(4, $contact['fields']['all']['points']);
        $this->assertCount(2, $contact['tags']);
        $this->assertEquals($updatedValues[0]['city'], $contact['fields']['all']['city']);
        $this->assertEquals($updatedValues[0]['state'], $contact['fields']['all']['state']);
        $this->assertEquals($payload[0]['country'], $contact['fields']['all']['country']);
        $this->assertEquals($payload[0]['preferred_locale'], $contact['fields']['all']['preferred_locale']);
        $this->assertEquals($payload[0]['timezone'], $contact['fields']['all']['timezone']);
        $this->assertEquals($updatedValues[0]['owner'], $contact['owner']['id']);

        // Test patch and values should be updated
        $updatedValues = [
            [
                'id'        => $contactId,
                'email'     => 'apiemail1@email.com',
                'city'      => 'Boston',
                'state'     => 'Massachusetts',
                'firstname' => '', // This will be ignored because overwriteWithBlank is false by default.
                'owner'     => 2,
                'points'    => 1,
            ],
        ];

        $this->client->request(Request::METHOD_PATCH, '/api/contacts/batch/edit', $updatedValues);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contacts'][0]['id']);
        $this->assertEquals($updatedValues[0]['email'], $response['contacts'][0]['fields']['all']['email']);
        $this->assertEquals($payload[0]['firstname'], $response['contacts'][0]['fields']['all']['firstname']);
        $this->assertSame(1, $response['contacts'][0]['points']);
        $this->assertSame(1, $response['contacts'][0]['fields']['all']['points']);
        $this->assertCount(2, $response['contacts'][0]['tags']);
        $this->assertEquals($updatedValues[0]['city'], $response['contacts'][0]['fields']['all']['city']);
        $this->assertEquals($updatedValues[0]['state'], $response['contacts'][0]['fields']['all']['state']);
        $this->assertEquals($payload[0]['country'], $response['contacts'][0]['fields']['all']['country']);
        $this->assertEquals($payload[0]['preferred_locale'], $response['contacts'][0]['fields']['all']['preferred_locale']);
        $this->assertEquals($payload[0]['timezone'], $response['contacts'][0]['fields']['all']['timezone']);
        $this->assertEquals($updatedValues[0]['owner'], $response['contacts'][0]['owner']['id']);

        // with overwriteWithBlank lastname is empty
        $updatedValues = [
            [
                'id'                 => $contactId,
                'lastname'           => '',
                'overwriteWithBlank' => true,
            ],
        ];

        $this->client->request(Request::METHOD_PATCH, '/api/contacts/batch/edit', $updatedValues);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals($contactId, $response['contacts'][0]['id']);
        $this->assertEquals($payload[0]['email'], $response['contacts'][0]['fields']['all']['email']);
        $this->assertEquals($payload[0]['firstname'], $response['contacts'][0]['fields']['all']['firstname']);
        $this->assertEmpty($response['contacts'][0]['fields']['all']['lastname']);
    }

    public function testBatchDncAddAndRemove(): void
    {
        // Create contact
        $emailAddress = uniqid('', false).'@mautic.com';

        $payload = [
            'id'    => 80,
            'email' => $emailAddress,
        ];

        $this->client->request(Request::METHOD_POST, '/api/contacts/new', $payload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);
        $contactId      = $response['contact']['id'];

        // Batch update contact with new DNC record
        $payload = [
            [
                'id'           => $contactId,
                'email'        => $emailAddress,
                'doNotContact' => [
                    [
                        'reason'    => DoNotContact::MANUAL,
                        'comments'  => 'manually',
                        'channel'   => 'email',
                        'channelId' => null,
                    ],
                ],
            ],
        ];

        $this->client->request(Request::METHOD_PUT, '/api/contacts/batch/edit', $payload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);
        $this->assertSame(3, $response['contacts'][0]['doNotContact'][0]['reason']);

        // Batch update contact and remove DNC record
        $payload = [
            [
                'id'           => $contactId,
                'email'        => $emailAddress,
                'doNotContact' => [
                    [
                        'reason'    => DoNotContact::IS_CONTACTABLE,
                        'comments'  => 'manually',
                        'channel'   => 'email',
                        'channelId' => null,
                    ],
                ],
            ],
        ];

        $this->client->request(Request::METHOD_PUT, '/api/contacts/batch/edit', $payload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEmpty($response['contacts'][0]['doNotContact']);

        // Remove contact
        $this->client->request(Request::METHOD_DELETE, "/api/contacts/{$contactId}/delete");
        $this->assertResponseIsSuccessful();
    }

    public function testBatchEditEndpointSameContact(): void
    {
        $contact1 = new Lead();
        $contact1->setEmail('batcheditcontact1@gmail.com');
        $this->em->persist($contact1);

        $contact2 = new Lead();
        $contact2->setEmail('batcheditcontact2@gmail.com');
        $this->em->persist($contact2);

        $this->em->flush();
        $this->em->clear();

        $payload = [
            ['points' => 1, 'id' => $contact1->getId()],
            ['points' => 1, 'id' => $contact2->getId()],
            ['points' => 2, 'id' => $contact1->getId()],
        ];

        $this->client->request(Request::METHOD_PATCH, '/api/contacts/batch/edit', $payload);
        $clientResponse = $this->client->getResponse();

        self::assertResponseIsSuccessful($clientResponse->getContent());

        $response = json_decode($clientResponse->getContent(), true);

        $this->assertCount(3, $response['contacts']);

        $this->assertEquals(Response::HTTP_OK, $response['statusCodes'][0]);
        $this->assertSame($contact1->getId(), $response['contacts'][0]['id']);
        $this->assertSame(2, $response['contacts'][0]['points']);

        $this->assertEquals(Response::HTTP_OK, $response['statusCodes'][1]);
        $this->assertSame($contact2->getId(), $response['contacts'][1]['id']);
        $this->assertSame(1, $response['contacts'][1]['points']);

        $this->assertEquals(Response::HTTP_OK, $response['statusCodes'][2]);
        $this->assertSame($contact1->getId(), $response['contacts'][2]['id']);
        $this->assertSame(2, $response['contacts'][2]['points']);
    }

    public function testAddAndRemoveDncToExistingContact(): void
    {
        // Create contact
        $payload = ['email' => 'addDncDemo@mautic.org'];

        $this->client->request(Request::METHOD_POST, '/api/contacts/new', $payload);
        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);
        $contactId      = $response['contact']['id'];

        // Ensure that doNotContact is empty after creating the contact
        $this->assertSame([], $response['contact']['doNotContact']);

        // Check with a DNC payload that has an empty reasoncode in it, this should throw a 400 Bad Request error
        $dncPayload = ['reason' => 0];
        $dncChannel = 'email';

        $this->client->request(Request::METHOD_POST, "/api/contacts/{$contactId}/dnc/{$dncChannel}/add", $dncPayload);
        $clientResponse = $this->client->getResponse();
        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        // Leave the DNC payload empty to ensure it takes default values for channel and reason.
        $dncPayload = [];

        // Add DNC to the contact.
        $this->client->request(Request::METHOD_POST, "/api/contacts/{$contactId}/dnc/{$dncChannel}/add", $dncPayload);
        $clientResponse = $this->client->getResponse();
        $dncResponse    = json_decode($clientResponse->getContent(), true);

        // MANUAL (3) is the default value according to the dev docs: https://developer.mautic.org/#add-do-not-contact
        $this->assertSame(DoNotContact::MANUAL, $dncResponse['contact']['doNotContact'][0]['reason']);
        $this->assertSame($dncChannel, $dncResponse['contact']['doNotContact'][0]['channel']);

        // Check DNC is recorded in the contact activity.
        $this->client->request(Request::METHOD_GET, "/api/contacts/{$contactId}/activity");
        $clientResponse = $this->client->getResponse();
        self::assertResponseIsSuccessful($clientResponse->getContent());
        $activityResponse = json_decode($clientResponse->getContent(), true);
        $this->assertCount(2, $activityResponse['events']); // identified and dnc added events
        $dncEvents = array_values(array_filter($activityResponse['events'], fn (array $event): bool => 'lead.donotcontact' === $event['event']));
        $this->assertCount(1, $dncEvents);
        $this->assertSame('Email', $dncEvents[0]['eventLabel']);
        $this->assertSame('Contact was manually set as do not contact for this channel.', $dncEvents[0]['details']['dnc']['reason']);

        // Remove DNC from the contact.
        $this->client->request(Request::METHOD_POST, "/api/contacts/{$contactId}/dnc/{$dncChannel}/remove");
        $clientResponse    = $this->client->getResponse();
        self::assertResponseIsSuccessful();
        $dncRemoveResponse = json_decode($clientResponse->getContent(), true);

        $this->assertArrayHasKey('contact', $dncRemoveResponse, $clientResponse->getContent());
        $this->assertSame([], $dncRemoveResponse['contact']['doNotContact']);

        // Remove the contact.
        $this->client->request(Request::METHOD_DELETE, "/api/contacts/{$contactId}/delete");
        $this->assertResponseIsSuccessful();
    }

    public function testGetAllActivityDownload(): void
    {
        $asset = new Asset();
        $asset->setTitle('Initial Title');
        $asset->setAlias('initial-alias');
        $asset->setIsPublished(true);
        $this->em->persist($asset);

        $expectedActivites = 0;
        for ($i = 0; $i < 10; ++$i) {
            $contact = new Lead();
            $contact->setEmail('email'.$i.'@acquia.cz');
            $this->em->persist($contact);
            // +30 assets downloads
            $expectedActivites += 3;
            for ($iAsset = 0; $iAsset < 3; ++$iAsset) {
                $ipAddress = new IpAddress();
                $ipAddress->setIpAddress('13.13.13.13');
                $this->em->persist($ipAddress);
                $assetDownload = new Download();
                $assetDownload->setAsset($asset);
                $assetDownload->setLead($contact);
                $assetDownload->setDateDownload(date_create('2013-03-15'));
                $assetDownload->setCode(13);
                $assetDownload->setTrackingId('13');
                $assetDownload->setIpAddress($ipAddress);
                $this->em->persist($assetDownload);
            }
            // +30 lead event logs + 30 events
            $expectedActivites += 6;
            for ($iEvent = 0; $iEvent < 3; ++$iEvent) {
                $campaign = new Campaign();
                $campaign->setName('Test Campaign');
                $this->em->persist($campaign);
                $event = new Event();
                $event->setName('Test Event');
                $event->setType('typeTest');
                $event->setEventType('eventTypeTest');
                $event->setCampaign($campaign);
                $this->em->persist($event);
                $leadEventLog = new LeadEventLog();
                $leadEventLog->setEvent($event);
                $leadEventLog->setLead($contact);
                $this->em->persist($leadEventLog);
            }
            // +30 do not contact
            $expectedActivites += 3;
            for ($iDoNotContact = 0; $iDoNotContact < 3; ++$iDoNotContact) {
                $doNotContact = new DoNotContact();
                $doNotContact->setLead($contact);
                $doNotContact->setDateAdded(date_create('2013-03-15'));
                $doNotContact->setChannel('email');
                $this->em->persist($doNotContact);
            }
            // +30 dynamic content stats
            $expectedActivites += 3;
            for ($iStat = 0; $iStat < 3; ++$iStat) {
                $stat = new StatDC();
                $stat->setLead($contact);
                $stat->setDateSent(date_create('2013-03-15'));
                $this->em->persist($stat);
            }
            // +30 email stats
            $expectedActivites += 3;
            for ($iEmailStat = 0; $iEmailStat < 3; ++$iEmailStat) {
                $stat = new StatEmail();
                $stat->setLead($contact);
                $stat->setEmailAddress('email'.$i.'@acquia.cz');
                $stat->setDateSent(date_create('2013-03-15'));
                $this->em->persist($stat);
            }
        }

        // Save to DB
        $this->em->flush();

        // Call endpoint
        $this->client->request(Request::METHOD_GET, '/api/contacts/activity');
        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful();

        /** @var \stdClass $responseJson */
        $responseJson = json_decode($clientResponse->getContent());
        $this->assertSame($expectedActivites, $responseJson->total);
    }

    public function testGetActivityInRightOrder(): void
    {
        $contact = new Lead();
        $contact->setEmail('email@acquia.cz');
        $this->em->persist($contact);

        $dates = ['2013-03-15', '2013-03-10', '2013-03-05', '2013-03-20', '2013-03-25'];
        foreach ($dates as $date) {
            $stat = new StatDC();
            $stat->setLead($contact);
            $stat->setDateSent(date_create($date));
            $this->em->persist($stat);
        }

        // Save to DB
        $this->em->flush();

        // Expected stat order
        $expectedDatesOrder = ['2013-03-25', '2013-03-20', '2013-03-15', '2013-03-10', '2013-03-05'];

        // Call endpoint
        $this->client->request(Request::METHOD_GET, '/api/contacts/'.$contact->getId().'/activity');
        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        /** @var \stdClass $responseJson */
        $responseJson = json_decode($clientResponse->getContent());
        $resultOrder  = [];
        /** @var \stdClass $event */
        foreach ($responseJson->events as $event) {
            $resultOrder[] = substr($event->timestamp, 0, 10);
        }
        $this->assertSame($expectedDatesOrder, $resultOrder);
    }

    public function testGetContactsByCampaign(): void
    {
        // Create campaigns
        $campaign1 = new Campaign();
        $campaign1->setName('Campaign A');
        $this->em->persist($campaign1);

        $campaign2 = new Campaign();
        $campaign2->setName('Campaign B');
        $this->em->persist($campaign2);

        // Create contacts
        $contact1 = new Lead();
        $contact1->setEmail('contact1@test.com');
        $this->em->persist($contact1);

        $contact2 = new Lead();
        $contact2->setEmail('contact2@test.com');
        $this->em->persist($contact2);

        $contact3 = new Lead();
        $contact3->setEmail('contact3@test.com');
        $this->em->persist($contact3);

        $contact4 = new Lead();
        $contact4->setEmail('contact4@test.com');
        $this->em->persist($contact4);

        // Assign contacts to campaigns
        $this->addContactToCampaign($contact1, $campaign1);
        $this->addContactToCampaign($contact2, $campaign2);
        $this->addContactToCampaign($contact3, $campaign1);
        $this->addContactToCampaign($contact3, $campaign2);

        // Manually remove contact 4 from campaign 1 for a test
        $this->addContactToCampaign($contact4, $campaign1, true);

        $this->em->flush();
        $this->em->clear();

        // Test API endpoint for campaign 1
        $this->client->request(Request::METHOD_GET, '/api/contacts', ['search' => 'campaign:'.$campaign1->getId()]);
        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        $response = json_decode($clientResponse->getContent(), true);

        $this->assertEquals(2, $response['total']);
        $this->assertArrayHasKey($contact1->getId(), $response['contacts']);
        $this->assertArrayHasKey($contact3->getId(), $response['contacts']);
        $this->assertArrayNotHasKey($contact2->getId(), $response['contacts']);
        $this->assertArrayNotHasKey($contact4->getId(), $response['contacts']);

        // Test API endpoint for campaign 2
        $this->client->request(Request::METHOD_GET, '/api/contacts', ['search' => 'campaign:'.$campaign2->getId()]);
        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        $response = json_decode($clientResponse->getContent(), true);

        $this->assertEquals(2, $response['total']);
        $this->assertArrayHasKey($contact2->getId(), $response['contacts']);
        $this->assertArrayHasKey($contact3->getId(), $response['contacts']);
        $this->assertArrayNotHasKey($contact1->getId(), $response['contacts']);
    }

    public function testGetContactNotesActionReturnsOkForUserWithNoteViewPermissions(): void
    {
        $owner = $this->createApiUserWithPermissions([
            'lead:leads' => ['viewown', 'viewother'],
            'lead:notes' => ['viewown', 'viewother'],
        ], 'Lead API Notes Role');

        $contact = $this->createContactWithNote($owner, 'contact-notes-ok@test.com');

        $this->authenticateApiUser($owner);
        $this->client->request(Request::METHOD_GET, '/api/contacts/'.$contact->getId().'/notes');

        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful($response->getContent());

        $payload = json_decode($response->getContent(), true);
        $note    = reset($payload['notes']);

        $this->assertSame($owner->getId(), $note['createdBy']);
        $this->assertSame($owner->getName(), $note['createdByUser']);
        $this->assertSame($owner->getId(), $note['modifiedBy']);
        $this->assertSame($owner->getName(), $note['modifiedByUser']);
        $this->assertSame('2026-08-29T00:00:00+00:00', $note['dateModified']);
    }

    public function testGetContactNotesActionReturnsForbiddenWithoutNoteViewPermissions(): void
    {
        $owner = $this->createApiUserWithPermissions([
            'lead:leads' => ['viewown', 'viewother'],
        ], 'Lead API Notes Role');

        $contact = $this->createContactWithNote($owner, 'contact-notes-denied@test.com');

        $this->authenticateApiUser($owner);
        $this->client->request(Request::METHOD_GET, '/api/contacts/'.$contact->getId().'/notes');

        $response = $this->client->getResponse();
        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, $response->getContent());
    }

    public function testListOwnersLimit(): void
    {
        // Create contacts.
        $role = new Role();
        $role->setName('View own contacts');
        $role->setIsAdmin(false);
        $this->em->persist($role);

        $permission = new Permission();
        $permission->setBundle('lead');
        $permission->setName('leads');
        $permission->setRole($role);
        $permission->setBitwise(2);
        $this->em->persist($permission);

        // Add 10 more users, so system will have 12 total.
        for ($i = 0; $i < 10; $i++) {
            $this->createApiUser(
                $role,
                'api-owner'.$i,
                'api-owner'.$i.'@test.com',
                'API'.$i,
                'Owner'.$i
            );
        }

        $this->em->flush();

        // Limit 10 returns 10 records
        $this->client->request(Request::METHOD_GET, '/api/contacts/list/owners', ['limit' => '10']);
        $clientResponse = $this->client->getResponse();
        self::assertResponseIsSuccessful();
        $response = json_decode($clientResponse->getContent(), true);
        $this->assertCount(10, $response);

        // Limit 10, start 2 returns 10 records
        $this->client->request(Request::METHOD_GET, '/api/contacts/list/owners', ['limit' => '10', 'start' => '2']);
        $clientResponse = $this->client->getResponse();
        self::assertResponseIsSuccessful();
        $response = json_decode($clientResponse->getContent(), true);
        $this->assertCount(10, $response);

        // Limit 10, start 10 returns 2 records
        $this->client->request(Request::METHOD_GET, '/api/contacts/list/owners', ['limit' => '10', 'start' => '10']);
        $clientResponse = $this->client->getResponse();
        self::assertResponseIsSuccessful();
        $response = json_decode($clientResponse->getContent(), true);
        $this->assertCount(2, $response);

        // No limit, start ignored returns 12 records
        $this->client->request(Request::METHOD_GET, '/api/contacts/list/owners', ['start' => '10']);
        $clientResponse = $this->client->getResponse();
        self::assertResponseIsSuccessful();
        $response = json_decode($clientResponse->getContent(), true);
        $this->assertCount(12, $response);
    }

    private function createContactWithNote(User $owner, string $email, string $text = 'Contact note'): Lead
    {
        $contact = new Lead();
        $contact->setEmail($email);
        $contact->setOwner($owner);
        $this->em->persist($contact);

        $note = new LeadNote();
        $note->setLead($contact);
        $note->setText($text);
        $note->setCreatedBy($owner);
        $note->setModifiedBy($owner);
        $note->setDateModified(new \DateTime('2026-08-29 00:00:00', new \DateTimeZone('UTC')));
        $this->em->persist($note);
        $this->em->flush();

        return $contact;
    }

    private function addContactToCampaign(Lead $contact, Campaign $campaign, bool $manuallyRemoved = false): void
    {
        $campaignLead = new CampaignLead();
        $campaignLead->setCampaign($campaign);
        $campaignLead->setLead($contact);
        $campaignLead->setDateAdded(new \DateTime());
        $campaignLead->setManuallyRemoved($manuallyRemoved);
        $this->em->persist($campaignLead);
    }

    private function createApiUser(Role $role, string $username, string $email, string $firstName, string $lastName): User
    {
        $user = new User();
        $user->setFirstName($firstName);
        $user->setLastName($lastName);
        $user->setEmail($email);
        $user->setUsername($username);
        $user->setRole($role);

        $hasher = $this->getService(PasswordHasherFactoryInterface::class)->getPasswordHasher($user);
        $user->setPassword($hasher->hash($this->getUserPlainPassword()));
        $this->em->persist($user);

        return $user;
    }

    private function getUserPlainPassword(): string
    {
        return 'Maut1cR0cks!';
    }
}
