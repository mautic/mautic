<?php

declare(strict_types=1);

namespace Mautic\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Mautic\CoreBundle\Doctrine\PreUpAssertionMigration;

final class Version20260629095751 extends PreUpAssertionMigration
{
    private const array REMOVED_FIELDS = ['googleplus', 'foursquare', 'skype'];

    private const array REMOVED_FIELD_LABELS = [
        'googleplus' => 'Google+',
        'foursquare' => 'Foursquare',
        'skype'      => 'Skype',
    ];

    public function getDescription(): string
    {
        return 'Update the default contact social media fields.';
    }

    protected function preUpAssertions(): void
    {
        $leadFieldsTableName = "{$this->prefix}lead_fields";
        $leadsTableName      = "{$this->prefix}leads";

        $this->skipAssertion(
            function (Schema $schema) use ($leadsTableName): bool {
                if (!$schema->hasTable($leadsTableName)) {
                    return false;
                }

                $leadsTable = $schema->getTable($leadsTableName);

                return $leadsTable->hasColumn('tiktok')
                    && $this->hasIndexForColumn($leadsTable, 'tiktok')
                    && $leadsTable->hasColumn('youtube')
                    && $this->hasIndexForColumn($leadsTable, 'youtube');
            },
            'The TikTok and YouTube contact fields and indexes already exist.'
        );

        $this->skipAssertion(
            fn (Schema $schema): bool => $schema->hasTable($leadFieldsTableName)
                && 0 === (int) $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM `{$leadFieldsTableName}` WHERE `object` = 'lead' AND `alias` = 'twitter' AND `label` IN ('Twitter', 'mautic.lead.field.twitter')"
                ),
            'The Twitter contact field label is already updated.'
        );

        $this->skipAssertion(
            fn (Schema $schema): bool => $schema->hasTable($leadFieldsTableName)
                && 0 === (int) $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM `{$leadFieldsTableName}` WHERE `object` = 'lead' AND `alias` IN ('googleplus', 'foursquare', 'skype')"
                ),
            'The removed social field definitions are already absent.'
        );

        $this->skipAssertion(
            function (Schema $schema) use ($leadsTableName): bool {
                if (!$schema->hasTable($leadsTableName)) {
                    return false;
                }

                $leadsTable = $schema->getTable($leadsTableName);
                foreach (self::REMOVED_FIELDS as $alias) {
                    if ($leadsTable->hasColumn($alias) || $leadsTable->hasIndex("{$alias}_search")) {
                        return false;
                    }
                }

                return true;
            },
            'The removed social field columns and indexes are already absent.'
        );

        $this->skipAssertion(
            fn (Schema $schema): bool => $schema->hasTable($leadFieldsTableName)
                && 2 === (int) $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM `{$leadFieldsTableName}` WHERE `object` = 'lead' AND `alias` IN ('tiktok', 'youtube') AND `type` = 'text' AND `field_group` = 'social'"
                ),
            'The TikTok and YouTube social field definitions already exist.'
        );
    }

    public function up(Schema $schema): void
    {
        $leadFieldsTableName = "{$this->prefix}lead_fields";
        $leadsTableName      = "{$this->prefix}leads";
        $leadsTable          = $schema->getTable($leadsTableName);

        $this->assertSafeFieldChanges($leadFieldsTableName);

        $this->addSql(
            "DELETE FROM `{$leadFieldsTableName}` WHERE `object` = 'lead' AND `alias` IN ('googleplus', 'foursquare', 'skype')"
        );
        $this->addSql(
            "UPDATE `{$leadFieldsTableName}` SET `label` = 'X' WHERE `object` = 'lead' AND `alias` = 'twitter' AND `label` IN ('Twitter', 'mautic.lead.field.twitter')"
        );

        foreach (self::REMOVED_FIELDS as $alias) {
            $indexName = "{$alias}_search";
            if ($leadsTable->hasIndex($indexName)) {
                $this->addSql("ALTER TABLE `{$leadsTableName}` DROP INDEX `{$indexName}`");
            }

            if ($leadsTable->hasColumn($alias)) {
                $this->addSql("ALTER TABLE `{$leadsTableName}` DROP COLUMN `{$alias}`");
            }
        }

        $this->addSocialField($leadsTable, $leadFieldsTableName, $leadsTableName, 'tiktok', 'TikTok');
        $this->addSocialField($leadsTable, $leadFieldsTableName, $leadsTableName, 'youtube', 'YouTube');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The removed social field data cannot be restored.');
    }

    private function addSocialField(
        Table $leadsTable,
        string $leadFieldsTableName,
        string $leadsTableName,
        string $alias,
        string $label,
    ): void {
        $this->addSql(
            "INSERT INTO `{$leadFieldsTableName}` (
                `is_published`,
                `label`,
                `alias`,
                `type`,
                `field_group`,
                `is_required`,
                `is_fixed`,
                `is_visible`,
                `is_short_visible`,
                `is_listable`,
                `is_publicly_updatable`,
                `is_unique_identifer`,
                `is_index`,
                `field_order`,
                `object`,
                `properties`,
                `column_is_not_created`,
                `column_is_not_removed`,
                `original_is_published_value`,
                `uuid`
            )
            SELECT
                1,
                '{$label}',
                '{$alias}',
                'text',
                'social',
                0,
                0,
                1,
                0,
                1,
                0,
                0,
                0,
                (SELECT COALESCE(MAX(`field_order`), 0) + 1 FROM `{$leadFieldsTableName}` AS `field_order_source` WHERE `object` = 'lead'),
                'lead',
                'a:0:{}',
                0,
                0,
                0,
                UUID()
            WHERE NOT EXISTS (SELECT 1 FROM `{$leadFieldsTableName}` AS `existing_field` WHERE `object` = 'lead' AND `alias` = '{$alias}')"
        );

        if (!$leadsTable->hasColumn($alias)) {
            $this->addSql("ALTER TABLE `{$leadsTableName}` ADD `{$alias}` VARCHAR(191) DEFAULT NULL");
        }

        if (!$this->hasIndexForColumn($leadsTable, $alias)) {
            $this->addSql("CREATE INDEX `{$alias}_search` ON `{$leadsTableName}` (`{$alias}`)");
        }
    }

    private function hasIndexForColumn(Table $table, string $column): bool
    {
        foreach ($table->getIndexes() as $index) {
            $indexedColumns = $index->getIndexedColumns();
            if (1 === count($indexedColumns) && $column === $indexedColumns[0]->getColumnName()->toString()) {
                return true;
            }
        }

        return false;
    }

    private function assertSafeFieldChanges(string $leadFieldsTableName): void
    {
        $fields = $this->connection->fetchAllAssociative(
            "SELECT `alias`, `label`, `type`, `field_group` FROM `{$leadFieldsTableName}` WHERE `object` = 'lead' AND `alias` IN ('googleplus', 'foursquare', 'skype', 'tiktok', 'youtube')"
        );

        foreach ($fields as $field) {
            $alias = $field['alias'];
            if ('text' !== $field['type'] || 'social' !== $field['field_group']) {
                throw new \RuntimeException("Contact field '{$alias}' differs from the default social field. Resolve the alias before upgrading.");
            }

            if (isset(self::REMOVED_FIELD_LABELS[$alias]) && !in_array($field['label'], [self::REMOVED_FIELD_LABELS[$alias], "mautic.lead.field.{$alias}"], true)) {
                throw new \RuntimeException("Contact field '{$alias}' has a custom label. Export or rename the field before upgrading.");
            }
        }

        $segmentsTableName = "{$this->prefix}lead_lists";
        foreach (self::REMOVED_FIELDS as $alias) {
            $aliasLength = strlen($alias);
            $filter      = "%s:5:\"field\";s:{$aliasLength}:\"{$alias}\";%";
            $segments    = $this->connection->fetchAllAssociative(
                "SELECT `id`, `filters` FROM `{$segmentsTableName}` WHERE `filters` LIKE ?",
                [$filter]
            );

            foreach ($segments as $segment) {
                $filters = unserialize($segment['filters'], ['allowed_classes' => false]);
                if (!is_array($filters)) {
                    throw new \RuntimeException("Segment {$segment['id']} has invalid filters. Resolve them before upgrading.");
                }

                foreach ($filters as $segmentFilter) {
                    if (is_array($segmentFilter) && $alias === ($segmentFilter['field'] ?? null) && 'lead' === ($segmentFilter['object'] ?? 'lead')) {
                        throw new \RuntimeException("Segment {$segment['id']} filters on contact field '{$alias}'. Remove that filter before upgrading.");
                    }
                }
            }
        }
    }
}
