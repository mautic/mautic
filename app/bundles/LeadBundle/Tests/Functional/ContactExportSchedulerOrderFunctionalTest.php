<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\ContactExportScheduler;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\ContactExportSchedulerModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class ContactExportSchedulerOrderFunctionalTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        $this->configParams['contact_export_batch_size'] = 200;

        parent::setUp();
    }

    public function testScheduledExportKeepsTiedContactsInTheirBatches(): void
    {
        $lastActive = new \DateTime('2026-01-01 00:00:00');
        $contacts   = [];
        for ($i = 0; $i < 250; ++$i) {
            $contact = new Lead();
            $contact->setFirstname('Contact'.$i);
            $contact->setEmail('contact'.$i.'@example.com');
            $contact->setDateIdentified($lastActive);
            $contact->setLastActive($lastActive);
            $this->em->persist($contact);
            $contacts[] = $contact;
        }
        $this->em->flush();

        $ids = array_map(static fn (Lead $contact): int => $contact->getId(), $contacts);
        sort($ids);
        $this->em->clear();

        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set('mautic.lead.orderby', 'l.last_active');
        $session->set('mautic.lead.orderbydir', 'ASC');
        $request = Request::create('/s/contacts/batchExport', 'GET', [
            'filetype' => 'csv',
            'ids'      => json_encode($ids),
        ]);
        $request->setSession($session);

        /** @var RequestStack $requestStack */
        $requestStack = self::getContainer()->get(RequestStack::class);
        $requestStack->push($request);
        try {
            /** @var ContactExportSchedulerModel $model */
            $model = self::getContainer()->get(ContactExportSchedulerModel::class);
            $data  = $model->prepareData(['lead:leads:viewother' => true]);
        } finally {
            $requestStack->pop();
        }

        $rows      = $this->readScheduledExport($data);
        $header    = array_shift($rows);
        $idColumn  = array_search('id', $header, true);
        $this->assertIsInt($idColumn, 'The export must include the contact id column.');

        $exportedIds = array_map(static fn (array $row): int => (int) $row[$idColumn], $rows);
        $batches     = array_chunk($exportedIds, 200);
        $expected    = array_chunk($ids, 200);

        $this->assertCount(2, $batches);
        foreach ($expected as $index => $expectedBatch) {
            $actualBatch = $batches[$index] ?? [];
            sort($actualBatch);
            $this->assertSame($expectedBatch, $actualBatch, sprintf('Batch %d has the wrong contacts.', $index + 1));
        }
    }

    public function testPrepareDataUsesDefaultSortWhenOrderByIsBlank(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $session->set('mautic.lead.orderby', '');
        $request = Request::create('/s/contacts/batchExport', 'GET', ['filetype' => 'csv']);
        $request->setSession($session);

        /** @var RequestStack $requestStack */
        $requestStack = self::getContainer()->get(RequestStack::class);
        $requestStack->push($request);
        try {
            /** @var ContactExportSchedulerModel $model */
            $model = self::getContainer()->get(ContactExportSchedulerModel::class);
            $this->assertSame('l.last_active, l.id', $model->prepareData(['lead:leads:viewother' => true])['orderBy']);

            $session->set('mautic.lead.orderby', 'l.points');
            $this->assertSame('l.points, l.id', $model->prepareData(['lead:leads:viewother' => true])['orderBy']);

            $session->set('mautic.lead.orderby', 'l.id');
            $this->assertSame('l.id', $model->prepareData(['lead:leads:viewother' => true])['orderBy']);
        } finally {
            $requestStack->pop();
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<int, array<int, string|null>>
     */
    private function readScheduledExport(array $data): array
    {
        $scheduler = new ContactExportScheduler();
        $scheduler->setScheduledDateTime(new \DateTimeImmutable());
        $scheduler->setData($data);

        /** @var ContactExportSchedulerModel $model */
        $model   = self::getContainer()->get(ContactExportSchedulerModel::class);
        $zipPath = $model->processAndGetExportFilePath($scheduler);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath));
        $csv = (string) $zip->getFromName('contacts_export.csv');
        $zip->close();
        unlink($zipPath);

        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);

        return array_map(
            static fn (string $line): array => str_getcsv($line, ',', '"', ''),
            explode("\n", trim((string) $csv))
        );
    }
}
