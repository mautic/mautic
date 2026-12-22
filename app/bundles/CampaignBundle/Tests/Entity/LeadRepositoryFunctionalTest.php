<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Entity;

use Mautic\CampaignBundle\Entity\Lead as CampaignMember;
use Mautic\CampaignBundle\Entity\LeadRepository;
use Mautic\CampaignBundle\Executioner\ContactFinder\Limiter\ContactLimiter;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;

final class LeadRepositoryFunctionalTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    public function testNewContactsOfAllSegmentsComeInContactOrderUpToTheBatch(): void
    {
        $this->insertContacts(20);
        $this->insertSegment(1, [2, 4, 6, 8, 10, 12, 14]);
        $this->insertSegment(2, [3, 4, 5, 9, 11, 13]);
        $this->insertSegment(3, [1, 7]);
        $this->insertCampaign(1, [1, 2]);
        $this->insertCampaignMembers(1, [2, 3, 8]);

        $this->assertSame([4, 5, 6, 9], $this->getNewContactIds(new ContactLimiter(4)));
        $this->assertSame([6, 9, 10], $this->getNewContactIds(new ContactLimiter(3, null, 6, 12)));
        $this->assertSame([5, 9, 11, 13], $this->getNewContactIds(new ContactLimiter(10, null, null, null, [], 2, 2)));
        $this->assertSame([10], $this->getNewContactIds(new ContactLimiter(10, 10)));
    }

    public function testCampaignWithoutNewContactsReadsOnlyTheRowsOfItsSegments(): void
    {
        $this->insertContacts(50000);
        $this->insertSegment(1, range(25, 50000, 50));
        $this->insertSegment(2, range(50, 50000, 50));
        $this->insertSegment(3, range(1, 50000));
        $this->insertCampaign(1, [1, 2]);
        $this->insertCampaignMembers(1, range(25, 50000, 25));
        $this->connection->fetchAllAssociative('ANALYZE TABLE '.$this->getTableName('lead_lists_leads').', '.$this->getTableName('campaign_leads'));

        $rowsReadBefore = $this->getRowsRead();
        $newContactIds  = $this->getNewContactIds(new ContactLimiter(10));
        $rowsRead       = $this->getRowsRead() - $rowsReadBefore;

        $this->assertSame([], $newContactIds);
        $this->assertLessThan(20000, $rowsRead, 'The 50,000 rows of the segment outside the campaign are not read');
    }

    /**
     * @return int[]
     */
    private function getNewContactIds(ContactLimiter $limiter): array
    {
        $repository = $this->em->getRepository(CampaignMember::class);
        $this->assertInstanceOf(LeadRepository::class, $repository);

        return array_map(intval(...), array_values($repository->getCampaignContactsBySegments(1, $limiter, true)));
    }

    private function getRowsRead(): int
    {
        $rows = $this->connection->fetchAllKeyValue("SHOW SESSION STATUS LIKE 'Handler_read%'");

        return array_sum(array_map(intval(...), $rows));
    }

    private function insertContacts(int $count): void
    {
        $this->connection->executeStatement(
            'INSERT INTO '.$this->getTableName('leads').' (id, is_published, date_added, points, email, internal, social_cache)
            SELECT n, 1, NOW(), 0, CONCAT(\'contact\', n, \'@example.com\'), \'a:0:{}\', \'a:0:{}\'
            FROM (SELECT 1 + a.d + 10 * b.d + 100 * c.d + 1000 * e.d + 10000 * f.d AS n FROM '.$this->getDigits('a').', '.$this->getDigits('b').', '.$this->getDigits('c').', '.$this->getDigits('e').', '.$this->getDigits('f').') numbers
            WHERE n <= ?',
            [$count]
        );
    }

    /**
     * @param int[] $contactIds
     */
    private function insertSegment(int $segmentId, array $contactIds): void
    {
        $this->connection->insert($this->getTableName('lead_lists'), [
            'id'                   => $segmentId,
            'is_published'         => 1,
            'date_added'           => '2026-01-01 00:00:00',
            'name'                 => 'Segment '.$segmentId,
            'public_name'          => 'Segment '.$segmentId,
            'alias'                => 'segment-'.$segmentId,
            'filters'              => 'a:0:{}',
            'is_global'            => 1,
            'is_preference_center' => 0,
        ]);

        foreach (array_chunk($contactIds, 1000) as $chunk) {
            $this->connection->executeStatement(
                'INSERT INTO '.$this->getTableName('lead_lists_leads').' (leadlist_id, lead_id, date_added, manually_removed, manually_added) VALUES '
                .implode(', ', array_map(static fn (int $contactId): string => "({$segmentId}, {$contactId}, NOW(), 0, 0)", $chunk))
            );
        }
    }

    /**
     * @param int[] $segmentIds
     */
    private function insertCampaign(int $campaignId, array $segmentIds): void
    {
        $this->connection->insert($this->getTableName('campaigns'), [
            'id'              => $campaignId,
            'is_published'    => 1,
            'date_added'      => '2026-01-01 00:00:00',
            'name'            => 'Campaign '.$campaignId,
            'canvas_settings' => 'a:0:{}',
            'allow_restart'   => 1,
            'version'         => 1,
        ]);

        foreach ($segmentIds as $segmentId) {
            $this->connection->insert($this->getTableName('campaign_leadlist_xref'), ['campaign_id' => $campaignId, 'leadlist_id' => $segmentId]);
        }
    }

    /**
     * @param int[] $contactIds
     */
    private function insertCampaignMembers(int $campaignId, array $contactIds): void
    {
        foreach (array_chunk($contactIds, 1000) as $chunk) {
            $this->connection->executeStatement(
                'INSERT INTO '.$this->getTableName('campaign_leads').' (campaign_id, lead_id, date_added, manually_removed, manually_added, rotation) VALUES '
                .implode(', ', array_map(static fn (int $contactId): string => "({$campaignId}, {$contactId}, NOW(), 0, 0, 1)", $chunk))
            );
        }
    }

    private function getDigits(string $alias): string
    {
        return '(SELECT 0 AS d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9) '.$alias;
    }

    private function getTableName(string $table): string
    {
        return MAUTIC_TABLE_PREFIX.$table;
    }
}
