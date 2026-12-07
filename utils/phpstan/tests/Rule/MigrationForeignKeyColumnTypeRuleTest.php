<?php

declare(strict_types=1);

namespace Utils\PHPStan\Tests\Rule;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Utils\PHPStan\Rule\MigrationForeignKeyColumnTypeRule;

/**
 * @extends RuleTestCase<MigrationForeignKeyColumnTypeRule>
 */
final class MigrationForeignKeyColumnTypeRuleTest extends RuleTestCase
{
    private const FIXTURE_DIR = __DIR__.'/Fixture/Migration/';

    protected function getRule(): Rule
    {
        return new MigrationForeignKeyColumnTypeRule();
    }

    public function testRawSqlWithHardCodedTypeIsReported(): void
    {
        $this->analyse([self::FIXTURE_DIR.'RawSqlHardCodedType.php'], [
            [$this->buildMessage('category_id', 'categories', 'INT UNSIGNED'), 21],
        ]);

        $this->analyse([self::FIXTURE_DIR.'RawSqlReferencedTableInVariable.php'], [
            [$this->buildMessage('form_id', 'forms', 'INT UNSIGNED'), 26],
        ]);

        $this->analyse([self::FIXTURE_DIR.'SprintfHardCodedType.php'], [
            [$this->buildMessage('email_id', 'emails', 'INT UNSIGNED'), 18],
        ]);
    }

    public function testSchemaApiWithHardCodedTypeIsReported(): void
    {
        $this->analyse([self::FIXTURE_DIR.'SchemaApiHardCodedType.php'], [
            [$this->buildMessage('category_id', 'categories', 'integer unsigned'), 20],
            [$this->buildMessage('owner_id', 'users', 'integer'), 21],
        ]);

        $this->analyse([self::FIXTURE_DIR.'SchemaApiSelfReferenceOnExistingTable.php'], [
            [$this->buildMessage('translation_parent_id', 'push_notifications', 'integer unsigned'), 21],
        ]);
    }

    public function testTypeFromReferencedColumnIsAllowed(): void
    {
        $this->analyse([self::FIXTURE_DIR.'RawSqlTypeFromVariable.php'], []);
        $this->analyse([self::FIXTURE_DIR.'SchemaApiTypeFromVariable.php'], []);
    }

    public function testForeignKeyToCreatedTableIsAllowed(): void
    {
        $this->analyse([self::FIXTURE_DIR.'RawSqlForeignKeyToCreatedTable.php'], []);
        $this->analyse([self::FIXTURE_DIR.'SchemaApiSelfReferenceOnCreatedTable.php'], []);
    }

    public function testOnlyUpOfMigrationIsChecked(): void
    {
        $this->analyse([self::FIXTURE_DIR.'ForeignKeyInDown.php'], []);
        $this->analyse([self::FIXTURE_DIR.'NotAMigration.php'], []);
    }

    private function buildMessage(string $column, string $table, string $type): string
    {
        return sprintf(
            'Foreign key column "%1$s" references "%2$s" but its type is hard-coded as "%3$s". Legacy installations can have a signed "%2$s.id", which makes the foreign key fail. Use $this->getColumnTypeSignedOrUnsigned($schema, \'%2$s\', \'id\') to match the referenced column.',
            $column,
            $table,
            $type
        );
    }
}
