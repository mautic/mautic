<?php

declare(strict_types=1);

namespace Utils\PHPStan\Tests\Rule\Fixture\Migration;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\AbstractMauticMigration;

// the type is read from the referenced column, both as a full type and as signedness only
final class RawSqlTypeFromVariable extends AbstractMauticMigration
{
    public function up(Schema $schema): void
    {
        $categoryIdType = $this->getColumnTypeSignedOrUnsigned($schema, 'categories', 'id');
        $formIdType     = $this->getColumnTypeSignedOrUnsigned($schema, 'forms', 'id');

        $this->addSql("CREATE TABLE `{$this->prefix}point_insights` (
            `id`          INT UNSIGNED AUTO_INCREMENT NOT NULL,
            `category_id` {$categoryIdType} DEFAULT NULL,
            `form_id`     INT {$formIdType} NOT NULL,
            `email_id`    int(10) {$formIdType} NOT NULL,
            PRIMARY KEY(`id`)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");

        $this->addSql("ALTER TABLE `{$this->prefix}point_insights` ADD CONSTRAINT FK_1 FOREIGN KEY (`category_id`) REFERENCES `{$this->prefix}categories` (`id`)");
        $this->addSql("ALTER TABLE `{$this->prefix}point_insights` ADD CONSTRAINT FK_2 FOREIGN KEY (`form_id`) REFERENCES `{$this->prefix}forms` (`id`)");
        $this->addSql("ALTER TABLE `{$this->prefix}point_insights` ADD CONSTRAINT FK_3 FOREIGN KEY (`email_id`) REFERENCES `{$this->prefix}emails` (`id`)");
    }
}
