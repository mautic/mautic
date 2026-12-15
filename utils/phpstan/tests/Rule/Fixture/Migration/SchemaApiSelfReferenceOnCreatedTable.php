<?php

declare(strict_types=1);

namespace Utils\PHPStan\Tests\Rule\Fixture\Migration;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\AbstractMauticMigration;

final class SchemaApiSelfReferenceOnCreatedTable extends AbstractMauticMigration
{
    public function up(Schema $schema): void
    {
        $table = $schema->createTable($this->prefix.'folders');
        $table->addColumn('id', 'integer', ['autoincrement' => true, 'unsigned' => true]);
        $table->addColumn('parent_id', 'integer', ['unsigned' => true, 'notnull' => false]);
        $table->addForeignKeyConstraint($table, ['parent_id'], ['id']);
    }
}
