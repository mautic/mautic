<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Helper\CsvHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Import;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Model\ImportModel;
use Mautic\LeadBundle\Model\TagModel;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Security\UserTokenSetter;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ImportControllerFunctionalTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    private string $csvFile;

    protected function beforeTearDown(): void
    {
        if (isset($this->csvFile) && file_exists($this->csvFile)) {
            unlink($this->csvFile);
        }
    }

    public function testScheduleImport(): void
    {
        $this->generateSmallCSV();
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);
        $tagName = 'tag1';
        $tag     = $this->createTag($tagName);

        // Show mapping page.
        $crawler      = $this->client->request(Request::METHOD_GET, '/s/contacts/import/new');
        $uploadButton = $crawler->selectButton('Upload');
        $form         = $uploadButton->form();
        $form->setValues([
            'lead_import[file]'       => $this->csvFile,
            'lead_import[batchlimit]' => 100,
            'lead_import[delimiter]'  => ',',
            'lead_import[enclosure]'  => '"',
            'lead_import[escape]'     => '\\',
        ]);
        $html = $this->client->submit($form);

        $this->assertStringContainsString('Match the columns from the imported file to Mautic\'s contact fields.', $html->text(null, false));

        $importButton = $html->selectButton('Import');
        $importForm   = $importButton->form();
        $importForm->setValues([
            'lead_field_import[tags]' => [$tag->getId()],
        ]);
        $this->client->submit($importForm);

        $importData = $this->em->getRepository(Import::class)->findOneBy(['object' => 'lead']);
        $this->assertInstanceOf(Import::class, $importData);
        $importProperty = $importData->getProperties();
        $this->assertSame([$tagName], $importProperty['defaults']['tags']);
    }

    /**
     * Returns what follows the last row of the CSV, for a file with and without a final line break.
     *
     * @return iterable<string, array{string}>
     */
    public static function dataFinalLineEnding(): iterable
    {
        yield 'no final line break' => [''];
        yield 'final line break' => ["\n"];
    }

    /**
     * A background import that its limit stops one row before the end of the file is delayed, and the next run imports that row.
     */
    #[DataProvider('dataFinalLineEnding')]
    public function testLimitedImportWithOneRowLeftIsDelayedAndTheNextRunImportsIt(string $finalLineEnding): void
    {
        $importId = $this->queueBackgroundImport($this->buildContactsCsv(11, $finalLineEnding));

        $this->assertSame(Import::DELAYED, $this->runImportWithLimit($importId, 10)->getStatus());
        $this->assertSame(10, $this->em->getRepository(Lead::class)->count([]));

        $this->assertSame(Import::IMPORTED, $this->runImportWithLimit($importId, 10)->getStatus());
        $this->assertSame(11, $this->em->getRepository(Lead::class)->count([]));
    }

    /**
     * A background import that its limit stops on the last row of the file ends imported in that run, and the empty line after a final line break does not need another run.
     */
    #[DataProvider('dataFinalLineEnding')]
    public function testLimitedImportStoppedOnTheLastRowIsImportedInOneRun(string $finalLineEnding): void
    {
        $importId = $this->queueBackgroundImport($this->buildContactsCsv(10, $finalLineEnding));

        $this->assertSame(Import::IMPORTED, $this->runImportWithLimit($importId, 10)->getStatus());
        $this->assertSame(10, $this->em->getRepository(Lead::class)->count([]));
    }

    /**
     * @return mixed[]
     */
    public static function dataImportCSV(): iterable
    {
        yield [false, '4 lines were processed, 3 items created, 0 items updated, 1 items ignored'];
        yield [true,  '4 lines were processed, 2 items created, 1 items updated, 1 items ignored'];
    }

    #[DataProvider('dataImportCSV')]
    public function testImportCSV(bool $createLead, string $expectedOutput): void
    {
        $this->generateSmallCSV();

        if ($createLead) {
            $this->createLead('john1@doe.email');
        }

        // Create custom fields
        $this->createField('text', 'file');
        $stateProperties = [
            'list' => [
                ['label' => 'MH', 'value' => 'MH'],
                ['label' => 'MP', 'value' => 'MP'],
            ],
        ];
        $this->createField('select', 'state_from', $stateProperties);

        // Create import entity
        $import = $this->createCsvContactImport();

        // Execute import
        $output = $this->createAndExecuteImport($import);
        $this->assertStringContainsString($expectedOutput, $output->getDisplay());

        /** @var LeadRepository $leadRepository */
        $leadRepository = $this->em->getRepository(Lead::class);
        $leadCount      = $leadRepository->count(['firstname' => 'John']);
        $this->assertSame(3, $leadCount);

        if ($createLead) {
            $lead       = $leadRepository->findOneBy(['email' => 'john1@doe.email']);
            $fieldValue = $lead ? $lead->getFieldValue('state_from') : null;

            // Assert that existing leads are not updated by import
            $this->assertNull($fieldValue, 'Existing lead should not be updated with state_from value.');
        }
    }

    public function testImportWithSpecialCharacterTag(): void
    {
        $this->generateSmallCSV();
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->client->loginUser($user, 'mautic');

        $tagRepository  = $this->em->getRepository(Tag::class);
        $tagCountBefore = $tagRepository->count([]);

        $tagName = 'R&R';
        $tag     = $this->createTag($tagName);

        $crawler      = $this->client->request(Request::METHOD_GET, '/s/contacts/import/new');
        $uploadButton = $crawler->selectButton('Upload');
        $form         = $uploadButton->form();
        $form->setValues([
            'lead_import[file]'       => $this->csvFile,
            'lead_import[batchlimit]' => 100,
            'lead_import[delimiter]'  => ',',
            'lead_import[enclosure]'  => '"',
            'lead_import[escape]'     => '\\',
        ]);
        $html = $this->client->submit($form);

        $importButton = $html->selectButton('Import');
        $importForm   = $importButton->form();
        $importForm->setValues(['lead_field_import[tags]' => [$tag->getId()]]);
        $this->client->submit($importForm);

        $import = $this->em->getRepository(Import::class)->findOneBy(['object' => 'lead']);
        $output = $this->testSymfonyCommand('mautic:import', [
            '-e'      => 'dev',
            '--id'    => $import->getId(),
            '--limit' => 10000,
        ]);

        $this->assertStringContainsString('4 lines were processed, 3 items created, 0 items updated, 1 items ignored', $output->getDisplay());

        $leadRepository = $this->em->getRepository(Lead::class);
        $leads          = $leadRepository->findBy(['firstname' => 'John']);
        $this->assertCount(3, $leads);

        foreach ($leads as $lead) {
            $leadTags = $lead->getTags();
            $this->assertCount(1, $leadTags);
            $this->assertSame($tagName, $leadTags->first()->getTag());
        }

        $tagCountAfter = $tagRepository->count([]);
        $this->assertSame($tagCountBefore + 1, $tagCountAfter);
        $this->assertInstanceOf(Tag::class, $tagRepository->findOneBy(['tag' => $tagName]));
    }

    /**
     * @return mixed[]
     */
    public static function dataImportWithInvalidDates(): iterable
    {
        yield [false, '7 lines were processed, 2 items created, 0 items updated, 5 items ignored'];
        yield [true,  '7 lines were processed, 1 items created, 1 items updated, 5 items ignored'];
    }

    #[DataProvider('dataImportWithInvalidDates')]
    public function testImportWithInvalidDates(bool $createLead, string $expectedOutput): void
    {
        $this->generateSmallCSV([
            ['file', 'email', 'firstname', 'lastname', 'state_from', 'birth_date'],
            ['test1.pdf', 'john1@doe.email', 'John', 'Doe1', 'MP', '2025-08-01 09:05:59'],
            ['test2.pdf', 'john2@doe.email', 'John', 'Doe2', 'MP', '2025-07-22 09:05:59'],
            ['test3.pdf', 'john3@doe.email', 'John', 'Doe3', 'MP', '01-08-2025'],
            ['test4.pdf', 'john4@doe.email', 'John', 'Doe4', 'MP', '2025/08/01'],
            ['test5.pdf', 'john5@doe.email', 'John', 'Doe5', 'MP', '2025/08/01 09:05:59'],
            ['test6.pdf', 'john6@doe.email', 'John', 'Doe6', 'MP', '2025'],
        ]);

        if ($createLead) {
            $this->createLead('john1@doe.email');
        }

        // Setup fields
        $this->createField('text', 'file');
        $this->createField('select', 'state_from', [
            'list' => [
                ['label' => 'MH', 'value' => 'MH'],
                ['label' => 'MP', 'value' => 'MP'],
            ],
        ]);
        $this->createField('datetime', 'birth_date');

        // Run import
        $import = $this->createCsvContactImport();
        $output = $this->createAndExecuteImport($import);

        $this->assertStringContainsString($expectedOutput, $output->getDisplay());

        /** @var LeadRepository $leadRepository */
        $leadRepository = $this->em->getRepository(Lead::class);
        $leadCount      = $leadRepository->count(['firstname' => 'John']);
        $this->assertSame(2, $leadCount);

        // Recheck import entity for ignored count
        $importEntity = $this->em->getRepository(Import::class)->find($import->getId());
        $this->assertSame(5, $importEntity->getIgnoredCount());
    }

    public function testImportWithOwnerUsername(): void
    {
        $invalidOwner = 'invalid_owner';
        $this->generateSmallCSV([
            ['email', 'firstname', 'lastname', 'ownerusername'],
            ['john1@doe.email', 'John', 'Doe1'],
            ['john2@doe.email', 'John', 'Doe2', $invalidOwner],
        ]);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts/import/new');
        $this->assertResponseIsSuccessful();

        $uploadButton = $crawler->selectButton('Upload');
        $form         = $uploadButton->form();
        $form->setValues([
            'lead_import[file]'       => $this->csvFile,
            'lead_import[batchlimit]' => 100,
            'lead_import[delimiter]'  => ',',
            'lead_import[enclosure]'  => '"',
            'lead_import[escape]'     => '\\',
        ]);
        $html = $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $this->assertStringContainsString(
            'Match the columns from the imported file to Mautic\'s contact fields.',
            $html->text(null, false)
        );

        $importButton = $html->selectButton('Import in browser');
        $importForm   = $importButton->form();

        $this->client->submit($importForm);
        $this->assertResponseIsSuccessful();

        // Check the status
        $this->client->request(Request::METHOD_GET, '/s/contacts/import/new?importbatch=1');
        $this->assertResponseIsSuccessful();

        $this->assertSelectorExists('.alert.alert-danger a.text-danger');
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $this->assertInstanceOf(TranslatorInterface::class, $translator);

        $this->assertSelectorTextContains(
            '.alert.alert-danger a.text-danger',
            $translator->trans('mautic.user.exception.user.not_found', ['%identifier%' => $invalidOwner])
        );
    }

    public function testImportWithValidOwnerUsername(): void
    {
        $ownerIdentifier = 'admin';
        $this->generateSmallCSV([
            ['email', 'firstname', 'lastname', 'ownerusername'],
            ['john1@doe.email', 'John', 'Doe1', $ownerIdentifier],
            ['john2@doe.email', 'John', 'Doe2', $ownerIdentifier],
        ]);

        $import = $this->createCsvContactImport(
            ['email' => 'email', 'firstname' => 'firstname', 'lastname' => 'lastname', 'ownerusername' => 'ownerusername'],
            ['email', 'firstname', 'lastname', 'ownerusername']
        );

        $output = $this->createAndExecuteImport($import);
        $this->assertStringContainsString('2 items created', $output->getDisplay());

        /** @var LeadRepository $leadRepository */
        $leadRepository = $this->em->getRepository(Lead::class);
        $lead           = $leadRepository->findOneBy(['email' => 'john1@doe.email']);

        $this->assertInstanceOf(Lead::class, $lead);
        $this->assertInstanceOf(User::class, $lead->getOwner());
        $this->assertSame($ownerIdentifier, $lead->getOwner()->getUsername());
    }

    public function testImportCommandSkipsABrowserImportBetweenBatches(): void
    {
        $this->startBrowserImportInBatchesOfTwo();
        $this->requestNextImportBatch();

        $this->testSymfonyCommand('mautic:import');

        $this->assertImportInsertedCountAndStatus(2, Import::MANUAL);
    }

    public function testImportWithInvalidOwnerUsernameViaCli(): void
    {
        $invalidOwner = 'invalid_owner';
        $this->generateSmallCSV([
            ['email', 'firstname', 'lastname', 'ownerusername'],
            ['john1@doe.email', 'John', 'Doe1', 'admin'],
            ['john2@doe.email', 'John', 'Doe2', $invalidOwner],
        ]);

        $import = $this->createCsvContactImport(
            ['email' => 'email', 'firstname' => 'firstname', 'lastname' => 'lastname', 'ownerusername' => 'ownerusername'],
            ['email', 'firstname', 'lastname', 'ownerusername']
        );

        $output = $this->createAndExecuteImport($import);
        $this->assertStringContainsString('2 items ignored', $output->getDisplay());

        $importEntity = $this->em->getRepository(Import::class)->find($import->getId());
        $this->assertInstanceOf(Import::class, $importEntity);
        $this->assertSame(1, $importEntity->getInsertedCount());
        $this->assertSame(2, $importEntity->getIgnoredCount());

        /** @var LeadRepository $leadRepository */
        $leadRepository = $this->em->getRepository(Lead::class);
        $validLead      = $leadRepository->findOneBy(['email' => 'john1@doe.email']);

        $this->assertInstanceOf(Lead::class, $validLead);
        $this->assertInstanceOf(User::class, $validLead->getOwner());
        $this->assertSame('admin', $validLead->getOwner()->getUsername());
    }

    public function testBrowserImportRunsOneBatchPerRequest(): void
    {
        $this->startBrowserImportInBatchesOfTwo();

        $this->requestNextImportBatch();
        $this->assertImportInsertedCountAndStatus(2, Import::MANUAL);

        $this->requestNextImportBatch();
        $this->assertImportInsertedCountAndStatus(4, Import::MANUAL);

        $this->requestNextImportBatch();
        $this->assertImportInsertedCountAndStatus(5, Import::IMPORTED);
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function createField(string $type, string $alias, array $properties = []): void
    {
        $field = new LeadField();
        $field->setType($type);
        $field->setObject('lead');
        $field->setAlias($alias);
        $field->setName($alias);
        $field->setProperties($properties);

        /** @var FieldModel $fieldModel */
        $fieldModel = self::getContainer()->get(FieldModel::class);
        $fieldModel->saveEntity($field);
    }

    /**
     * @param array<string, string> $fields
     * @param array<int, string>    $headers
     */
    private function createCsvContactImport(
        array $fields = [
            'file'       => 'file',
            'email'      => 'email',
            'firstname'  => 'firstname',
            'lastname'   => 'lastname',
            'state_from' => 'state_from',
            'birth_date' => 'birth_date',
        ],
        array $headers = [
            'file',
            'email',
            'firstname',
            'lastname',
            'state_from',
            'birth_date',
        ],
    ): Import {
        $now    = new \DateTime();
        $import = new Import();
        $import->setIsPublished(true);
        $import->setDateAdded($now);
        $import->setCreatedBy(1);
        $import->setDir('/tmp');
        $import->setFile(basename($this->csvFile));
        $import->setOriginalFile(basename($this->csvFile));
        $import->setLineCount(3);
        $import->setStatus(1);
        $import->setObject('lead');

        $import->setProperties([
            'fields' => $fields,
            'parser' => [
                'escape'     => '\\',
                'delimiter'  => ',',
                'enclosure'  => '"',
                'batchlimit' => 100,
            ],
            'headers'  => $headers,
            'defaults' => [
                'list'  => null,
                'tags'  => ['tag1'],
                'owner' => null,
            ],
        ]);

        $this->getContainer()->get(UserTokenSetter::class)->setUser($import->getCreatedBy());
        /** @var ImportModel $importModel */
        $importModel = self::getContainer()->get(ImportModel::class);
        $importModel->saveEntity($import);

        return $import;
    }

    /**
     * @param array<int, array<int, string>>|null $csvRows
     */
    private function generateSmallCSV(?array $csvRows = null): void
    {
        $csvRows = $csvRows ?: [
            ['file', 'email', 'firstname', 'lastname', 'state_from'],
            ['test1.pdf', 'john1@doe.email', 'John', 'Doe1', 'MP'],
            ['test2.pdf', 'john2@doe.email', 'John', 'Doe2', 'MP'],
            ['test3.pdf', 'john3@doe.email', 'John', 'Doe3', 'MP'],
        ];

        $tmpFile = tempnam(sys_get_temp_dir(), 'mautic_import_test_').'.csv';
        $file    = fopen($tmpFile, 'wb');
        foreach ($csvRows as $line) {
            CsvHelper::putCsv($file, $line);
        }
        fclose($file);
        $this->csvFile = $tmpFile;
    }

    /**
     * Returns a CSV with an email header and the given number of contact rows, the last row followed by the given line ending.
     */
    private function buildContactsCsv(int $rowCount, string $finalLineEnding): string
    {
        $lines = ['email'];
        for ($row = 1; $row <= $rowCount; ++$row) {
            $lines[] = sprintf('contact%d@example.com', $row);
        }

        return implode("\n", $lines).$finalLineEnding;
    }

    /**
     * Uploads the CSV, queues it as a background import with its columns matched to contact fields, and returns the import ID.
     */
    private function queueBackgroundImport(string $csvContent): int
    {
        $this->csvFile = tempnam(sys_get_temp_dir(), 'mautic_import_test_').'.csv';
        file_put_contents($this->csvFile, $csvContent);

        $uploadForm = $this->client->request(Request::METHOD_GET, '/s/contacts/import/new')->selectButton('Upload')->form();
        $uploadForm->setValues([
            'lead_import[file]'       => $this->csvFile,
            'lead_import[batchlimit]' => 100,
            'lead_import[delimiter]'  => ',',
            'lead_import[enclosure]'  => '"',
            'lead_import[escape]'     => '\\',
        ]);
        $mappingPage = $this->client->submit($uploadForm);
        $this->client->submit($mappingPage->selectButton('Import in background')->form());

        $import = $this->em->getRepository(Import::class)->findOneBy(['object' => 'lead']);
        $this->assertInstanceOf(Import::class, $import);

        return (int) $import->getId();
    }

    /**
     * Runs the background import command on the import with the given row limit, and returns the import as saved.
     */
    private function runImportWithLimit(int $importId, int $limit): Import
    {
        $this->testSymfonyCommand('mautic:import', ['--id' => $importId, '--limit' => $limit]);
        $this->em->clear();

        $import = $this->em->getRepository(Import::class)->find($importId);
        $this->assertInstanceOf(Import::class, $import);

        return $import;
    }

    private function createAndExecuteImport(Import $import): CommandTester
    {
        $crawler      = $this->client->request(Request::METHOD_GET, '/s/contacts/import/new');
        $uploadButton = $crawler->selectButton('Upload');
        $form         = $uploadButton->form();
        $form->setValues([
            'lead_import[file]'       => $this->csvFile,
            'lead_import[batchlimit]' => 100,
            'lead_import[delimiter]'  => ',',
            'lead_import[enclosure]'  => '"',
            'lead_import[escape]'     => '\\',
        ]);
        $html = $this->client->submit($form);

        $this->assertStringContainsString('Match the columns from the imported file to Mautic\'s contact fields.', $html->text());

        return $this->testSymfonyCommand('mautic:import', [
            '-e'      => 'dev',
            '--id'    => $import->getId(),
            '--limit' => 10000,
        ]);
    }

    private function createTag(string $tagName): Tag
    {
        $tag = new Tag();
        $tag->setTag($tagName);

        /** @var TagModel $tagModel */
        $tagModel = self::getContainer()->get(TagModel::class);
        $tagModel->saveEntity($tag);

        return $tag;
    }

    private function createLead(?string $email = null): Lead
    {
        $lead = new Lead();
        if (!empty($email)) {
            $lead->setEmail($email);
        }
        $this->em->persist($lead);

        return $lead;
    }

    /**
     * Uploads a CSV of 5 contacts with a batch limit of 2 and starts importing it in the browser.
     */
    private function startBrowserImportInBatchesOfTwo(): void
    {
        $this->generateSmallCSV([
            ['email', 'firstname', 'lastname'],
            ['batch1@doe.email', 'John', 'Doe1'],
            ['batch2@doe.email', 'John', 'Doe2'],
            ['batch3@doe.email', 'John', 'Doe3'],
            ['batch4@doe.email', 'John', 'Doe4'],
            ['batch5@doe.email', 'John', 'Doe5'],
        ]);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/contacts/import/new');
        $form    = $crawler->selectButton('Upload')->form();
        $form->setValues([
            'lead_import[file]'       => $this->csvFile,
            'lead_import[batchlimit]' => 2,
            'lead_import[delimiter]'  => ',',
            'lead_import[enclosure]'  => '"',
            'lead_import[escape]'     => '\\',
        ]);
        $crawler = $this->client->submit($form);

        $this->client->submit($crawler->selectButton('Import in browser')->form());
        $this->assertResponseIsSuccessful();
    }

    /**
     * Sends the request that the import progress page sends to process the next batch.
     */
    private function requestNextImportBatch(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/contacts/import/new?importbatch=1');
        $this->assertResponseIsSuccessful();
    }

    /**
     * Asserts how many contacts the contact import has created and which status it has.
     */
    private function assertImportInsertedCountAndStatus(int $expectedInsertedCount, int $expectedStatus): void
    {
        $this->em->clear();

        $import = $this->em->getRepository(Import::class)->findOneBy(['object' => 'lead']);
        $this->assertInstanceOf(Import::class, $import);
        $this->assertSame($expectedInsertedCount, $import->getInsertedCount());
        $this->assertSame($expectedStatus, $import->getStatus());
    }
}
