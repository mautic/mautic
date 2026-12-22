<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\Controller;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Migrations\Exception\SkipMigration;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\FormBundle\Entity\Submission;
use Mautic\LeadBundle\Entity\PointsChangeLog;
use Mautic\Migrations\Version20261213180615;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sites installed before Mautic 5.1 keep NOT NULL ip_id columns, which an untracked submission leaves empty.
 */
final class UntrackedSubmissionOnOldIpColumnsFunctionalTest extends MauticMysqlTestCase
{
    private const USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) Version/17.5 Safari/605.1.15';

    private const IP_TABLE_NAMES = [Submission::TABLE_NAME, PointsChangeLog::TABLE_NAME];

    protected $useCleanupRollback = false;

    private string $tablePrefix;

    /**
     * Clears the IP addresses an earlier test cached as trackable, and gives both ip_id columns the shape they have on sites installed before Mautic 5.1.
     */
    protected function setUp(): void
    {
        parent::setUp();

        self::getContainer()->get(IpLookupHelper::class)->reset();
        $this->tablePrefix = self::getContainer()->getParameter('mautic.db_table_prefix');

        foreach (self::IP_TABLE_NAMES as $tableName) {
            $this->setIpColumnShape($tableName, true);
        }
    }

    /**
     * Puts back the ip_id columns a fresh install has.
     */
    protected function beforeTearDown(): void
    {
        foreach (self::IP_TABLE_NAMES as $tableName) {
            $this->setIpColumnShape($tableName, false);
        }
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function untrackedVisitorProvider(): iterable
    {
        yield 'Do Not Track' => [['HTTP_DNT' => '1']];
        yield 'bot user agent' => [['HTTP_USER_AGENT' => 'Googlebot/2.1 (+http://www.google.com/bot.html)']];
    }

    /**
     * Checks that an untracked submission and its points change are saved once the migration ran.
     *
     * @param array<string, string> $server the request headers that make the visitor untracked
     */
    #[DataProvider('untrackedVisitorProvider')]
    public function testUntrackedSubmissionIsSavedAfterTheMigration(array $server): void
    {
        $this->runMigration();
        $formId = $this->createFormThatChangesPoints();

        $this->logoutUser();
        $this->submitForm($formId, $server + ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => self::USER_AGENT]);

        $this->em->clear();
        $submission = $this->em->getRepository(Submission::class)->findOneBy(['form' => $formId]);
        $this->assertInstanceOf(Submission::class, $submission);
        $this->assertNotInstanceOf(IpAddress::class, $submission->getIpAddress());

        $pointsChangeLogs = $this->em->getRepository(PointsChangeLog::class)->findBy(['lead' => $submission->getLead()]);
        $this->assertCount(1, $pointsChangeLogs);
        $this->assertNotInstanceOf(IpAddress::class, $pointsChangeLogs[0]->getIpAddress());
        $this->assertSame(3, $submission->getLead()?->getPoints());
    }

    /**
     * Checks that the migration is skipped once both ip_id columns accept NULL.
     */
    public function testMigrationIsSkippedOnceBothIpColumnsAcceptNull(): void
    {
        $this->runMigration();

        $this->expectException(SkipMigration::class);

        $this->createMigration()->preUp($this->getIpTablesSchema());
    }

    /**
     * Runs the migration's statements against the test database.
     */
    private function runMigration(): void
    {
        $migration = $this->createMigration();
        $schema    = $this->getIpTablesSchema();

        $migration->preUp($schema);
        $migration->up($schema);

        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }

    /**
     * Creates the migration on the test connection.
     *
     * @return Version20261213180615 the migration with the test table prefix
     */
    private function createMigration(): Version20261213180615
    {
        $migration = new Version20261213180615($this->connection, new NullLogger());
        $migration->setPrefix($this->tablePrefix);

        return $migration;
    }

    /**
     * Reads both tables that hold an ip_id column from the test database.
     *
     * @return Schema the schema holding both tables
     */
    private function getIpTablesSchema(): Schema
    {
        $schemaManager = $this->connection->createSchemaManager();

        return new Schema(array_map(
            fn (string $tableName): Table => $schemaManager->introspectTable($this->tablePrefix.$tableName),
            self::IP_TABLE_NAMES
        ));
    }

    /**
     * Sets the ip_id column to NOT NULL with a foreign key that has no ON DELETE rule, as before Mautic 5.1, or back to the mapping.
     *
     * @param string $tableName    the table name without the prefix
     * @param bool   $isPre51Shape true for the shape before Mautic 5.1
     */
    private function setIpColumnShape(string $tableName, bool $isPre51Shape): void
    {
        $table          = $this->tablePrefix.$tableName;
        $foreignKeyName = $this->getIpForeignKeyName($table);

        $this->connection->executeStatement("ALTER TABLE {$table} DROP FOREIGN KEY {$foreignKeyName}");
        $this->connection->executeStatement("ALTER TABLE {$table} MODIFY ip_id INT UNSIGNED ".($isPre51Shape ? 'NOT NULL' : 'DEFAULT NULL'));
        $this->connection->executeStatement(
            "ALTER TABLE {$table} ADD CONSTRAINT {$foreignKeyName} FOREIGN KEY (ip_id) REFERENCES {$this->tablePrefix}ip_addresses (id)".($isPre51Shape ? '' : ' ON DELETE SET NULL')
        );
    }

    /**
     * Finds the name of the table's foreign key on ip_id.
     *
     * @param string $table the prefixed table name
     *
     * @return string the foreign key name
     */
    private function getIpForeignKeyName(string $table): string
    {
        foreach ($this->connection->createSchemaManager()->listTableForeignKeys($table) as $foreignKey) {
            if (['ip_id'] === $foreignKey->getLocalColumns()) {
                return $foreignKey->getName();
            }
        }

        $this->fail("{$table} has no foreign key on ip_id");
    }

    /**
     * Creates a published form with an email field and a form action that adds 3 points.
     *
     * @return int the form ID
     */
    private function createFormThatChangesPoints(): int
    {
        $this->client->request(Request::METHOD_POST, '/api/forms/new', [
            'name'        => 'Points form',
            'formType'    => 'standalone',
            'isPublished' => true,
            'fields'      => [[
                'label'        => 'Email',
                'type'         => 'email',
                'alias'        => 'email',
                'mappedObject' => 'contact',
                'mappedField'  => 'email',
            ]],
            'actions'     => [[
                'name'       => 'Add points',
                'type'       => 'lead.pointschange',
                'properties' => ['operator' => 'plus', 'points' => 3],
            ]],
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        return (int) json_decode((string) $this->client->getResponse()->getContent(), true)['form']['id'];
    }

    /**
     * Opens the form page and submits it with an email address.
     *
     * @param int                   $formId the form ID
     * @param array<string, string> $server the request headers
     */
    private function submitForm(int $formId, array $server): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, "/form/{$formId}", [], [], $server);
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('form[id=mauticform_pointsform]')->form();
        $form->setValues(['mauticform[email]' => 'visitor@example.com']);
        $this->client->submit($form, [], $server);
        $this->assertResponseIsSuccessful();
    }
}
