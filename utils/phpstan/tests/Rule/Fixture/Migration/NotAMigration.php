<?php

declare(strict_types=1);

namespace Utils\PHPStan\Tests\Rule\Fixture\Migration;

// the same SQL outside a migration is not checked
final class NotAMigration
{
    private string $prefix = '';

    public function up(): void
    {
        $this->addSql("ALTER TABLE `{$this->prefix}points` ADD group_id INT UNSIGNED DEFAULT NULL");
        $this->addSql("ALTER TABLE `{$this->prefix}points` ADD CONSTRAINT FK_1 FOREIGN KEY (`group_id`) REFERENCES `{$this->prefix}point_groups` (`id`)");
    }

    private function addSql(string $sql): void
    {
    }
}
