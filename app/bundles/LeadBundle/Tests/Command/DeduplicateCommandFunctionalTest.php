<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Command;

use Doctrine\DBAL\Query\Expression\CompositeExpression;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Command\DeduplicateCommand;
use Mautic\LeadBundle\Deduplicate\ContactDeduper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use Symfony\Component\Console\Command\Command;

final class DeduplicateCommandFunctionalTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        if ('testDeduplicateCommandWithAnotherUniqueFieldAndAnd' === $this->name()) {
            $this->configParams['contact_unique_identifiers_operator'] = CompositeExpression::TYPE_AND;
        }

        parent::setUp();
    }

    public function testDeduplicateCommandWithUniqueEmail(): void
    {
        $contactRepository = $this->em->getRepository(Lead::class);

        /** @var ContactDeduper $contactDeduper */
        $contactDeduper = self::getContainer()->get(ContactDeduper::class);

        $this->assertSame(0, $contactRepository->count([]), 'Some contacts were forgotten to remove from other tests');

        $this->saveContact('john@doe.email'); // 1
        $this->saveContact('john@doe.email'); // 1
        $this->saveContact('john@doe.email'); // 1
        $this->saveContact('john@doe.email'); // 1
        $this->saveContact('anna@munic.email'); // 2
        $this->saveContact('anna@munic.email'); // 2
        $this->saveContact('jane@gabriel.email'); // 3

        $this->em->flush();

        $this->assertSame(7, $contactRepository->count([]));

        $this->assertSame(2, $contactDeduper->countDuplicatedContacts(array_keys($contactDeduper->getUniqueFields('lead'))), 'The deduper should see and process only 2 duplicated contacts. The third is unique.');

        $output = $this->testSymfonyCommand(DeduplicateCommand::NAME);

        $this->assertSame(Command::SUCCESS, $output->getStatusCode(), $output->getDisplay());
        $this->assertSame(3, $contactRepository->count([]), $output->getDisplay());
    }

    public function testDeduplicateCommandSucceedsWithoutDuplicates(): void
    {
        $this->saveContact('john@doe.email');
        $this->em->flush();

        $output = $this->testSymfonyCommand(DeduplicateCommand::NAME);

        $this->assertSame(Command::SUCCESS, $output->getStatusCode());
        $this->assertStringContainsString('No contacts to deduplicate.', $output->getDisplay());
    }

    public function testDeduplicateCommandWithAnotherUniqueFieldAndAnd(): void
    {
        $contactRepository = $this->em->getRepository(Lead::class);

        $fieldRepository = $this->em->getRepository(LeadField::class);

        $this->assertSame(0, $contactRepository->count([]), 'Some contacts were forgotten to remove from other tests');

        $this->saveContact('john@doe.email', '111111111'); // 1
        $this->saveContact('john@doe.email', '111111111'); // 1
        $this->saveContact('john@doe.email', '222222222'); // 2
        $this->saveContact('john@doe.email', '222222222'); // 2
        $this->saveContact('anna@munic.email', '333333333'); // 3
        $this->saveContact('anna@munic.email', '333333333'); // 3
        $this->saveContact('jane@gabriel.email', '4444444444'); // 4
        $this->saveContact('jane.gabriel@gmail.com', '4444444444'); // 5

        $phoneField = $fieldRepository->findOneBy(['alias' => 'phone']);
        $this->assertInstanceOf(LeadField::class, $phoneField);
        $phoneField->setIsUniqueIdentifer(true);
        $phoneField->setLabel('Cell phone'); // Testing also field with more words.
        $this->em->persist($phoneField);

        $this->em->flush();

        $this->assertSame(8, $contactRepository->count([]));

        $output = $this->testSymfonyCommand(DeduplicateCommand::NAME);

        $this->assertSame(Command::SUCCESS, $output->getStatusCode(), $output->getDisplay());
        $this->assertSame(5, $contactRepository->count([]), $output->getDisplay());
    }

    public function testDeduplicateCommandWithAnotherUniqueFieldAndOr(): void
    {
        $contactRepository = $this->em->getRepository(Lead::class);

        $fieldRepository = $this->em->getRepository(LeadField::class);

        $this->assertSame(0, $contactRepository->count([]), 'Some contacts were forgotten to remove from other tests');

        $this->saveContact('john@doe.email', '111111111'); // 1
        $this->saveContact('john@doe.email', '111111111'); // 1
        $this->saveContact('john@doe.email', '222222222'); // 1
        $this->saveContact('john@doe.email', '222222222'); // 1
        $this->saveContact('anna@munic.email', '333333333'); // 2
        $this->saveContact('anna@munic.email', '333333333'); // 2
        $this->saveContact('jane@gabriel.email', '4444444444'); // 3
        $this->saveContact('jane.gabriel@gmail.com', '4444444444'); // 3

        $phoneField = $fieldRepository->findOneBy(['alias' => 'phone']);
        $this->assertInstanceOf(LeadField::class, $phoneField);
        $phoneField->setIsUniqueIdentifer(true);
        $phoneField->setLabel('Cell phone'); // Testing also field with more words.
        $this->em->persist($phoneField);

        $this->em->flush();

        $this->assertSame(8, $contactRepository->count([]));

        $output = $this->testSymfonyCommand(DeduplicateCommand::NAME);

        $this->assertSame(Command::SUCCESS, $output->getStatusCode(), $output->getDisplay());
        $this->assertSame(3, $contactRepository->count([]), $output->getDisplay());
    }

    /**
     * A row that points to a contact makes the database reject the delete of this contact, so its merge fails.
     */
    public function testDeduplicateCommandFailsWhenOneOfItsProcessesFails(): void
    {
        $contactRepository = $this->em->getRepository(Lead::class);
        $contactIds        = [];

        foreach (['john@doe.email', 'john@doe.email', 'anna@munic.email', 'anna@munic.email'] as $email) {
            $contact = $this->saveContact($email);
            $this->em->flush();
            $contactIds[$email][] = $contact->getId();
        }

        $contactTable   = $this->em->getClassMetadata(Lead::class)->getTableName();
        $referenceTable = $contactTable.'_reference';

        $this->connection->executeStatement("CREATE TABLE {$referenceTable} (lead_id BIGINT UNSIGNED NOT NULL, FOREIGN KEY (lead_id) REFERENCES {$contactTable} (id)) ENGINE=InnoDB");

        try {
            foreach ($contactIds['john@doe.email'] as $contactId) {
                $this->connection->insert($referenceTable, ['lead_id' => $contactId]);
            }

            $output = $this->testSymfonyCommand(DeduplicateCommand::NAME, ['--batch' => 1]);

            $this->assertSame(2, $contactRepository->count(['email' => 'john@doe.email']), $output->getDisplay());
            $this->assertSame(1, $contactRepository->count(['email' => 'anna@munic.email']), $output->getDisplay());
            $this->assertSame(Command::FAILURE, $output->getStatusCode());
            $this->assertStringContainsString('1 of 2 processes failed.', $output->getDisplay());
        } finally {
            $this->connection->executeStatement("DROP TABLE {$referenceTable}");
        }
    }

    private function saveContact(string $email, ?string $phone = null): Lead
    {
        $contact = new Lead();
        $contact->setEmail($email);
        $contact->setPhone($phone);
        $contact->setDateIdentified(new \DateTime());

        $this->em->persist($contact);

        return $contact;
    }
}
