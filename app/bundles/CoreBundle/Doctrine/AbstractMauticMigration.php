<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Doctrine;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Type;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\AbortMigration;
use Mautic\CoreBundle\Doctrine\Schema\AssetName;
use Symfony\Component\DependencyInjection\ContainerInterface;

abstract class AbstractMauticMigration extends AbstractMigration
{
    protected const ?string TABLE_NAME = null;

    public const string COLUMN_TYPE_SIGNED = 'SIGNED';

    public const string COLUMN_TYPE_UNSIGNED = 'UNSIGNED';

    protected ContainerInterface $container;

    /**
     * Supported platforms.
     *
     * @var string[]
     */
    protected array $supported = ['mysql'];

    /**
     * Database prefix.
     */
    protected ?string $prefix = null;

    /**
     * @throws Exception
     * @throws AbortMigration
     *
     * @todo remove this method to make it absctract for Mautic 6
     */
    public function up(Schema $schema): void
    {
        $platform = DatabasePlatform::getDatabasePlatform($this->platform);

        // Abort the migration if the platform is unsupported
        $this->abortIf(!in_array($platform, $this->supported), 'The database platform is unsupported for migrations');

        $function = $platform.'Up';

        if (method_exists($this, $function)) {
            $this->{$function}($schema);
        }
    }

    public function down(Schema $schema): void
    {
        // Not supported
    }

    public function setContainer(ContainerInterface $container): void
    {
        $this->container = $container;
    }

    public function setPrefix(string $prefix): void
    {
        $this->prefix = $prefix;
    }

    /**
     * Finds/creates the local name for constraints and indexes.
     *
     * @return string
     */
    protected function findPropertyName(string $table, string $type, string $suffix)
    {
        /** @var \Doctrine\DBAL\Schema\AbstractSchemaManager|null */
        static $schemaManager;
        static $tables = [];

        if (empty($schemaManager)) {
            $schemaManager = $this->connection->createSchemaManager();
        }

        // Prepend prefix
        $table = $this->prefix.$table;

        if (!array_key_exists($table, $tables)) {
            $tables[$table] = [];
        }

        $type   = strtolower($type);
        $suffix = strtolower(substr($suffix, -4));

        switch ($type) {
            case 'fk':
                if (!array_key_exists('fk', $tables[$table])) {
                    $keys = $schemaManager->introspectTableForeignKeyConstraintsByUnquotedName($table);
                    /** @var ForeignKeyConstraint $k */
                    foreach ($keys as $k) {
                        $name                       = strtolower(AssetName::ofOptional($k));
                        $key                        = substr($name, -4);
                        $tables[$table]['fk'][$key] = $name;
                    }
                }

                $localName = $tables[$table]['fk'][$suffix];

                break;
            case 'idx':
            case 'uniq':
                if (!array_key_exists('idx', $tables[$table])) {
                    $tables[$table]['idx'] = [
                        'idx'  => [],
                        'uniq' => [],
                    ];

                    $indexes = $schemaManager->introspectTableIndexesByUnquotedName($table);

                    /** @var Index $i */
                    foreach ($indexes as $i) {
                        $name   = strtolower(AssetName::of($i));
                        $isIdx  = stripos($name, 'idx');
                        $isUniq = stripos($name, 'uniq');

                        if (false !== $isIdx || false !== $isUniq) {
                            $key     = substr($name, -4);
                            $keyType = (false !== $isIdx) ? 'idx' : 'uniq';

                            $tables[$table]['idx'][$keyType][$key] = $name;
                        }
                    }
                }

                $localName = $tables[$table]['idx'][$type][$suffix];

                break;
        }

        return strtoupper($localName);
    }

    /**
     * Generate the  name for the property.
     *
     * @return string
     */
    protected function generatePropertyName(string $table, string $type, array $columnNames)
    {
        $columnNames = array_merge([$this->prefix.$table], $columnNames);
        $hash        = implode(
            '',
            array_map(
                fn ($column): string => dechex(crc32($column)),
                $columnNames
            )
        );

        return substr(strtoupper($type.'_'.$hash), 0, 63);
    }

    /**
     * Generate index and foreign constraint.
     *
     * @return array{string, string} [idx, fk]
     */
    protected function generateKeys(string $table, array $columnNames): array
    {
        return [
            $this->generatePropertyName($table, 'idx', $columnNames),
            $this->generatePropertyName($table, 'fk', $columnNames),
        ];
    }

    /**
     * Use this when you're doing a migration that
     * purposely does not have any SQL statements,
     * such as when moving data using the query builder.
     */
    protected function suppressNoSQLStatementError(): void
    {
        $this->addSql('SELECT "This migration did not generate select statements." AS purpose');
    }

    /**
     * This method will remove the burden of getting prefixed table name in individual migration file.
     * Individual migration files just need to keep a protected constant TABLE_NAME.
     */
    protected function getPrefixedTableName(?string $tableName = null): string
    {
        $tableName ??= static::TABLE_NAME;

        return $this->prefix.$tableName;
    }

    protected function getColumnTypeSignedOrUnsigned(Schema $schema, string $tableName, string $columnName): string
    {
        $table       = $schema->getTable($this->getPrefixedTableName($tableName));
        $idColumn    = $table->getColumn($columnName);

        if ($idColumn->getUnsigned()) {
            return self::COLUMN_TYPE_UNSIGNED;
        }

        return self::COLUMN_TYPE_SIGNED;
    }

    protected function getColumnType(Schema $schema, string $tableName, string $columnName): string
    {
        $table = $schema->getTable($this->getPrefixedTableName($tableName));

        return Type::getTypeRegistry()->lookupName($table->getColumn($columnName)->getType());
    }

    /**
     * Declare a table's primary key.
     *
     * DBAL 4 deprecated Table::setPrimaryKey() in favour of addPrimaryKeyConstraint(),
     * which takes name objects rather than column-name strings. This keeps the call sites
     * in migrations reading the way they did.
     *
     * @param non-empty-list<string> $columnNames
     */
    protected function setPrimaryKey(Table $table, array $columnNames): void
    {
        $table->addPrimaryKeyConstraint(
            new PrimaryKeyConstraint(
                null,
                array_map(UnqualifiedName::unquoted(...), $columnNames),
                false
            )
        );
    }
}
