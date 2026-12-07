<?php

declare(strict_types=1);

namespace Utils\PHPStan\Tests\Rule\Fixture\Migration;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\AbstractMauticMigration;

// both columns are new, like group_id in Version20230621074925
final class RawSqlForeignKeyToCreatedTable extends AbstractMauticMigration
{
    public function up(Schema $schema): void
    {
        $groupTableName = "{$this->prefix}point_groups";

        $this->addSql("CREATE TABLE `{$groupTableName}` (`id` INT UNSIGNED AUTO_INCREMENT NOT NULL, PRIMARY KEY (`id`))");
        $this->addSql("ALTER TABLE `{$this->prefix}points` ADD group_id INT UNSIGNED DEFAULT NULL");
        $this->addSql("ALTER TABLE `{$this->prefix}points` ADD CONSTRAINT FK_1 FOREIGN KEY (`group_id`) REFERENCES `{$this->prefix}point_groups` (`id`) ON DELETE CASCADE");
    }
}
