<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;
use Mautic\LeadBundle\Entity\ListLead;

final class Version20261212023500 extends PreUpAssertionMigration
{
    protected function preUpAssertions(): void
    {
        $this->skipAssertion(function (Schema $schema) {
            return $schema->getTable($this->prefix.ListLead::TABLE_NAME)->hasIndex($this->prefix.'segment_lookup');
        }, 'Segment lookup index already exists');
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX '.$this->prefix.'segment_lookup ON '.$this->prefix.ListLead::TABLE_NAME.' (leadlist_id, manually_removed, lead_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX '.$this->prefix.'segment_lookup ON '.$this->prefix.ListLead::TABLE_NAME);
    }
}
