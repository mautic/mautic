<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\Entity;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use PHPUnit\Framework\Attributes\DataProvider;

final class LeadRepositoryEntityContactCountTest extends MauticMysqlTestCase
{
    private const PLUGIN_TABLE = 'plugin_contacts';

    protected $useCleanupRollback = false;

    protected function beforeTearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS '.MAUTIC_TABLE_PREFIX.self::PLUGIN_TABLE);
        $this->connection->executeStatement("DROP INDEX plugin_reference ON {$this->getContactsTable()}");
    }

    /**
     * The table of a plugin can have a foreign key to the contacts that still allows a row with the ID of a deleted contact.
     */
    #[DataProvider('provideForeignKeys')]
    public function testRowOfADeletedContactIsNotCounted(string $contactColumnType, string $columns, string $referencedColumns): void
    {
        $contact      = new Lead();
        $otherContact = new Lead();
        $this->em->persist($contact);
        $this->em->persist($otherContact);
        $this->em->flush();
        $deletedContactId = $otherContact->getId() + 1000;
        $this->connection->update($this->getContactsTable(), ['points' => $contact->getId()], ['id' => $contact->getId()]);
        $this->connection->update($this->getContactsTable(), ['points' => $deletedContactId], ['id' => $otherContact->getId()]);

        $pluginTable = MAUTIC_TABLE_PREFIX.self::PLUGIN_TABLE;
        $this->connection->executeStatement("CREATE UNIQUE INDEX plugin_reference ON {$this->getContactsTable()} ({$referencedColumns})");
        $this->connection->executeStatement("CREATE TABLE {$pluginTable} (entity_id INT NOT NULL, lead_id {$contactColumnType} NOT NULL, points INT DEFAULT NULL, FOREIGN KEY ({$columns}) REFERENCES {$this->getContactsTable()} ({$referencedColumns}))");
        $this->connection->insert($pluginTable, ['entity_id' => 1, 'lead_id' => $contact->getId()]);
        $this->connection->insert($pluginTable, ['entity_id' => 1, 'lead_id' => $deletedContactId]);

        $this->assertSame(1, self::getContainer()->get(LeadRepository::class)->getEntityContactCount(self::PLUGIN_TABLE, 1, 'entity_id'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideForeignKeys(): iterable
    {
        yield 'to another column than the ID' => ['INT', 'lead_id', 'points'];
        yield 'with a second column that is NULL' => ['BIGINT UNSIGNED', 'lead_id, points', 'id, points'];
    }

    private function getContactsTable(): string
    {
        return $this->em->getClassMetadata(Lead::class)->getTableName();
    }
}
