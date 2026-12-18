<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Controller;

use Doctrine\ORM\Exception\ORMException;
use Illuminate\Support\Collection;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CoreBundle\Entity\AuditLog;
use Mautic\CoreBundle\Entity\AuditLogRepository;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\LeadBundle\DataFixtures\ORM\LoadCategorizedLeadListData;
use Mautic\LeadBundle\DataFixtures\ORM\LoadCategoryData;
use Mautic\LeadBundle\DataFixtures\ORM\LoadCompanyData;
use Mautic\LeadBundle\DataFixtures\ORM\LoadLeadData;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\CompanyLead;
use Mautic\LeadBundle\Entity\ContactExportScheduler;
use Mautic\LeadBundle\Entity\ContactExportSchedulerRepository;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\DoNotContactRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Entity\PointsChangeLogRepository;
use Mautic\LeadBundle\Form\Type\ContactGroupPointsType;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\PointBundle\Entity\Group;
use Mautic\PointBundle\Entity\GroupContactScore;
use Mautic\StageBundle\Entity\Stage;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

final class LeadControllerTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    private const string CONTACT_A_EMAIL               = 'contact@a.email';

    private const string CONTACT_B_EMAIL               = 'contact@b.email';

    private const string CONTACT_C_EMAIL               = 'contact@c.email';

    private const string CLOSE_MODAL_ASSERTION_MESSAGE = 'The response does not contain the `closeModal` param.';

    protected function setUp(): void
    {
        $this->configParams['mailer_from_email']   = 'admin@mautic-community.test';
        $this->configParams['messenger_dsn_email'] = 'testEmailSendToContactSync' === $this->name() ? 'sync://' : 'in-memory://default';

        parent::setUp();
    }

    /**
     * @throws ORMException
     */
    protected function createLeadCompany(Lead $contactA, Company $company): CompanyLead
    {
        $leadCompany = new CompanyLead();
        $leadCompany->setLead($contactA);
        $leadCompany->setCompany($company);
        $leadCompany->setDateAdded(new \DateTime());
        $this->em->persist($leadCompany);

        return $leadCompany;
    }

    protected function beforeBeginTransaction(): void
    {
        $this->resetAutoincrement([
            'leads',
            'companies',
            'campaigns',
            'categories',
            'lead_lists',
            'stages',
        ]);
    }

    /**
     * Assert there is an option to set the new Category type to 'segment'.
     */
    public function testSegmentTypeOptionAvailableOnNewCategoryForm(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/categories/category/new?show_bundle_select=1');
        $clientResponse = $this->client->getResponse();

        $responseContent = json_decode($clientResponse->getContent(), true);
        $crawler         = new Crawler($responseContent['newContent']);

        $this->assertEquals(Response::HTTP_OK, $clientResponse->getStatusCode());
        $this->assertCount(1, $crawler->filter('option[value="segment"]'));
    }

    public function testAddCategorizedLeadList(): void
    {
        $this->loadFixtures([LoadCategoryData::class]);
        $crawler        = $this->client->request(Request::METHOD_GET, '/s/segments/new');
        $clientResponse = $this->client->getResponse();
        $this->assertEquals(Response::HTTP_OK, $clientResponse->getStatusCode());

        $form = $crawler->filterXPath('//form[@name="leadlist"]')->form();
        $form->setValues(
            [
                'leadlist[name]'               => 'Segment 1',
                'leadlist[alias]'              => 'segment-1',
                'leadlist[isGlobal]'           => '0',
                'leadlist[isPreferenceCenter]' => '0',
                'leadlist[isPublished]'        => '1',
                'leadlist[publicName]'         => 'Segment 1',
                'leadlist[category]'           => '1',
            ]
        );
        $this->client->submit($form);

        $this->assertSame(
            [
                [
                    'id'          => '1',
                    'name'        => 'Segment 1',
                    'category_id' => '1',
                ],
            ],
            $this->getLeadLists()
        );
    }

    public function testRetrieveLeadListsBasedOnCategory(): void
    {
        $this->loadFixtures(
            [
                LoadCategoryData::class,
                LoadCategorizedLeadListData::class,
            ]
        );

        $crawler            = $this->client->request(Request::METHOD_GET, '/s/segments');
        $leadListsTableRows = $crawler->filterXPath("//section[@id='leadListTable']//tbody/tr[@data-parent-row]");
        $this->assertEquals(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->assertCount(7, $leadListsTableRows);

        $crawler            = $this->client->request(Request::METHOD_GET, '/s/segments?filters=["category:segment-test-category-1"]');
        $leadListsTableRows = $crawler->filterXPath("//section[@id='leadListTable']//tbody/tr[@data-parent-row]");
        $this->assertCount(4, $leadListsTableRows);
        $firstLeadListLinkTest = trim($leadListsTableRows->first()->filterXPath('//td[2]//div//a')->text(null, false));
        $this->assertSame('Lead List 1 - Segment Category 1 (lead-list-1)', $firstLeadListLinkTest);

        $crawler            = $this->client->request(Request::METHOD_GET, '/s/segments?filters=["category:segment-test-category-2"]');
        $leadListsTableRows = $crawler->filterXPath("//section[@id='leadListTable']//tbody/tr[@data-parent-row]");
        $this->assertCount(2, $leadListsTableRows);

        $crawler            = $this->client->request(Request::METHOD_GET, '/s/segments?filters=["category:segment-test-category-2","category:segment-test-category-1"]');
        $leadListsTableRows = $crawler->filterXPath("//section[@id='leadListTable']//tbody/tr[@data-parent-row]");
        $this->assertCount(6, $leadListsTableRows);

        $crawler            = $this->client->request(Request::METHOD_GET, '/s/segments?filters=["category:segment-form-category-2"]');
        $leadListsTableRows = $crawler->filterXPath("//section[@id='leadListTable']//tbody/tr[@data-parent-row]");
        $this->assertCount(0, $leadListsTableRows);
    }

    public function testContactsAreAddedToThenRemovedFromCampaignsInBatch(): void
    {
        $contactA = $this->createContact(self::CONTACT_A_EMAIL);
        $contactB = $this->createContact(self::CONTACT_B_EMAIL);
        $contactC = $this->createContact(self::CONTACT_C_EMAIL);
        $campaign = $this->createCampaign();
        $payload  = [
            'lead_batch' => [
                'add' => [$campaign->getId()],
                'ids' => json_encode([$contactA->getId(), $contactB->getId(), $contactC->getId()]),
            ],
        ];

        $this->client->request(Request::METHOD_POST, '/s/contacts/batchCampaigns', $payload);

        $clientResponse = $this->client->getResponse();
        $this->assertEquals(Response::HTTP_OK, $clientResponse->getStatusCode());

        $this->assertSame(
            [
                [
                    'lead_id'          => (string) $contactA->getId(),
                    'manually_added'   => '1',
                    'manually_removed' => '0',
                    'date_last_exited' => null,
                ],
                [
                    'lead_id'          => (string) $contactB->getId(),
                    'manually_added'   => '1',
                    'manually_removed' => '0',
                    'date_last_exited' => null,
                ],
                [
                    'lead_id'          => (string) $contactC->getId(),
                    'manually_added'   => '1',
                    'manually_removed' => '0',
                    'date_last_exited' => null,
                ],
            ],
            $this->getMembersForCampaign($campaign->getId())
        );

        $response = json_decode($clientResponse->getContent(), true);
        $this->assertArrayHasKey('closeModal', $response, self::CLOSE_MODAL_ASSERTION_MESSAGE);
        $this->assertTrue($response['closeModal']);
        $this->assertStringContainsString('3 contacts affected', (string) $response['flashes']);

        $payload = [
            'lead_batch' => [
                'remove' => [$campaign->getId()],
                'ids'    => json_encode([$contactA->getId(), $contactB->getId(), $contactC->getId()]),
            ],
        ];

        $this->client->request(Request::METHOD_POST, '/s/contacts/batchCampaigns', $payload);

        $clientResponse = $this->client->getResponse();
        $this->assertEquals(Response::HTTP_OK, $clientResponse->getStatusCode());

        $this->assertSame(
            [
                [
                    'lead_id'          => (string) $contactA->getId(),
                    'manually_added'   => '0',
                    'manually_removed' => '1',
                    'date_last_exited' => null,
                ],
                [
                    'lead_id'          => (string) $contactB->getId(),
                    'manually_added'   => '0',
                    'manually_removed' => '1',
                    'date_last_exited' => null,
                ],
                [
                    'lead_id'          => (string) $contactC->getId(),
                    'manually_added'   => '0',
                    'manually_removed' => '1',
                    'date_last_exited' => null,
                ],
            ],
            $this->getMembersForCampaign($campaign->getId())
        );

        $response = json_decode($clientResponse->getContent(), true);
        $this->assertArrayHasKey('closeModal', $response, self::CLOSE_MODAL_ASSERTION_MESSAGE);
        $this->assertTrue($response['closeModal']);
        $this->assertStringContainsString('3 contacts affected', (string) $response['flashes']);
    }

    public function testContactFieldsAreUpdatedWithBatchFindAndReplace(): void
    {
        $contactA = $this->createContact(self::CONTACT_A_EMAIL);
        $contactB = $this->createContact(self::CONTACT_B_EMAIL);
        $contactC = $this->createContact(self::CONTACT_C_EMAIL);

        $contactModel = $this->getService(LeadModel::class);

        foreach ([$contactA, $contactB] as $contact) {
            $contactModel->setFieldValues($contact, ['preferred_locale' => 'en_GB'], true, false);
            $contactModel->saveEntity($contact);
        }

        $contactModel->setFieldValues($contactC, ['preferred_locale' => 'fr_FR'], true, false);
        $contactModel->saveEntity($contactC);

        $payload = [
            'lead_batch_find_replace' => [
                'field'   => 'preferred_locale',
                'find'    => 'en_GB',
                'replace' => 'en',
                'ids'     => json_encode([$contactA->getId(), $contactB->getId(), $contactC->getId()]),
            ],
        ];

        $this->client->request(Request::METHOD_POST, '/s/contacts/batchFindReplace', $payload);

        $clientResponse = $this->client->getResponse();
        $this->assertEquals(Response::HTTP_OK, $clientResponse->getStatusCode());

        $this->em->clear();
        $contactA = $contactModel->getEntity($contactA->getId());
        $contactB = $contactModel->getEntity($contactB->getId());
        $contactC = $contactModel->getEntity($contactC->getId());

        $this->assertInstanceOf(Lead::class, $contactA);
        $this->assertInstanceOf(Lead::class, $contactB);
        $this->assertInstanceOf(Lead::class, $contactC);
        $this->assertSame('en', $contactA->getPreferredLocale());
        $this->assertSame('en', $contactB->getPreferredLocale());
        $this->assertSame('fr_FR', $contactC->getPreferredLocale());

        $response = json_decode($clientResponse->getContent(), true);
        $this->assertArrayHasKey('closeModal', $response, self::CLOSE_MODAL_ASSERTION_MESSAGE);
        $this->assertTrue($response['closeModal']);
        $this->assertStringContainsString('2 contacts affected', (string) $response['flashes']);
    }

    public function testContactFieldsAreUpdatedWithBatchFindAndReplaceForCurrentSearch(): void
    {
        $contactA = $this->createContact('contact@matching.email');
        $contactB = $this->createContact('another@matching.email');
        $contactC = $this->createContact('contact@other.email');
        $contactD = $this->createContact('different@matching.email');
        $contactE = $this->createContact('third@matching.email');
        $contactF = $this->createContact('fourth@matching.email');
        $contactG = $this->createContact('fifth@matching.email');

        $contactModel = $this->getService(LeadModel::class);

        foreach ([$contactA, $contactB, $contactC, $contactE, $contactF, $contactG] as $contact) {
            $contactModel->setFieldValues($contact, ['preferred_locale' => 'en_GB'], true, false);
            $contactModel->saveEntity($contact);
        }

        $contactModel->setFieldValues($contactD, ['preferred_locale' => 'fr_FR'], true, false);
        $contactModel->saveEntity($contactD);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts?search=matching.email&name=lead&limit=5');

        $leadsTableRows = $crawler->filterXPath("//table[@id='leadTable']//tbody//tr");
        $this->assertCount(5, $leadsTableRows, $crawler->html());

        $payload = [
            'lead_batch_find_replace' => [
                'field'   => 'preferred_locale',
                'find'    => 'en_GB',
                'replace' => 'en',
                'all'     => '1',
            ],
        ];

        $this->client->request(Request::METHOD_POST, '/s/contacts/batchFindReplace', $payload);

        $clientResponse = $this->client->getResponse();
        $this->assertEquals(Response::HTTP_OK, $clientResponse->getStatusCode());

        $this->em->clear();
        $contactA = $contactModel->getEntity($contactA->getId());
        $contactB = $contactModel->getEntity($contactB->getId());
        $contactC = $contactModel->getEntity($contactC->getId());
        $contactD = $contactModel->getEntity($contactD->getId());
        $contactE = $contactModel->getEntity($contactE->getId());
        $contactF = $contactModel->getEntity($contactF->getId());
        $contactG = $contactModel->getEntity($contactG->getId());

        $this->assertInstanceOf(Lead::class, $contactA);
        $this->assertInstanceOf(Lead::class, $contactB);
        $this->assertInstanceOf(Lead::class, $contactC);
        $this->assertInstanceOf(Lead::class, $contactD);
        $this->assertInstanceOf(Lead::class, $contactE);
        $this->assertInstanceOf(Lead::class, $contactF);
        $this->assertInstanceOf(Lead::class, $contactG);
        $this->assertSame('en', $contactA->getPreferredLocale());
        $this->assertSame('en', $contactB->getPreferredLocale());
        $this->assertSame('en_GB', $contactC->getPreferredLocale());
        $this->assertSame('fr_FR', $contactD->getPreferredLocale());
        $this->assertSame('en', $contactE->getPreferredLocale());
        $this->assertSame('en', $contactF->getPreferredLocale());
        $this->assertSame('en', $contactG->getPreferredLocale());

        $response = json_decode($clientResponse->getContent(), true);
        $this->assertArrayHasKey('closeModal', $response, self::CLOSE_MODAL_ASSERTION_MESSAGE);
        $this->assertTrue($response['closeModal']);
        $this->assertStringContainsString('5 contacts affected', (string) $response['flashes']);
    }

    public function testCompanyChangesAreTrackedWhenContactAddedViaUI(): void
    {
        $company = new Company();
        $company->setName('Doe Corp');

        $this->em->persist($company);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, 's/contacts/new/');
        $form    = $crawler->filterXPath('//form[@name="lead"]')->form();
        $form->setValues(
            [
                'lead[firstname]' => 'John',
                'lead[lastname]'  => 'Doe',
                'lead[email]'     => 'john_23657@doe.com',
                'lead[companies]' => [$company->getId()],
                'lead[points]'    => 20,
            ]
        );

        $this->client->submit($form);

        self::assertResponseIsSuccessful();

        /** @var Lead $contact */
        $contact = $this->getService(LeadRepository::class)->findOneBy(['email' => 'john_23657@doe.com']);

        /** @var AuditLog $auditLog */
        $auditLog = $this->getService(AuditLogRepository::class)->findOneBy(['object' => 'lead', 'objectId' => $contact, 'userId' => 1]);

        $this->assertArrayHasKey('fields', $auditLog->getDetails(), json_encode($auditLog, JSON_PRETTY_PRINT));

        $this->assertSame([
            'firstname' => [null, 'John'],
            'lastname'  => [null, 'Doe'],
            'email'     => [null, 'john_23657@doe.com'],
            'points'    => [0, 20.0],
            'company'   => ['', 'Doe Corp'],
        ], $auditLog->getDetails()['fields']);
    }

    /**
     * Only tests if a contact export is scheduled for CSV file.
     */
    public function testCsvIsScheduledForExport(): void
    {
        $this->loadFixtures([LoadLeadData::class]);
        $this->client->request(Request::METHOD_GET, '/s/contacts/batchExport?filetype=csv');
        $clientResponse = $this->client->getResponse();
        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('Contact export scheduled for CSV file type.', (string) $clientResponse->getContent());
        $contactExportScheduler = $this->getService(ContactExportSchedulerRepository::class)->findOneBy([]);
        $this->assertInstanceOf(ContactExportScheduler::class, $contactExportScheduler);
        $data                   = $contactExportScheduler->getData();
        $coreParametersHelper = $this->getService(CoreParametersHelper::class);

        $this->assertSame([
            'start'  => 0,
            'limit'  => $coreParametersHelper->get('contact_export_batch_size', 1000),
            'filter' => [
                'string' => '',
                'force'  => [
                    [
                        'column' => 'l.dateIdentified',
                        'expr'   => 'isNotNull',
                    ],
                ],
            ],
            'orderBy'        => 'l.last_active',
            'orderByDir'     => 'DESC',
            'withTotalCount' => true,
            'fileType'       => 'csv',
        ], $data);
    }

    /**
     * Only tests if an actual Excel file is returned and if the content size isn't suspiciously small.
     * We do more in-depth tests in \Mautic\CoreBundle\Tests\Unit\Helper\ExportHelperTest.
     */
    public function testExcelIsExportedCorrectly(): void
    {
        $this->loadFixtures([LoadLeadData::class]);
        $this->client->request(Request::METHOD_GET, '/s/contacts/batchExport?filetype=xlsx');
        $this->assertResponseIsSuccessful();
        $content = $this->client->getInternalResponse()->getContent();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $this->client->getInternalResponse()->getHeader('content-type'));
        $this->assertGreaterThan(10000, strlen($content), $content);
    }

    public function testContactsAreAddedAndRemovedFromCompanies(): void
    {
        // Running all these in one test to avoid having to re-load fixtures multiple time
        $this->loadFixtures([LoadLeadData::class, LoadCompanyData::class]);

        $this->client->catchExceptions(false);

        // Delete all company associations for this test because the fixures have mismatching data to start with
        $this->connection->createQueryBuilder()
            ->delete(MAUTIC_TABLE_PREFIX.'companies_leads')
            ->executeStatement();

        // Test a single company is added and is set as primary
        $this->assertCompanyAssociation([1], 1);

        // Test that a company a contact is already part of does not change anything
        $this->assertCompanyAssociation([1], 1);

        // Test that multiple companies are added and one primary is set
        $this->assertCompanyAssociation([1, 2, 3], 1);

        // Test that removing a company will leave the two remaining with one set as primary
        $this->assertCompanyAssociation([1, 3], 1);

        // Test that adding a company in addition to others will set it as primary
        $this->assertCompanyAssociation([1, 2, 3], 1);

        // Test that removing all companies will empty the lead's primary company
        $crawler    = $this->client->request(Request::METHOD_GET, '/s/contacts/edit/1');
        $saveButton = $crawler->selectButton('lead[buttons][save]');
        $form       = $saveButton->form();
        /** @var ChoiceFormField $companyField */
        $companyField = &$form['lead[companies]'];
        $companyField->setValue([]);
        $this->client->submit($form);
        $companies  = $this->getCompanyLeads(1);
        $collection = new Collection($companies);
        // Should have no companies associated
        $this->assertCount(0, $collection);
        // Primary company name should match
        $primaryCompanyName = $this->getLeadPrimaryCompany(1);
        $this->assertEmpty($primaryCompanyName);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getMembersForCampaign(int $campaignId): array
    {
        return $this->connection->createQueryBuilder()
            ->select('cl.lead_id, cl.manually_added, cl.manually_removed, cl.date_last_exited')
            ->from(MAUTIC_TABLE_PREFIX.'campaign_leads', 'cl')
            ->where("cl.campaign_id = {$campaignId}")
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getLeadLists(): array
    {
        return $this->connection->createQueryBuilder()
            ->select('ll.id', 'll.name', 'll.category_id')
            ->from(MAUTIC_TABLE_PREFIX.'lead_lists', 'll')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    #[TestDox('Ensure correct Preferred Timezone placeholder on add/edit contact page')]
    public function testEnsureCorrectPreferredTimeZonePlaceHolderOnContactPage(): void
    {
        $crawler             = $this->client->request(Request::METHOD_GET, '/s/contacts/new');
        $elementPlaceholder  = $crawler->filter('#lead_timezone')->filter('select')->attr('data-placeholder');
        $expectedPlaceholder = $this->getService(TranslatorInterface::class)->trans('mautic.lead.field.timezone');
        $this->assertEquals($expectedPlaceholder, $elementPlaceholder);

        // Test that a locale option is present correctly.
        $this->assertStringContainsString(
            '<option value="cs_CZ">Czech (Czechia)</option>',
            (string) $this->client->getResponse()->getContent()
        );
    }

    public function testQuickAddAction(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts/quickAdd');

        $this->assertEquals(Response::HTTP_OK, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent());
        $this->assertCount(1, $crawler->filter('button[name="lead[buttons][save_and_new]"]'));

        $email = 'quick-add-save-and-new@example.com';
        $form  = $crawler->selectButton('Save & New')->form([
            'lead' => [
                'firstname' => 'Quick Add',
                'email'     => $email,
            ],
        ]);

        $this->client->submit($form, [], $this->createAjaxHeaders());

        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('newContent', $response, json_encode($response, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('lead[buttons][save_and_new]', (string) $response['newContent']);
        $this->assertArrayNotHasKey('closeModal', $response);
        $this->assertInstanceOf(Lead::class, $this->getContainer()->get(LeadRepository::class)->findOneBy(['email' => $email]));
    }

    public function testAddContactsErrorMessage(): void
    {
        $fieldModel     = $this->getService(FieldModel::class);
        $firstnameField = $fieldModel->getEntity(2);
        $this->assertInstanceOf(LeadField::class, $firstnameField);
        $firstnameField->setIsRequired(true);
        $fieldModel->getRepository()->saveEntity($firstnameField);

        $crawler = $this->client->request(Request::METHOD_GET, 's/contacts/new/');
        $form    = $crawler->filterXPath('//form[@name="lead"]')->form();
        $form->setValues(
            [
            ]
        );

        $this->client->submit($form);
        $clientResponse = $this->client->getResponse();

        $this->assertStringContainsString('firstname: This field is required.', (string) $clientResponse->getContent());
    }

    public function testAddContactsErrorMessageForEmailWithTwoDots(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, 's/contacts/new/');
        $form    = $crawler->filterXPath('//form[@name="lead"]')->form();
        $form->setValues(
            [
                'lead[email]' => 'john..doe@email.com',
            ]
        );

        $this->client->submit($form);
        $clientResponse = $this->client->getResponse();

        $this->assertStringContainsString('email: john..doe@email.com is invalid.', (string) $clientResponse->getContent());
    }

    public function testCompanyIdSearchCommand(): void
    {
        $contactA = $this->createContact(self::CONTACT_A_EMAIL);
        $contactB = $this->createContact(self::CONTACT_B_EMAIL);
        $this->createContact(self::CONTACT_C_EMAIL);

        $companyName = 'Doe Corp';
        $company     = new Company();
        $company->setName($companyName);
        $this->em->persist($company);

        $this->em->flush();

        $this->createLeadCompany($contactA, $company);
        $this->createLeadCompany($contactB, $company);

        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts?search=company_id:'.$company->getId());

        $leadsTableRows = $crawler->filterXPath("//table[@id='leadTable']//tbody//tr");
        $this->assertCount(2, $leadsTableRows, $crawler->html());
    }

    public function testEmailSendToContactSync(): void
    {
        $contact     = $this->createContact('contact@an.email');
        $replyTo     = 'reply@mautic-community.test';

        $this->client->request(Request::METHOD_GET, "/s/contacts/email/{$contact->getId()}");

        self::assertResponseIsSuccessful();
        $crawler = new Crawler(json_decode($this->client->getResponse()->getContent(), true)['newContent'], $this->client->getInternalRequest()->getUri());
        $form    = $crawler->selectButton('Send')->form();
        $form->setValues(
            [
                'lead_quickemail[subject]'        => 'Ahoy {contactfield=email}',
                'lead_quickemail[body]'           => 'Your email is <b>{contactfield=email}</b>',
                'lead_quickemail[replyToAddress]' => $replyTo,
            ]
        );
        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        $this->assertQueuedEmailCount(1);

        $email = $this->getMailerMessage();
        $this->assertInstanceOf(MauticMessage::class, $email);

        $userHelper = $this->getService(UserHelper::class);
        $user       = $userHelper->getUser();

        $this->assertSame('Ahoy contact@an.email', $email->getSubject());
        $this->assertMatchesRegularExpression('#Your email is <b>contact@an\.email<\/b><img height="1" width="1" src="https:\/\/localhost\/email\/[a-z0-9]+\.gif\?ct=[^"]*" alt="" \/>#', $email->getHtmlBody());
        $this->assertSame('Your email is contact@an.email', $email->getTextBody());
        $this->assertCount(1, $email->getFrom());
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame($user->getName(), $email->getFrom()[0]->getName());
        $this->assertSame($user->getEmail(), $email->getFrom()[0]->getAddress());
        $this->assertCount(1, $email->getTo());
        $this->assertSame('', $email->getTo()[0]->getName());
        $this->assertSame($contact->getEmail(), $email->getTo()[0]->getAddress());
        $this->assertCount(1, $email->getReplyTo());
        $this->assertSame('', $email->getReplyTo()[0]->getName());
        $this->assertSame($replyTo, $email->getReplyTo()[0]->getAddress());
    }

    public function testEmailSendToContactHasCompany(): void
    {
        $company = $this->createCompany('Mautic', 'hello@mautic.org');
        $company->setCity('Pune');
        $company->setCountry('India');

        $this->em->persist($company);

        $contact     = $this->createContact('contact@an.email');
        $this->createPrimaryCompanyForLead($contact, $company);
        $this->em->flush();

        $replyTo     = 'reply@mautic-community.test';

        $this->client->request(Request::METHOD_GET, "/s/contacts/email/{$contact->getId()}");

        self::assertResponseIsSuccessful();
        $crawler = new Crawler(json_decode($this->client->getResponse()->getContent(), true)['newContent'], $this->client->getInternalRequest()->getUri());
        $form    = $crawler->selectButton('Send')->form();
        $form->setValues(
            [
                'lead_quickemail[subject]'        => 'Ahoy {contactfield=email}',
                'lead_quickemail[body]'           => 'Your email is <b>{contactfield=email}</b>. Company details: {contactfield=companyname}, {contactfield=companycity}.',
                'lead_quickemail[replyToAddress]' => $replyTo,
            ]
        );
        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        $this->assertQueuedEmailCount(1);

        $email = $this->getMailerMessage();
        $this->assertInstanceOf(MauticMessage::class, $email);

        $userHelper = $this->getService(UserHelper::class);
        $user       = $userHelper->getUser();

        $this->assertSame('Ahoy contact@an.email', $email->getSubject());
        $this->assertMatchesRegularExpression('#Your email is <b>contact@an\.email<\/b>. Company details: Mautic, Pune.<img height="1" width="1" src="https:\/\/localhost\/email\/[a-z0-9]+\.gif\?ct=[^" ]*" alt="" \/>#', $email->getHtmlBody());
        $expectedText = <<<EMAIL
Your email is contact@an.email. Company details:
Mautic, Pune.
EMAIL;

        $this->assertSame($expectedText, $email->getTextBody());
        $this->assertCount(1, $email->getFrom());
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame($user->getName(), $email->getFrom()[0]->getName());
        $this->assertSame($user->getEmail(), $email->getFrom()[0]->getAddress());
        $this->assertCount(1, $email->getTo());
        $this->assertSame('', $email->getTo()[0]->getName());
        $this->assertSame($contact->getEmail(), $email->getTo()[0]->getAddress());
        $this->assertCount(1, $email->getReplyTo());
        $this->assertSame('', $email->getReplyTo()[0]->getName());
        $this->assertSame($replyTo, $email->getReplyTo()[0]->getAddress());
    }

    public function testEmailSendToContactAsync(): void
    {
        // This test should behave the same as sending it via Sync. Just with different settings. See setUp().
        $this->testEmailSendToContactSync();
    }

    public function testContactStagesAreChangedInBatch(): void
    {
        $contactA = $this->createContact('contact-stage-a@example.com');
        $contactB = $this->createContact('contact-stage-b@example.com');
        $contactC = $this->createContact('contact-stage-c@example.com');
        $stage    = $this->createStage('added stage');

        $payload = [
            'lead_batch_stage' => [
                'addstage' => $stage->getId(),
                'ids'      => json_encode([$contactA->getId(), $contactB->getId(), $contactC->getId()]),
            ],
        ];

        $this->client->request(Request::METHOD_POST, '/s/contacts/batchStages', $payload);

        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals(Response::HTTP_OK, $clientResponse->getStatusCode());
        $this->assertArrayHasKey('closeModal', $response, self::CLOSE_MODAL_ASSERTION_MESSAGE);
        $this->assertTrue($response['closeModal']);
        $this->assertStringContainsString('3 contacts affected', (string) $response['flashes']);
    }

    public function testContactStagesAreRemovedInBatch(): void
    {
        $contactA = $this->createContact('contact-stage-remove-a@example.com');
        $contactB = $this->createContact('contact-stage-remove-b@example.com');
        $contactC = $this->createContact('contact-stage-remove-c@example.com');
        $stage    = $this->createStage('removed stage');

        $contactA->setStage($stage);
        $contactC->setStage($stage);

        $this->em->persist($contactA);
        $this->em->persist($contactC);
        $this->em->flush();

        $payload = [
            'lead_batch_stage' => [
                'removestage' => $stage->getId(),
                'ids'         => json_encode([$contactA->getId(), $contactB->getId(), $contactC->getId()]),
            ],
        ];

        $this->client->request(Request::METHOD_POST, '/s/contacts/batchStages', $payload);

        $clientResponse = $this->client->getResponse();
        $response       = json_decode($clientResponse->getContent(), true);

        $this->assertEquals(Response::HTTP_OK, $clientResponse->getStatusCode());
        $this->assertArrayHasKey('closeModal', $response, self::CLOSE_MODAL_ASSERTION_MESSAGE);
        $this->assertTrue($response['closeModal']);
        $this->assertStringContainsString('3 contacts affected', (string) $response['flashes']);
    }

    private function createContact(string $email): Lead
    {
        $lead = new Lead();
        $lead->setEmail($email);

        $this->em->persist($lead);
        $this->em->flush();

        return $lead;
    }

    private function createStage(string $name): Stage
    {
        $stage = new Stage();
        $stage->setName($name);

        $this->em->persist($stage);
        $this->em->flush();

        return $stage;
    }

    public function testLookupTypeFieldOnError(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, 's/contacts/new/');
        $form    = $crawler->filterXPath('//form[@name="lead"]')->form();
        $form->setValues(
            [
                'lead[title]' => 'Custom title longer like 191 characters Custom title longer like 191 characters Custom title longer like 191 characters Custom title longer like 191 characters Custom title longer like 191 characters Custom title longer like 191 characters ',
            ]
        );

        $this->client->submit($form);
        $clientResponse = $this->client->getResponse();
        $this->assertStringContainsString('title: This value is too long. It should have 191 characters or less', (string) $clientResponse->getContent());
    }

    public function testQuickAddRendersErrorOnEmailDuplicate(): void
    {
        $email = 'duplicate@email.a';
        $this->createContact($email);
        $crawler = $this->client->request(Request::METHOD_GET, 's/contacts/quickAdd');
        $form    = $crawler->filter('form[name="lead"]')->form([
            'lead' => [
                'email' => $email,
            ],
        ]);

        $crawler = $this->client->submit($form);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $errorContainer = $crawler->filter('form[name="lead"] .has-error .form-text');
        $this->assertCount(1, $errorContainer);
        $this->assertSame('This field must be unique.', $errorContainer->text(null, true));
    }

    public function testEditRendersErrorOnEmailDuplicate(): void
    {
        $email = 'duplicate@email.a';
        $this->createContact($email);
        $crawler = $this->client->request(Request::METHOD_GET, 's/contacts/new');
        $form    = $crawler->filter('form[name="lead"]')->form([
            'lead' => [
                'email' => $email,
            ],
        ]);

        $this->client->submit($form);
        self::assertResponseStatusCodeSame(Response::HTTP_OK);

        $clientResponse = $this->client->getResponse();
        $this->assertStringContainsString('email: This field must be unique.', (string) $clientResponse->getContent());
    }

    private function createCampaign(): Campaign
    {
        $campaign = new Campaign();

        $campaign->setName('Campaign A');
        $campaign->setCanvasSettings(
            [
                'nodes' => [
                    [
                        'id'        => '148',
                        'positionX' => '760',
                        'positionY' => '155',
                    ],
                    [
                        'id'        => 'lists',
                        'positionX' => '860',
                        'positionY' => '50',
                    ],
                ],
                'connections' => [
                    [
                        'sourceId' => 'lists',
                        'targetId' => '148',
                        'anchors'  => [
                            'source' => 'leadsource',
                            'target' => 'top',
                        ],
                    ],
                ],
            ]
        );

        $this->em->persist($campaign);
        $this->em->flush();

        return $campaign;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getCompanyLeads(int $leadId): array
    {
        return $this->connection->createQueryBuilder()
            ->select('cl.lead_id, cl.company_id, cl.is_primary, c.companyname')
            ->from(MAUTIC_TABLE_PREFIX.'companies_leads', 'cl')
            ->join('cl', MAUTIC_TABLE_PREFIX.'companies', 'c', 'c.id = cl.company_id')
            ->where("cl.lead_id = {$leadId}")
            ->orderBy('cl.company_id')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    private function getLeadPrimaryCompany(int $leadId): ?string
    {
        return $this->connection->createQueryBuilder()
            ->select('l.company')
            ->from(MAUTIC_TABLE_PREFIX.'leads', 'l')
            ->where("l.id = {$leadId}")
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * @param int[] $expectedCompanies
     */
    private function assertCompanyAssociation(array $expectedCompanies, int $leadId): void
    {
        $crawler    = $this->client->request(Request::METHOD_GET, '/s/contacts/edit/1');
        $saveButton = $crawler->selectButton('lead[buttons][save]');
        $form       = $saveButton->form();
        /** @var ChoiceFormField $companyField */
        $companyField = &$form['lead[companies]'];
        $companyField->setValue($expectedCompanies);
        $crawler    = $this->client->submit($form);
        $companies  = $this->getCompanyLeads($leadId);
        $collection = new Collection($companies)->keyBy('company_id');
        // Should have only one company associated
        $this->assertCount(count($expectedCompanies), $collection);
        $this->assertEquals($expectedCompanies, $collection->keys()->toArray());
        // Only one should be primary
        $primary = $collection->reject(
            fn (array $company): bool => empty($company['is_primary'])
        );
        $this->assertCount(1, $primary);
        // Primary company name should match
        $primaryCompanyName = $this->getLeadPrimaryCompany($leadId);
        $this->assertEquals($primary->first()['companyname'], $primaryCompanyName);
        // Primary company should be in the UI of the details dropdown tray
        $details = $crawler->filter('#lead-details')->html();
        $this->assertStringContainsString($primaryCompanyName, $details);
    }

    public function testContactCompanyEditShowsOldCompanyNameInAuditLog(): void
    {
        $companyModel = $this->getService(CompanyModel::class);
        $contactModel = $this->getService(LeadModel::class);

        // Create companies
        $company = new Company()
            ->setName('Co.');
        $newCompany = new Company()
            ->setName('New Co.');
        $companyModel->saveEntities([$company, $newCompany]);

        // Create contact with first 'Co.' company
        $contact = new Lead()
            ->setFirstname('C1')
            ->setCompany($company->getName());
        $contactModel->saveEntity($contact);

        // Check contact detail view audit log
        $createAuditLog        = $this->getContactAuditLogForSpecificAction($contact, 'create');
        $createAuditLogDetails = $createAuditLog->getDetails();
        // `dateIdentified` is added to the audit log when contact is identified, we want to remove this for easier comparison
        unset($createAuditLogDetails['dateIdentified']);
        $this->assertSame([
            'firstname' => [null, 'C1'],
            'company'   => [null, 'Co.'],
        ], $createAuditLogDetails);

        // Edit contact with second 'New Co.' company
        $contact->setCompany($newCompany->getName());
        $contactModel->saveEntity($contact);

        // Check contact detail view audit log for old value
        $updateAuditLog = $this->getContactAuditLogForSpecificAction($contact, 'update');
        $this->assertSame([
            'company' => ['Co.', 'New Co.'],
        ], $updateAuditLog->getDetails());
    }

    public function testSetNullCompanyToContact(): void
    {
        $contactModel = $this->getService(LeadModel::class);

        $company = new Company();
        $company->setName('Doe Corp');

        $this->em->persist($company);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, 's/contacts/new/');
        $form    = $crawler->filterXPath('//form[@name="lead"]')->form();
        $form->setValues(
            [
                'lead[firstname]' => 'John',
                'lead[lastname]'  => 'Doe',
                'lead[email]'     => 'john_23657@doe.com',
                'lead[companies]' => [$company->getId()],
            ]
        );

        $this->client->submit($form);

        $this->client->submit($form);

        self::assertResponseIsSuccessful();

        /** @var Lead $contact */
        $contact = $this->getService(LeadRepository::class)->findOneBy(['email' => 'john_23657@doe.com']);

        $companies  = $this->getCompanyLeads($contact->getId());
        $collection = new Collection($companies);
        // Should have no companies associated
        $this->assertCount(1, $collection);

        $this->em->flush();

        $contact->addUpdatedField('company', null);
        $contactModel->saveEntity($contact);

        $companies  = $this->getCompanyLeads($contact->getId());
        $collection = new Collection($companies);
        // Should have no companies associated
        $this->assertCount(0, $collection);
    }

    private function getContactAuditLogForSpecificAction(Lead $contact, string $action): AuditLog
    {
        return $this->getService(AuditLogRepository::class)->findOneBy([
            'bundle'   => 'lead',
            'object'   => 'lead',
            'objectId' => $contact->getId(),
            'action'   => $action,
        ]);
    }

    public function testAllAssociatedCompaniesShouldBeFetchedOnContactEditAction(): void
    {
        $contact = $this->createContact('test-contact@a.email');

        // Create more than 100 companies and attached to lead
        $companyLimit = 102;
        $counter      = 1;
        while ($companyLimit >= $counter) {
            $company = new Company();
            $company->setName('TestCompany'.$counter);
            $this->em->persist($company);

            ++$counter;

            $this->createLeadCompany($contact, $company);
        }

        $this->em->flush();

        // verify that all companies are attached to contact
        $companies  = $this->getCompanyLeads($contact->getId());
        $this->assertCount($companyLimit, $companies);

        $crawler       = $this->client->request(Request::METHOD_GET, '/s/contacts/edit/'.$contact->getId());
        $saveButton    = $crawler->selectButton('lead[buttons][save]');
        $form          = $saveButton->form();
        $leadCompanies = $form['lead[companies]']->getValue();

        $this->assertCount($companyLimit, $leadCompanies);
    }

    public function testMax100CompaniesShouldBeFetchedOnContactEditAction(): void
    {
        $companyLimit = 123;
        $counter      = 1;
        while ($companyLimit >= $counter) {
            $company = new Company();
            $company->setName('TestCompany'.$counter);
            $this->em->persist($company);
            ++$counter;
        }
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts/new');

        // Get the select element for companies
        $companySelect = $crawler->filter('select[name="lead[companies][]"]');

        // Count the number of option elements within the select (- one option that is not a company)
        $availableOptions = $companySelect->filter('option')->count() - 1;

        // Assert that the number of available options is 100 (or your expected limit)
        $this->assertSame(100, $availableOptions, 'The number of available company options should be limited to 100');

        // Create a company that will not be visible initially on the list
        $lastCompany = new Company();
        $lastCompany->setName('XYZTestCompany');
        $this->em->persist($lastCompany);
        $this->em->flush();

        $contact = new Lead();
        $contact->setFirstname('John');
        $contact->setLastname('Doe');
        $contact->setEmail('john.doe@example.com');
        $contact->setCompany($lastCompany->getName());
        $this->em->persist($contact);
        $this->em->flush();

        $companyLead = new CompanyLead();
        $companyLead->setLead($contact);
        $companyLead->setCompany($lastCompany);
        $companyLead->setDateAdded(new \DateTime());
        $companyLead->setPrimary(true);
        $this->em->persist($companyLead);
        $this->em->flush();

        $crawler     = $this->client->request(Request::METHOD_GET, '/s/contacts/edit/'.$contact->getId());
        $pageContent = $crawler->html();

        // Assure that the last company is present in the contact edit view
        $this->assertStringContainsString($lastCompany->getName(), $pageContent, 'The hidden company should appear in the contact edit view.');
    }

    public function testNonExitingContactIsRedirected(): void
    {
        $this->client->followRedirects(false);
        $this->client->request(
            Request::METHOD_GET,
            's/contacts/view/1000',
        );
        $this->assertEquals(true, $this->client->getResponse()->isRedirect('/s/contacts/1'));
    }

    public function testContactViewReturnsToFormResultsWhenContextIsProvided(): void
    {
        $this->loadFixtures([LoadLeadData::class]);

        $this->client->xmlHttpRequest(
            Request::METHOD_GET,
            '/s/contacts/view/1?returnTo=form_results&formId=12&formPage=2'
        );

        $response = json_decode((string) $this->client->getResponse()->getContent(), true);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('/s/forms/results/12/2', (string) $response['newContent']);
    }

    /**
     * @param array<string, int|null> $scores
     * @param array<string, int>      $expectedScores
     * @param array<string>           $positiveLabels
     */
    #[DataProvider('pointsCardProvider')]
    public function testPointsCardShowsAllGroupsAndOnlyPositiveDistribution(array $scores, array $expectedScores, array $positiveLabels): void
    {
        $contact = $this->createContact('points@example.com');
        $contact->setPoints(85);
        $this->em->persist($contact);

        foreach ($scores as $name => $value) {
            $group = new Group();
            $group->setName($name);
            $this->em->persist($group);

            if (null !== $value) {
                $score = new GroupContactScore();
                $score->setContact($contact);
                $score->setGroup($group);
                $score->setScore($value);
                $this->em->persist($score);
            }
        }

        $this->em->flush();
        $this->em->clear();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts/view/'.$contact->getId());
        $this->assertResponseIsSuccessful();

        $card = $crawler->filter('.points-panel .benchmark-card');
        $this->assertCount(1, $card);
        $this->assertSame('85', $card->filter('.benchmark-card__value')->text());

        $actualScores = [];
        foreach ($card->filter('.benchmark-card__row') as $node) {
            $row = new Crawler($node);
            $actualScores[$row->filter('.benchmark-card__name')->text()] = (int) $row->filter('.benchmark-card__number')->text();
        }
        $this->assertSame($expectedScores, $actualScores);
        $this->assertCount(count($positiveLabels), $card->filter('.partition-bar__segment'));

        $actualLabels = $card->filter('.partition-bar__segment')->each(
            static fn (Crawler $segment): string => $segment->attr('data-bs-title')
        );
        $this->assertSame($positiveLabels, $actualLabels);

        if ([] === $scores) {
            $this->assertCount(0, $card->filter('.benchmark-card__meter'));

            return;
        }

        $label = $this->getService(TranslatorInterface::class)->trans('mautic.lead.points.active_groups', [
            '%active%' => count($positiveLabels),
            '%total%'  => count($scores),
        ]);
        $this->assertSame($label, $card->filter('.benchmark-card__meter')->attr('aria-label'));
    }

    /**
     * @return iterable<string, array{array<string, int|null>, array<string, int>, list<string>}>
     */
    public static function pointsCardProvider(): iterable
    {
        yield 'no groups' => [[], [], []];
        yield 'positive, missing, zero and negative scores' => [
            ['Negative' => -35, 'Missing' => null, 'Primary "A" & B' => 340, 'Zero' => 0, 'Secondary' => 120],
            ['Primary "A" & B' => 340, 'Secondary' => 120, 'Missing' => 0, 'Zero' => 0, 'Negative' => -35],
            ['Primary "A" & B: 340', 'Secondary: 120'],
        ];
        yield 'no positive scores' => [
            ['Negative' => -35, 'Zero' => 0],
            ['Zero' => 0, 'Negative' => -35],
            [],
        ];
    }

    public function testContactGroupPointsEdit(): void
    {
        $contact = $this->createContact('test-contact@example.com');

        $groupA = new Group();
        $groupA->setName('Group A');
        $groupB = new Group();
        $groupB->setName('Group B');
        $groupC = new Group();
        $groupC->setName('Group C');
        $this->em->persist($groupA);
        $this->em->persist($groupB);
        $this->em->persist($groupC);
        $this->em->flush();

        $scoresMap = [
            $groupA->getId() => 1,
            $groupB->getId() => 5,
        ];

        $uri = "/s/contacts/contactGroupPoints/{$contact->getId()}";
        $this->client->xmlHttpRequest('GET', $uri);
        $this->assertResponseIsSuccessful();
        $response = $this->client->getResponse();

        // Get the form HTML element out of the response, fill it in and submit.
        $responseData = json_decode($response->getContent(), true);
        $crawler      = new Crawler($responseData['newContent'], $this->client->getInternalRequest()->getUri());
        $form         = $crawler->filterXPath('//form[@name="contact_group_points"]')->form();
        $groupAKey    = ContactGroupPointsType::getFieldKey($groupA->getId());
        $groupBKey    = ContactGroupPointsType::getFieldKey($groupB->getId());
        $form->setValues(
            [
                "contact_group_points[{$groupAKey}]" => $scoresMap[$groupA->getId()],
                "contact_group_points[{$groupBKey}]" => $scoresMap[$groupB->getId()],
            ]
        );

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest($form->getMethod(), $form->getUri(), $form->getPhpValues());
        $this->assertResponseIsSuccessful();
        $this->client->getResponse();

        $scores = $contact->getGroupScores();
        $this->assertCount(2, $scores);
        foreach ($scores as $score) {
            $this->assertEquals($scoresMap[$score->getGroup()->getId()], $score->getScore());
        }

        $logs = $this->getService(PointsChangeLogRepository::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(2, $logs);
        foreach ($logs as $log) {
            $this->assertEquals($scoresMap[$log->getGroup()->getId()], $log->getDelta());
        }
    }

    public function testMultipleCompanyFeature(): void
    {
        $crawler     = $this->client->request(Request::METHOD_GET, 's/contacts/new/');
        $multiple    = $crawler->filterXPath('//*[@id="lead_companies"]')->attr('multiple');
        $this->assertSame('multiple', $multiple);
    }

    public function testCompanyMergeList(): void
    {
        $companyA = new Company();
        $companyA->setName('Company A');

        $this->em->persist($companyA);

        $companyB = new Company();
        $companyB->setName('Company B');

        $this->em->persist($companyB);

        $this->em->flush();

        $this->client->request(Request::METHOD_GET, '/s/companies/merge/'.$companyA->getId());
        $response = $this->client->getResponse();

        self::assertResponseIsSuccessful();

        $content = $response->getContent();

        $this->assertStringContainsString('Company B', (string) $content);
        $this->assertStringNotContainsString('Company A', (string) $content);
    }

    public function testBatchDncIsNotUpdatingLeadEntities(): void
    {
        $contact = new Lead();
        $contact->setEmail('john@doe.email');
        $this->em->persist($contact);
        $this->em->flush();
        $this->em->clear();

        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/contacts/batchDnc');
        self::assertResponseIsSuccessful();
        $crawler = new Crawler(json_decode($this->client->getResponse()->getContent(), true)['newContent'], $this->client->getInternalRequest()->getUri());
        $form    = $crawler->selectButton('Save')->form();
        $form->setValues(
            [
                'lead_batch_dnc[reason]' => 'Test Reason',
                'lead_batch_dnc[ids]'    => json_encode([$contact->getId()]),
            ]
        );
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $clientResponse = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $clientResponse->getStatusCode(), $clientResponse->getContent());
        $this->assertStringContainsString('1 contact affected', (string) $clientResponse->getContent());

        $dncRepository = $this->getService(DoNotContactRepository::class);

        $contactRepository = $this->getService(LeadRepository::class);

        $dnc = $dncRepository->findOneBy(['lead' => $contact]);
        $this->assertInstanceOf(DoNotContact::class, $dnc);

        $fetchedContact = $contactRepository->find($contact->getId());
        $this->assertInstanceOf(Lead::class, $fetchedContact);

        // Ensure the DNC recored was created.
        $this->assertSame(DoNotContact::MANUAL, $dnc->getReason());
        $this->assertSame('Test Reason', $dnc->getComments());
        $this->assertSame($contact->getId(), $dnc->getLead()->getId());

        // Ensure the dateModified is still empty. Meaning the lead record was not updated which is correct.
        $this->assertNotInstanceOf(\DateTimeInterface::class, $fetchedContact->getDateModified());
    }

    public function testAuditLogBatchExportContact(): void
    {
        $this->loadFixtures([LoadLeadData::class]);

        $this->client->request(Request::METHOD_GET, '/s/contacts/batchExport?filetype=xlsx');
        $content = $this->client->getInternalResponse()->getContent();

        $this->assertResponseIsSuccessful();
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $this->client->getInternalResponse()->getHeader('content-type'));
        $this->assertGreaterThan(10000, strlen($content), $content);

        /** @var AuditLog $auditLog */
        $auditLog = $this->getService(AuditLogRepository::class)->findOneBy([
            'object' => 'ContactExports',
            'bundle' => 'lead',
            'userId' => 1,
            'action' => 'create',
        ]);
        $this->assertNotNull($auditLog);
        $this->assertArrayHasKey('args', $auditLog->getDetails(), json_encode($auditLog, JSON_PRETTY_PRINT));
        $this->assertSame([
            'start'  => 0,
            'limit'  => 200,
            'filter' => [
                'string' => '',
                'force'  => ' !is:anonymous',
            ],
            'orderBy'        => 'l.last_active, l.id',
            'orderByDir'     => 'DESC',
            'withTotalCount' => true,
        ], $auditLog->getDetails()['args']);
    }

    public function testCampaignMembershipOnContactListing(): void
    {
        // Setup campaigns
        $campaignOne = new Campaign();
        $campaignOne->setName('Test Campaign One');
        $this->em->persist($campaignOne);

        $campaignTwo = new Campaign();
        $campaignTwo->setName('Test Campaign Two');
        $this->em->persist($campaignTwo);

        // Setup leads
        // Lead in Campaign One only
        $leadOne = $this->createContact('test.user1@example.com');
        $this->addContactToCampaign($leadOne, $campaignOne);

        // Lead in Campaign Two only
        $leadTwo = $this->createContact('test.user2@example.com');
        $this->addContactToCampaign($leadTwo, $campaignTwo);

        // Lead in both Campaign One and Campaign Two
        $leadThree = $this->createContact('test.user3@example.com');
        $this->addContactToCampaign($leadThree, $campaignOne);
        $this->addContactToCampaign($leadThree, $campaignTwo);

        // Lead not in any campaign
        $leadFour = $this->createContact('test.user4@example.com');

        // Lead in Campaign One, but manually removed
        $leadFive = $this->createContact('test.user5@example.com');
        $this->addContactToCampaign($leadFive, $campaignOne, true); // Manually removed

        // Flush and clear for fresh state
        $this->em->flush();
        $this->em->clear();

        // Scenario 1: Basic filtering - Campaign One
        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts?search=campaign:'.$campaignOne->getId());
        $this->assertResponseIsSuccessful();
        $leadsTableRows = $crawler->filterXPath("//table[@id='leadTable']//tbody//tr");
        $this->assertCount(2, $leadsTableRows, 'Should find leadOne and leadThree in Campaign One search.');
        $this->assertStringContainsString($leadOne->getEmail(), $crawler->html());
        $this->assertStringContainsString($leadThree->getEmail(), $crawler->html());
        $this->assertStringNotContainsString($leadTwo->getEmail(), $crawler->html());
        $this->assertStringNotContainsString($leadFour->getEmail(), $crawler->html());
        $this->assertStringNotContainsString($leadFive->getEmail(), $crawler->html());

        // Scenario 2: Basic filtering - Campaign Two
        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts?search=campaign:'.$campaignTwo->getId());
        $this->assertResponseIsSuccessful();
        $leadsTableRows = $crawler->filterXPath("//table[@id='leadTable']//tbody//tr");
        $this->assertCount(2, $leadsTableRows, 'Should find leadTwo and leadThree in Campaign Two search.');
        $this->assertStringContainsString($leadTwo->getEmail(), $crawler->html());
        $this->assertStringContainsString($leadThree->getEmail(), $crawler->html());
        $this->assertStringNotContainsString($leadOne->getEmail(), $crawler->html());
        $this->assertStringNotContainsString($leadFour->getEmail(), $crawler->html());
        $this->assertStringNotContainsString($leadFive->getEmail(), $crawler->html());

        // Scenario 3: Contact not in any campaign (should not appear in any campaign search)
        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts?search=campaign:'.$campaignOne->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString($leadFour->getEmail(), $crawler->html(), 'LeadFour should not appear in Campaign One search.');

        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts?search=campaign:'.$campaignTwo->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString($leadFour->getEmail(), $crawler->html(), 'LeadFour should not appear in Campaign Two search.');

        // Scenario 4: Manually removed contact (should not appear in search)
        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts?search=campaign:'.$campaignOne->getId());
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString($leadFive->getEmail(), $crawler->html(), 'LeadFive (manually removed) should not appear in Campaign One search.');

        // Scenario 5: Non-existent campaign ID
        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts?search=campaign:9999');
        $this->assertResponseIsSuccessful();
        $leadsTableRows = $crawler->filterXPath("//table[@id='leadTable']//tbody//tr");
        $this->assertCount(0, $leadsTableRows, 'Should find 0 results for a non-existent campaign ID.');

        // Scenario 6: Invalid campaign ID format
        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts?search=campaign:abc');
        $this->assertResponseIsSuccessful();
        $leadsTableRows = $crawler->filterXPath("//table[@id='leadTable']//tbody//tr");
        $this->assertCount(0, $leadsTableRows, 'Should find 0 results for an invalid campaign ID format.');
    }
}
