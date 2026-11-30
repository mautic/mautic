<?php

declare(strict_types=1);

namespace Utils\PHPStan\Tests\Rule\Fixture\Migration;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\AbstractMauticMigration;

// only up() is checked
final class ForeignKeyInDown extends AbstractMauticMigration
{
    public function up(Schema $schema): void
    {
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE `{$this->prefix}points` ADD group_id INT UNSIGNED DEFAULT NULL");
        $this->addSql("ALTER TABLE `{$this->prefix}points` ADD CONSTRAINT FK_1 FOREIGN KEY (`group_id`) REFERENCES `{$this->prefix}point_groups` (`id`)");
    }
}
