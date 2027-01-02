<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Fixtures;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use Doctrine\Migrations\Exception\SkipMigration;
use Mautic\LeadBundle\Field\Helper\IndexHelper;
use Mautic\Migrations\Version20260915000000;
use Psr\Log\NullLogger;

/** Executes the real migration against an isolated, prefixed table on the configured database. */
final class EmailLookupIndexUpgrade
{
    /**
     * @return list<array{case: string, outcome: string, statements: list<string>, index_count: int}>
     */
    public static function run(Connection $connection, string $prefix): array
    {
        if (!preg_match('/^qa17381_[a-z0-9]+_$/D', $prefix)) {
            throw new \InvalidArgumentException('A dedicated fixture prefix is required.');
        }
        $table = $prefix.'leads';
        if ($connection->createSchemaManager()->tablesExist([$table])) {
            throw new \RuntimeException('Refusing to overwrite an existing table.');
        }
        $quoted = $connection->quoteIdentifier($table);
        $results = [];
        foreach (['absent', 'custom_composite', 'custom_unique', 'non_leading', 'email_search', 'unique_identifier_search', 'fulltext', 'hidden', 'canonical', 'collision', 'index_limit'] as $case) {
            try {
                $extra = '';
                if ('index_limit' === $case) {
                    for ($i = 1; $i < IndexHelper::MAX_COUNT_ALLOWED; ++$i) {
                        $extra .= ', guard_'.$i.' INT DEFAULT NULL, INDEX guard_'.$i.' (guard_'.$i.')';
                    }
                }
                $connection->executeStatement('CREATE TABLE '.$quoted.' (id INT NOT NULL PRIMARY KEY, email VARCHAR(191) NOT NULL'.$extra.') ENGINE=InnoDB');
                $connection->executeStatement('INSERT INTO '.$quoted." (id, email) VALUES (1, 'one@example.invalid'), (2, 'two@example.invalid')");
                $index = match ($case) {
                    'custom_composite' => 'INDEX custom_email (email, id)',
                    'custom_unique' => 'UNIQUE INDEX custom_email (email)',
                    'non_leading' => 'INDEX custom_email (id, email)',
                    'email_search', 'unique_identifier_search' => 'INDEX '.$connection->quoteIdentifier($prefix.$case).' (email)',
                    'fulltext' => 'FULLTEXT INDEX custom_email (email)',
                    'hidden' => 'INDEX custom_email (email)',
                    'canonical' => 'INDEX '.$connection->quoteIdentifier($prefix.'lead_email_lookup').' (email)',
                    'collision' => 'INDEX '.$connection->quoteIdentifier($prefix.'lead_email_lookup').' (id)',
                    default => null,
                };
                if (null !== $index) {
                    $connection->executeStatement('ALTER TABLE '.$quoted.' ADD '.$index);
                }
                if ('hidden' === $case) {
                    $rows = $connection->fetchAllAssociative('SHOW INDEXES FROM '.$quoted);
                    $row = array_change_key_case($rows[0], CASE_LOWER);
                    if (array_key_exists('ignored', $row)) {
                        $connection->executeStatement('ALTER TABLE '.$quoted.' ALTER INDEX custom_email IGNORED');
                    } elseif (array_key_exists('visible', $row)) {
                        $connection->executeStatement('ALTER TABLE '.$quoted.' ALTER INDEX custom_email INVISIBLE');
                    } else {
                        throw new \RuntimeException('This database cannot exercise hidden indexes.');
                    }
                }
                $beforeIndexes = self::indexes($connection, $quoted);
                $beforeRows = $connection->fetchAllAssociative('SELECT id, email FROM '.$quoted.' ORDER BY id');
                $migration = self::migration($connection, $prefix);
                $schema = self::schema($connection, $table);
                $outcome = 'applied';
                try {
                    $migration->preUp($schema);
                    $migration->up($schema);
                } catch (SkipMigration) {
                    $outcome = 'skipped';
                } catch (AbortMigration) {
                    $outcome = 'aborted';
                }
                $expected = match ($case) {
                    'custom_composite', 'custom_unique', 'canonical', 'index_limit' => 'skipped',
                    'collision' => 'aborted',
                    default => 'applied',
                };
                self::check($outcome === $expected, $case.': unexpected migration outcome '.$outcome);
                $statements = [];
                foreach ($migration->getSql() as $query) {
                    $statements[] = $query->getStatement();
                    self::check('applied' === $outcome && str_starts_with($query->getStatement(), 'CREATE INDEX '), 'Only the intended index may be created.');
                    $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
                }
                self::check(('applied' === $outcome ? 1 : 0) === count($statements), $case.': unexpected DDL count');
                $afterIndexes = self::indexes($connection, $quoted);
                foreach ($beforeIndexes as $name => $definition) {
                    self::check(($afterIndexes[$name] ?? null) === $definition, $case.': existing index changed');
                }
                if ('applied' === $outcome) {
                    $lookup = $afterIndexes[$prefix.'lead_email_lookup'] ?? [];
                    self::check(1 === count($lookup) && 'email' === $lookup[0]['column_name'] && 'BTREE' === $lookup[0]['index_type'], $case.': expected email index');
                    self::check('YES' === ($lookup[0]['visible'] ?? 'YES') && 'NO' === ($lookup[0]['ignored'] ?? 'NO'), $case.': lookup must be visible');
                    $repeat = self::migration($connection, $prefix);
                    try {
                        $repeat->preUp(self::schema($connection, $table));
                        throw new \RuntimeException($case.': repeated migration did not skip');
                    } catch (SkipMigration) {
                        self::check([] === $repeat->getSql(), $case.': repeat queued DDL');
                    }
                }
                try {
                    self::migration($connection, $prefix)->down(self::schema($connection, $table));
                    throw new \RuntimeException('Rollback must refuse to infer ownership from an index name.');
                } catch (IrreversibleMigration) {
                    self::check($afterIndexes === self::indexes($connection, $quoted), $case.': rollback changed indexes');
                }
                self::check($beforeRows === $connection->fetchAllAssociative('SELECT id, email FROM '.$quoted.' ORDER BY id'), $case.': contact data changed');
                $results[] = ['case' => $case, 'outcome' => $outcome, 'statements' => $statements, 'index_count' => count($afterIndexes)];
            } finally {
                $connection->executeStatement('DROP TABLE IF EXISTS '.$quoted);
            }
        }

        return $results;
    }

    private static function migration(Connection $connection, string $prefix): Version20260915000000
    {
        $migration = new Version20260915000000($connection, new NullLogger());
        $migration->setPrefix($prefix);

        return $migration;
    }

    private static function schema(Connection $connection, string $table): Schema
    {
        return new Schema([$connection->createSchemaManager()->introspectTable($table)]);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function indexes(Connection $connection, string $quoted): array
    {
        $indexes = [];
        foreach ($connection->fetchAllAssociative('SHOW INDEXES FROM '.$quoted) as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            unset($row['cardinality']);
            $indexes[$row['key_name']][] = $row;
        }
        ksort($indexes);

        return $indexes;
    }

    private static function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }
}
