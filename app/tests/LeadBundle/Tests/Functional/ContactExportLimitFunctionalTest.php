<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ContactExportLimitFunctionalTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams['contact_export_limit'] = 2;
        parent::setUp();
    }

    public function testExportLimitExceeded(): void
    {
        $this->createContacts();

        // Request the export
        $this->client->request(Request::METHOD_GET, '/s/contacts/batchExport?filetype=csv');
        $clientResponse = $this->client->getResponse();

        // Assert response code is 400 (Bad Request)
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        // Decode the JSON response
        $responseData = json_decode($clientResponse->getContent(), true);

        // Assert the response structure and content
        $this->assertStringContainsString('Export limit exceeded', (string) $responseData['message']);
        $this->assertStringContainsString(
            '2 contacts',
            // the limit we set
            (string) $responseData['message']
        );
        $this->assertStringContainsString('Export limit exceeded', (string) $responseData['flashes']);
        $this->assertStringContainsString(
            '2 contacts',
            // the limit we set
            (string) $responseData['flashes']
        );
    }

    public function testExportWithinLimitCountsOnlySelectedContacts(): void
    {
        $ids = array_slice($this->createContacts(), 0, 2);

        $this->client->request(Request::METHOD_GET, '/s/contacts/batchExport?filetype=csv&ids='.urlencode(json_encode($ids)));

        self::assertResponseIsSuccessful();
    }

    /**
     * @return list<int>
     */
    private function createContacts(): array
    {
        $contactModel = self::getContainer()->get(LeadModel::class);
        $ids          = [];
        for ($i = 0; $i < 3; ++$i) {
            $contact = new Lead();
            $contact->setFirstname("Test{$i}");
            $contact->setLastname("Contact{$i}");
            $contact->setEmail("test{$i}@test.com");
            $contactModel->saveEntity($contact);
            $ids[] = $contact->getId();
        }

        return $ids;
    }
}
