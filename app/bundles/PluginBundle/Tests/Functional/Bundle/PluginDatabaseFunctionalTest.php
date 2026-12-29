<?php

declare(strict_types=1);

namespace Mautic\PluginBundle\Tests\Functional\Bundle;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PluginBundle\Entity\Plugin;
use Symfony\Component\Filesystem\Filesystem;

final class PluginDatabaseFunctionalTest extends MauticMysqlTestCase
{
    private const BUNDLE = 'MauticClearbitBundle';

    private const TABLE = 'plugin_prefix_test';

    protected $useCleanupRollback = false;

    private string $prefix;

    private string $migrationsPath;

    private string $envPrefix;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prefix         = (string) self::getContainer()->getParameter('mautic.db_table_prefix');
        $this->migrationsPath = self::getContainer()->getParameter('mautic.application_dir').'/plugins/'.self::BUNDLE.'/Migrations';
        $this->envPrefix      = $_SERVER['MAUTIC_TABLE_PREFIX'];

        // bootstrap.php sets an empty string when the variable is not set
        $_SERVER['MAUTIC_TABLE_PREFIX'] = $_ENV['MAUTIC_TABLE_PREFIX'] = '';
    }

    protected function beforeTearDown(): void
    {
        $_SERVER['MAUTIC_TABLE_PREFIX'] = $_ENV['MAUTIC_TABLE_PREFIX'] = $this->envPrefix;

        (new Filesystem())->remove($this->migrationsPath);

        foreach (array_unique([$this->prefix.self::TABLE, self::TABLE]) as $table) {
            $this->connection->executeStatement("DROP TABLE IF EXISTS `{$table}`");
        }
    }

    public function testPluginUpdateMigratesTableWithConfiguredPrefix(): void
    {
        $this->assertNotSame('', $this->prefix);

        $this->createMigration();

        $plugin = new Plugin();
        $plugin->setName('Clearbit');
        $plugin->setBundle(self::BUNDLE);
        $plugin->setVersion('0.0.1');
        $this->em->persist($plugin);
        $this->em->flush();

        $this->testSymfonyCommand('mautic:plugins:reload');

        $schemaManager = $this->connection->createSchemaManager();
        $this->assertTrue($schemaManager->tablesExist([$this->prefix.self::TABLE]));
        $this->assertFalse($schemaManager->tablesExist([self::TABLE]));
    }

    private function createMigration(): void
    {
        $namespace = 'MauticPlugin\\'.self::BUNDLE.'\\Migrations';
        $table     = self::TABLE;

        (new Filesystem())->dumpFile($this->migrationsPath.'/Version_1_0_0.php', <<<PHP
            <?php

            namespace {$namespace};

            use Doctrine\DBAL\Schema\Schema;
            use Mautic\IntegrationsBundle\Migration\AbstractMigration;

            final class Version_1_0_0 extends AbstractMigration
            {
                protected function isApplicable(Schema \$schema): bool
                {
                    return !\$schema->hasTable(\$this->concatPrefix('{$table}'));
                }

                protected function up(): void
                {
                    \$this->addSql("CREATE TABLE {\$this->concatPrefix('{$table}')} (id INT NOT NULL)");
                }
            }
            PHP);
    }
}
