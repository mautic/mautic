<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Unit\Helper;

use Mautic\CampaignBundle\Helper\CampaignSearchScopeProvider;
use Mautic\CampaignBundle\Model\CampaignModel;
use Mautic\CoreBundle\Tests\Unit\Helper\SearchScopeProviderTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AllowMockObjectsWithoutExpectations]
final class CampaignSearchScopeProviderTest extends SearchScopeProviderTestCase
{
    protected function createProvider(): CampaignSearchScopeProvider
    {
        $campaignModel = $this->createMock(CampaignModel::class);
        $translator    = $this->createMock(TranslatorInterface::class);

        $translator->method('trans')
            ->willReturnCallback(static fn (string $key): string => match ($key) {
                'mautic.core.search.scope.standard' => 'Standard',
                'mautic.core.searchcommand.ismine' => 'is:mine',
                'mautic.campaign.campaign.searchcommand.source.segment' => 'source:segment',
                'mautic.campaign.campaign.searchcommand.source.form' => 'source:form',
                default => $key,
            });

        $campaignModel->method('getCommandList')
            ->willReturn([
                'mautic.core.searchcommand.ismine',
                'mautic.campaign.campaign.searchcommand.source.segment',
                'mautic.campaign.campaign.searchcommand.source.form',
            ]);

        return new CampaignSearchScopeProvider($campaignModel, $translator);
    }

    protected function expectedDynamicCommands(): array
    {
        return ['is:mine'];
    }

    public function testGetScopesExcludesQuickFilterSourceCommands(): void
    {
        $commands = array_column($this->getScopes(), 'command');

        $this->assertNotContains('source:segment', $commands);
        $this->assertNotContains('source:form', $commands);
    }
}
