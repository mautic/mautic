<?php

declare(strict_types=1);

namespace Mautic\PluginBundle\Tests\Functional\Bundle;

use Mautic\CoreBundle\Helper\BundleHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PluginBundle\Entity\Plugin;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;

final class PluginDatabaseFunctionalTest extends MauticMysqlTestCase
{
    private const BUNDLE = 'PrefixFixtureBundle';

    private const TABLE = 'plugin_prefix_test';

    protected $useCleanupRollback = false;

    private string $envPrefix;

    private string $migrationFile;

    protected function setUp(): void
    {
        parent::setUp();

        // the bundle helper must be replaced before other services use it
        $this->setUpSymfony($this->configParams);
        self::getContainer()->set('mautic.helper.bundle', new BundleHelper(
            self::getContainer()->getParameter('mautic.bundles'),
            self::getContainer()->getParameter('mautic.plugin.bundles') + [
                self::BUNDLE => [
                    'base'      => 'PrefixFixture',
                    'bundle'    => self::BUNDLE,
                    'namespace' => 'MauticPlugin\\'.self::BUNDLE,
                    'directory' => $this->getPluginDirectory(),
                    'config'    => ['name' => 'Prefix fixture', 'version' => '1.0.0'],
                ],
            ]
        ));
    }

    protected function beforeTearDown(): void
    {
        if (!isset($this->migrationFile)) {
            return;
        }

        $_SERVER['MAUTIC_TABLE_PREFIX'] = $_ENV['MAUTIC_TABLE_PREFIX'] = $this->envPrefix;

        if (is_file($this->migrationFile)) {
            unlink($this->migrationFile);
        }

        // rmdir() only removes empty directories
        foreach ([dirname($this->migrationFile), dirname($this->migrationFile, 2)] as $directory) {
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }

        foreach ([MAUTIC_TABLE_PREFIX, '', 'env_'.MAUTIC_TABLE_PREFIX] as $prefix) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS '.$prefix.self::TABLE);
        }
    }

    #[DataProvider('envPrefixProvider')]
    public function testPluginUpdateMigratesTableWithConfiguredPrefix(string $envPrefixFormat): void
    {
        $prefix = (string) self::getContainer()->getParameter('mautic.db_table_prefix');

        $this->createFixturePlugin();
        $_SERVER['MAUTIC_TABLE_PREFIX'] = $_ENV['MAUTIC_TABLE_PREFIX'] = sprintf($envPrefixFormat, $prefix);

        $this->testSymfonyCommand('mautic:plugins:reload');

        $tables = array_filter(
            $this->connection->createSchemaManager()->listTableNames(),
            fn (string $table): bool => str_ends_with($table, self::TABLE)
        );
        $this->assertSame([$prefix.self::TABLE], array_values($tables));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function envPrefixProvider(): iterable
    {
        // bootstrap.php sets an empty string when the variable is not set
        yield 'env variable not set' => [''];
        yield 'env variable with another prefix' => ['env_%s'];
    }

    private function createFixturePlugin(): void
    {
        $directory       = $this->getPluginDirectory();
        $namespace       = 'MauticPlugin\\'.self::BUNDLE.'\\Migrations';
        $table           = self::TABLE;
        $this->envPrefix = $_SERVER['MAUTIC_TABLE_PREFIX'];

        $this->assertDirectoryDoesNotExist($directory);
        $this->migrationFile = $directory.'/Migrations/Version_1_0_0.php';
        (new Filesystem())->dumpFile($this->migrationFile, <<<PHP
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

        $plugin = new Plugin();
        $plugin->setName('Prefix fixture');
        $plugin->setBundle(self::BUNDLE);
        $plugin->setVersion('0.0.1');
        $this->em->persist($plugin);
        $this->em->flush();
    }

    private function getPluginDirectory(): string
    {
        return self::getContainer()->getParameter('mautic.application_dir').'/plugins/'.self::BUNDLE;
    }
}
