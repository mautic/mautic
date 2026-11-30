<?php

declare(strict_types=1);

namespace Utils\PHPStan\Tests\Rule\Fixture\Migration;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\AbstractMauticMigration;

// like Version20250923135527: a self-reference on an existing table, with the column name in a constant
final class SchemaApiSelfReferenceOnExistingTable extends AbstractMauticMigration
{
    protected const TABLE_NAME = 'push_notifications';

    private const COLUMN_NAME = 'translation_parent_id';

    public function up(Schema $schema): void
    {
        $table = $schema->getTable($this->getPrefixedTableName());
        $table->addColumn(self::COLUMN_NAME, 'integer', ['unsigned' => true, 'notnull' => false]);
        $table->addForeignKeyConstraint($table, [self::COLUMN_NAME], ['id'], ['onDelete' => 'CASCADE']);
    }
}
