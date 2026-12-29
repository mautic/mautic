<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Functional\Command;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\CampaignRepository;
use Mautic\CoreBundle\Command\EntityExportCommand;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;

final class EntityExportCommandTest extends MauticMysqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createTestCampaign();
    }

    public function createTestCampaign(): void
    {
        $campaign = new Campaign();
        $campaign->setName('Test Campaign');
        $campaign->setDescription('A campaign for testing purposes.');
        $this->em->persist($campaign);
        $this->em->flush();
    }

    public function testExecuteFailsWithoutEntityOrId(): void
    {
        $response = $this->testSymfonyCommand(EntityExportCommand::COMMAND_NAME, [
            '--entity' => '',
            '--id'     => '',
        ]);

        $this->assertStringContainsString('You must specify the entity and at least one valid entity ID.', $response->getDisplay());
        $this->assertSame(1, $response->getStatusCode());
    }

    public function testExecuteDispatchesEvent(): void
    {
        $entityName = 'campaign';
        $entityId   = $this->getTestCampaignId();

        $response = $this->testSymfonyCommand(EntityExportCommand::COMMAND_NAME, [
            '--entity'    => $entityName,
            '--id'        => (string) $entityId,
            '--json-only' => true,
        ]);

        $this->assertStringContainsString('"id": '.$entityId, $response->getDisplay());
        $this->assertSame(0, $response->getStatusCode());
    }

    public function testZipFileOptionCreatesZip(): void
    {
        $entityName = 'campaign';
        $entityId   = $this->getTestCampaignId();

        $response = $this->testSymfonyCommand(EntityExportCommand::COMMAND_NAME, [
            '--entity'   => $entityName,
            '--id'       => (string) $entityId,
            '--zip-file' => true,
        ]);

        $this->assertStringContainsString('.zip', $response->getDisplay());
        $this->assertSame(0, $response->getStatusCode());
        $this->assertSame(0600, fileperms(sys_get_temp_dir().'/entity_data.zip') & 0777, 'Only the owner must be able to read the export.');
    }

    private function getTestCampaignId(): int
    {
        $campaign = $this->getService(CampaignRepository::class)->findOneBy(['name' => 'Test Campaign']);

        return $campaign->getId();
    }
}
