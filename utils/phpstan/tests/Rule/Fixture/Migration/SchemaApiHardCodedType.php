<?php

declare(strict_types=1);

namespace Utils\PHPStan\Tests\Rule\Fixture\Migration;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Mautic\CoreBundle\Doctrine\AbstractMauticMigration;

final class SchemaApiHardCodedType extends AbstractMauticMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable($this->prefix.'point_insights');
        $table->addColumn('id', Types::INTEGER, ['autoincrement' => true, 'unsigned' => true]);
        $table->addColumn('category_id', Types::INTEGER, ['unsigned' => true, 'notnull' => false]);
        $table->addColumn('owner_id', 'integer');
        $table->setPrimaryKey(['id']);
        $table->addForeignKeyConstraint($this->prefix.'categories', ['category_id'], ['id']);
        $table->addForeignKeyConstraint($this->getPrefixedTableName('users'), ['owner_id'], ['id']);
    }
}
