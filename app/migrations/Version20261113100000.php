<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\Submission;
use Mautic\FormBundle\Entity\SubmissionTotal;
use Symfony\Component\Console\Input\ArgvInput;

/**
 * Form submission totals per hour, kept apart from the submission rows so the stats stay when results are deleted.
 * The table is created in up() and filled from the submissions made so far in postUp(), one day at a time from the
 * newest day back to the oldest.
 */
final class Version20261113100000 extends PreUpAssertionMigration
{
    protected const TABLE_NAME = SubmissionTotal::TABLE_NAME;

    private const HOUR_FORMAT = '%Y-%m-%d %H:00:00';

    public function isTransactional(): bool
    {
        return false;
    }

    protected function preUpAssertions(): void
    {
        $this->skipAssertion(
            fn (Schema $schema) => $schema->hasTable($this->getPrefixedTableName()),
            "Table {$this->getPrefixedTableName()} already exists"
        );
        $this->skipAssertion(
            fn (Schema $schema): bool => $this->hasForeignKeyToForms($schema),
            "Table {$this->getPrefixedTableName()} already has its foreign key"
        );
        $this->skipAssertion(
            fn (Schema $schema): bool => $schema->hasTable($this->getPrefixedTableName()) && $this->isBackfillDone(),
            "Table {$this->getPrefixedTableName()} already holds the totals of the submissions made so far"
        );
    }

    public function up(Schema $schema): void
    {
        $totals = $this->getPrefixedTableName();
        $forms  = $this->getPrefixedTableName(Form::TABLE_NAME);

        // Doctrine builds the key names from the prefixed table name and prefixes the unique index, so the same is done here.
        [$index, $foreignKey] = $this->generateKeys(self::TABLE_NAME, ['form_id']);

        if (!$schema->hasTable($totals)) {
            // Legacy installs can have a signed forms.id, and the foreign key needs the same type.
            $formIdType = $this->getColumnTypeSignedOrUnsigned($schema, Form::TABLE_NAME, 'id');

            $this->addSql("CREATE TABLE `{$totals}` (
                `id`      INT UNSIGNED AUTO_INCREMENT NOT NULL,
                `form_id` INT {$formIdType} NOT NULL,
                `hour`    DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                `total`   INT NOT NULL,
                INDEX {$index} (`form_id`),
                UNIQUE INDEX {$this->prefix}form_submission_totals_form_hour (`form_id`, `hour`),
                PRIMARY KEY(`id`)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT = DYNAMIC");
        }

        if (!$this->hasForeignKeyToForms($schema)) {
            $this->addSql("ALTER TABLE `{$totals}` ADD CONSTRAINT {$foreignKey} FOREIGN KEY (`form_id`) REFERENCES `{$forms}` (`id`) ON DELETE CASCADE");
        }
    }

    /**
     * Starts the totals from the submissions already made, so the stats look the same as before the upgrade. Each day
     * is one statement that sets the hour totals of that day, so a run that stopped halfway can simply be run again.
     * The days go from the newest back to the oldest: a stopped run then leaves its gap at the old end, where no
     * submission made in the meantime can land.
     */
    public function postUp(Schema $schema): void
    {
        // The backfill writes directly, so Doctrine's dry-run protection does not apply.
        if ((new ArgvInput())->hasParameterOption('--dry-run')) {
            $this->write('<comment>Dry run: skipping the form submission totals backfill</comment>');

            return;
        }

        if ($this->isBackfillDone()) {
            return;
        }

        $submissions = $this->getPrefixedTableName(Submission::TABLE_NAME);
        $range       = $this->connection->fetchAssociative("SELECT MIN(date_submitted) AS first, MAX(date_submitted) AS last FROM `{$submissions}`");

        if (!is_array($range) || null === $range['first']) {
            return;
        }

        $firstDay = (new \DateTimeImmutable((string) $range['first']))->setTime(0, 0);
        $day      = (new \DateTimeImmutable((string) $range['last']))->setTime(0, 0);

        while ($day >= $firstDay) {
            $nextDay = $day->modify('+1 day');

            $this->connection->executeStatement(
                "INSERT INTO `{$this->getPrefixedTableName()}` (`form_id`, `hour`, `total`)
                SELECT `form_id`, DATE_FORMAT(`date_submitted`, '".self::HOUR_FORMAT."'), COUNT(*)
                FROM `{$submissions}`
                WHERE `date_submitted` >= ? AND `date_submitted` < ?
                GROUP BY `form_id`, DATE_FORMAT(`date_submitted`, '".self::HOUR_FORMAT."')
                ON DUPLICATE KEY UPDATE `total` = VALUES(`total`)",
                [$day->format('Y-m-d H:i:s'), $nextDay->format('Y-m-d H:i:s')]
            );

            $day = $day->modify('-1 day');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable($this->getPrefixedTableName())) {
            $this->addSql("DROP TABLE `{$this->getPrefixedTableName()}`");
        }
    }

    /**
     * The key is looked up by its column and target table, not by its name: an earlier version of this migration
     * named it differently, and a second key on form_id must not be added next to that one.
     */
    private function hasForeignKeyToForms(Schema $schema): bool
    {
        if (!$schema->hasTable($this->getPrefixedTableName())) {
            return false;
        }

        // Doctrine returns the referenced table name in lower case, so a prefix with capitals is lowered to match.
        $forms = strtolower($this->getPrefixedTableName(Form::TABLE_NAME));

        foreach ($schema->getTable($this->getPrefixedTableName())->getForeignKeys() as $foreignKey) {
            if (['form_id'] === $foreignKey->getUnquotedLocalColumns() && $forms === $foreignKey->getUnqualifiedForeignTableName()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The days are filled from the newest back to the oldest, so the totals are complete once the oldest submission
     * has its row. A submission made while the migration runs lands at the new end and cannot stand in for it.
     */
    private function isBackfillDone(): bool
    {
        $submissions = $this->getPrefixedTableName(Submission::TABLE_NAME);
        $oldest      = $this->connection->fetchAssociative("SELECT `form_id`, `date_submitted` FROM `{$submissions}` ORDER BY `date_submitted` ASC LIMIT 1");

        if (!is_array($oldest)) {
            return true;
        }

        return (bool) $this->connection->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM `{$this->getPrefixedTableName()}` WHERE `form_id` = ? AND `hour` = DATE_FORMAT(?, '".self::HOUR_FORMAT."'))",
            [$oldest['form_id'], $oldest['date_submitted']]
        );
    }
}
