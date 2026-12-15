<?php

declare(strict_types=1);

namespace Utils\PHPStan\Tests\Rule\Fixture\Migration;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\AbstractMauticMigration;

// the original Version20261113100000: the referenced table is a variable
final class RawSqlReferencedTableInVariable extends AbstractMauticMigration
{
    protected const TABLE_NAME = 'form_submission_totals';

    public function up(Schema $schema): void
    {
        $totals = $this->getPrefixedTableName();
        $forms  = $this->getPrefixedTableName('forms');

        $this->addSql("CREATE TABLE `{$totals}` (
            `id`      INT UNSIGNED AUTO_INCREMENT NOT NULL,
            `form_id` INT UNSIGNED NOT NULL,
            PRIMARY KEY(`id`)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");

        $this->addSql("ALTER TABLE `{$totals}` ADD CONSTRAINT FK_EA3A22DE5FF69B7D FOREIGN KEY (`form_id`) REFERENCES `{$forms}` (`id`) ON DELETE CASCADE");
    }
}
