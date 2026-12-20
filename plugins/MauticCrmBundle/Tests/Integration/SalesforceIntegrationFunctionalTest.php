<?php

declare(strict_types=1);

namespace MauticPlugin\MauticCrmBundle\Tests\Integration;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MauticCrmBundle\Integration\SalesforceIntegration;

final class SalesforceIntegrationFunctionalTest extends MauticMysqlTestCase
{
    public function testCleanupFromSyncSavesContactCustomField(): void
    {
        $contact = new Lead();
        $contact->setFirstname('John');
        $this->em->persist($contact);
        $this->em->flush();
        $this->em->clear();

        // the same way the sync loads contacts
        $syncedContact = $this->em->getReference(Lead::class, $contact->getId());
        $this->assertInstanceOf(Lead::class, $syncedContact);
        $syncedContact->addUpdatedField('firstname', 'Jane');
        $syncedContact->addUpdatedField('fax', '123456789');

        $this->cleanupFromSync([$syncedContact]);
        $this->assertFalse($this->em->contains($syncedContact));
        $this->em->clear();

        $reloadedContact = $this->getService(LeadModel::class)->getEntity($contact->getId());
        $this->assertInstanceOf(Lead::class, $reloadedContact);
        $this->assertSame('Jane', $reloadedContact->getFirstname());
        $this->assertSame('123456789', $reloadedContact->getFieldValue('fax'));
    }

    public function testCleanupFromSyncSavesCompanyCustomField(): void
    {
        $company = new Company();
        $company->setName('Acme');
        $this->em->persist($company);
        $this->em->flush();
        $this->em->clear();

        $syncedCompany = $this->em->getReference(Company::class, $company->getId());
        $this->assertInstanceOf(Company::class, $syncedCompany);
        $syncedCompany->addUpdatedField('companyname', 'Acme Inc');
        $syncedCompany->addUpdatedField('companyfax', '987654321');

        $this->cleanupFromSync([$syncedCompany]);
        $this->assertFalse($this->em->contains($syncedCompany));
        $this->em->clear();

        $reloadedCompany = $this->getService(CompanyModel::class)->getEntity($company->getId());
        $this->assertInstanceOf(Company::class, $reloadedCompany);
        $this->assertSame('Acme Inc', $reloadedCompany->getName());
        $this->assertSame('987654321', $reloadedCompany->getFieldValue('companyfax'));
    }

    /**
     * @param Lead[]|Company[] $entitiesToSync
     */
    private function cleanupFromSync(array $entitiesToSync): void
    {
        $salesforceIntegration = $this->getService(SalesforceIntegration::class);

        $cleanupFromSync = new \ReflectionMethod($salesforceIntegration, 'cleanupFromSync');
        $cleanupFromSync->invokeArgs($salesforceIntegration, [&$entitiesToSync]);

        $this->assertSame([], $entitiesToSync);
    }
}
