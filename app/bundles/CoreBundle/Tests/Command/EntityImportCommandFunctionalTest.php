<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Command;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Symfony\Component\Console\Command\Command;

final class EntityImportCommandFunctionalTest extends MauticMysqlTestCase
{
    public function testSkippedImagesAreNamed(): void
    {
        $zipPath = sys_get_temp_dir().'/entity_import_'.bin2hex(random_bytes(8)).'.zip';
        $zip     = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::CREATE);
        $zip->addFromString('entity_data.json', '[{"campaign": [], "dependencies": []}]');
        $zip->addFromString('assets/broken.svg', 'not XML');
        $zip->close();

        $commandTester = $this->testSymfonyCommand('mautic:entity:import', ['--entity' => 'campaign', '--file' => $zipPath]);
        unlink($zipPath);

        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('The image broken.svg was not imported, because it is not a valid SVG file or is too large.', $commandTester->getDisplay());
    }
}
