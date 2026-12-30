<?php

declare(strict_types=1);

namespace Acceptance;

final class CampaignToggleQuestionCest
{
    private const ACTIVATE_QUESTION   = 'All scheduled events will execute';
    private const DEACTIVATE_QUESTION = 'Are you sure you want to deactivate this campaign';

    /**
     * The toggle in the campaign list deactivates every campaign that is not already inactive, so only an inactive campaign
     * may ask the question about activating it.
     */
    public function campaignToggleAsksAboutWhatItDoes(\AcceptanceTester $I): void
    {
        $questionsByCampaign = [
            [$this->createCampaign($I, 'Running campaign'), self::DEACTIVATE_QUESTION],
            [$this->createCampaign($I, 'Ended campaign', ['publish_down' => '2020-01-01 00:00:00']), self::DEACTIVATE_QUESTION],
            [$this->createCampaign($I, 'Campaign that has not started', ['publish_up' => '2099-01-01 00:00:00']), self::DEACTIVATE_QUESTION],
            [$this->createCampaign($I, 'Inactive campaign', ['is_published' => 0]), self::ACTIVATE_QUESTION],
        ];

        $I->login();
        $I->amOnPage('/s/campaigns');

        foreach ($questionsByCampaign as [$campaignId, $question]) {
            $toggle = sprintf('.toggle-publish-status[data-item-id="%d"]', $campaignId);
            $I->waitForElementClickable($toggle, \AcceptanceTester::TIMEOUT);
            $I->click($toggle);
            $I->waitForElementVisible('.confirmation-modal .modal-title', \AcceptanceTester::TIMEOUT);
            $I->see($question, '.confirmation-modal .modal-title');
            $I->waitForElementClickable('.confirmation-modal .btn-primary', \AcceptanceTester::TIMEOUT);
            $I->click('.confirmation-modal .btn-primary');
            $I->waitForElementNotVisible('.confirmation-modal', \AcceptanceTester::TIMEOUT);
        }
    }

    /**
     * Creates a campaign that is active and has no dates, unless the given columns say otherwise, and returns its ID.
     *
     * @param array<string, int|string> $columns
     */
    private function createCampaign(\AcceptanceTester $I, string $name, array $columns = []): int
    {
        return (int) $I->haveInDatabase('test_campaigns', $columns + [
            'name'            => $name,
            'is_published'    => 1,
            'allow_restart'   => 0,
            'version'         => 1,
            'canvas_settings' => 'a:0:{}',
        ]);
    }
}
