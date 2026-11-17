<?php

declare(strict_types=1);

namespace Acceptance;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;

final class HoldToConfirmCest
{
    private const BUTTON = '#reset-dismissed-tips';
    private ?string $dismissedTips = null;

    public function _before(\AcceptanceTester $I): void
    {
        $I->login();
        $I->amOnPage('/s/account');
        $I->waitForElementVisible(self::BUTTON, \AcceptanceTester::TIMEOUT);
        $this->dismissedTips = $I->executeJS('return localStorage.getItem("dismissedElements");');
        $I->executeJS('localStorage.setItem("dismissedElements", arguments[0]); Mautic.dismissedElements = JSON.parse(arguments[0]);', ['["hold-confirm-tip"]']);
    }

    public function _after(\AcceptanceTester $I): void
    {
        $I->executeInSelenium(static function (RemoteWebDriver $driver): void {
            $driver->action()->release()->perform();
        });
        $I->executeJS('if (arguments[0] === null) localStorage.removeItem("dismissedElements"); else localStorage.setItem("dismissedElements", arguments[0]); Mautic.dismissedElements = JSON.parse(arguments[0]) || [];', [$this->dismissedTips]);
    }

    public function holdingButtonRestartsDismissedTips(\AcceptanceTester $I): void
    {
        $I->executeJS('window.matchMedia = (query) => ({matches: query === "(prefers-reduced-motion: reduce)"});');
        $I->executeInSelenium(static function (RemoteWebDriver $driver): void {
            $driver->action()->clickAndHold($driver->findElement(WebDriverBy::cssSelector(self::BUTTON)))->perform();
        });
        $I->waitForJS('return localStorage.getItem("dismissedElements") === "[]";', \AcceptanceTester::TIMEOUT);
        $I->seeElement('[data-component="hold-to-confirm"][data-state="confirmed"]');
        $I->waitForElement('[data-component="hold-to-confirm"][data-state="idle"]', \AcceptanceTester::TIMEOUT);
        $I->assertStringContainsString($I->grabTextFrom('[data-idle-label]'), $I->grabAttributeFrom(self::BUTTON, 'aria-label'));
    }
}
