<?php

declare(strict_types=1);

namespace Utils\PHPStan\Tests\Rule\Fixture\Migration;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\AbstractMauticMigration;

final class SchemaApiTypeFromVariable extends AbstractMauticMigration
{
    public function up(Schema $schema): void
    {
        $categoryIdDataType = $this->getColumnTypeSignedOrUnsigned($schema, 'categories', 'id');
        $leadIdColumnType   = $this->getColumnType($schema, 'leads', 'id');

        $table = $schema->createTable($this->prefix.'point_insights');
        $table->addColumn('category_id', 'integer', ['unsigned' => self::COLUMN_TYPE_UNSIGNED === $categoryIdDataType]);
        $table->addColumn('lead_id', $leadIdColumnType, ['unsigned' => true]);
        $table->addForeignKeyConstraint($this->prefix.'categories', ['category_id'], ['id']);
        $table->addForeignKeyConstraint($this->prefix.'leads', ['lead_id'], ['id']);
    }
}
