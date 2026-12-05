<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;
use Mautic\LeadBundle\Entity\LeadList;

final class Version20261202111542 extends PreUpAssertionMigration
{
    protected const string TABLE_NAME = LeadList::TABLE_NAME;
    private const string COLUMN_NAME   = 'public_name_translations';

    protected function preUpAssertions(): void
    {
        $this->skipAssertion(
            fn (Schema $schema): bool => $schema->getTable($this->getPrefixedTableName())->hasColumn(self::COLUMN_NAME),
            'Segment public name translations already exist'
        );
    }

    public function up(Schema $schema): void
    {
        $this->addSql(sprintf('ALTER TABLE %s ADD %s JSON DEFAULT NULL', $this->getPrefixedTableName(), self::COLUMN_NAME));
    }

    public function down(Schema $schema): void
    {
        $this->addSql(sprintf('ALTER TABLE %s DROP %s', $this->getPrefixedTableName(), self::COLUMN_NAME));
    }
}
