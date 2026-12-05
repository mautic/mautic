<?php

declare(strict_types=1);

namespace Utils\PHPStan\Tests\Rule\Fixture\Migration;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\AbstractMauticMigration;

// the original Version20260616075543: the category ID type is hard-coded
final class RawSqlHardCodedType extends AbstractMauticMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE `{$this->prefix}point_insights` (
            `id`          INT UNSIGNED AUTO_INCREMENT NOT NULL,
            `category_id` INT UNSIGNED DEFAULT NULL,
            PRIMARY KEY(`id`)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");

        $this->addSql("ALTER TABLE `{$this->prefix}point_insights` ADD CONSTRAINT FK_9894AA2612469DE2 FOREIGN KEY (`category_id`) REFERENCES `{$this->prefix}categories` (`id`) ON DELETE SET NULL");
    }
}
