<?php

namespace Acceptance;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\WebDriverBy;
use Step\Acceptance\MenuStep;

final class MenuNavigationCest
{
    private const RESET_BUTTON = '#reset-dismissed-tips';
    private const TIP_ID = 'hold-to-confirm-test-tip';
    private const HOLDING_RING = '[data-component="hold-to-confirm"][data-state="holding"] .hold-to-confirm__ring';
    private const CONFIRMED = '[data-component="hold-to-confirm"][data-state="confirmed"]';
    private const IDLE = '[data-component="hold-to-confirm"][data-state="idle"]';
    private const REDUCED_MOTION = '(prefers-reduced-motion: reduce)';

    private bool $holdTestPrepared = false;
    private ?string $dismissedTips = null;

    public function _before(\AcceptanceTester $I, MenuStep $menuStep): void
    {
        $menuStep->loginAsAdmin($I);
    }

    public function _after(\AcceptanceTester $I): void
    {
        if (!$this->holdTestPrepared) {
            return;
        }

        $I->executeInSelenium(static function (RemoteWebDriver $driver): void {
            $driver->action()->release()->perform();
        });
        $I->executeJS(<<<'JS'
const state = window.__holdToConfirmTestState;
if (!state) return;
document.getElementById(arguments[0])?.remove();
if (Mautic.dismissedStyle && Mautic.dismissedStyle !== state.dismissedStyle) Mautic.dismissedStyle.remove();
Mautic.dismissedElements = state.dismissedElements;
Mautic.dismissedStyle = state.dismissedStyle;
window.matchMedia = state.matchMedia;
if (arguments[1] === null) localStorage.removeItem("dismissedElements");
else localStorage.setItem("dismissedElements", arguments[1]);
delete window.__holdToConfirmTestState;
JS, [self::TIP_ID, $this->dismissedTips]);
    }

    public function ensureManageGroupsHighlights(MenuStep $menuStep): void
    {
        $menuStep->navigateToManageGroups();
    }

    public function holdingButtonRestartsDismissedTips(\AcceptanceTester $I): void
    {
        $I->amOnPage('/s/account');
        $I->waitForElementVisible(self::RESET_BUTTON, \AcceptanceTester::TIMEOUT);
        $this->dismissedTips = $I->executeJS('return localStorage.getItem("dismissedElements");');
        $this->holdTestPrepared = true;
        $I->executeJS(<<<'JS'
window.__holdToConfirmTestState = {
    dismissedElements: Mautic.dismissedElements,
    dismissedStyle: Mautic.dismissedStyle,
    matchMedia: window.matchMedia,
    nativeMatchMedia: window.matchMedia.bind(window)
};
Mautic.dismissedElements = [];
Mautic.dismissedStyle = null;
localStorage.setItem("dismissedElements", "[]");
const tip = document.createElement("div");
tip.id = arguments[0];
tip.className = tip.id;
const dismissButton = document.createElement("button");
dismissButton.setAttribute("user-dismiss", tip.className);
tip.appendChild(dismissButton);
document.body.appendChild(tip);
Mautic.dismissElement(tip.id);
window.matchMedia = (query) => query === arguments[1] ? {matches: false} : window.__holdToConfirmTestState.nativeMatchMedia(query);
JS, [self::TIP_ID, self::REDUCED_MOTION]);

        $this->holdAndAssertDismissedTipsAreRestored($I, false);
        $I->executeJS(<<<'JS'
Mautic.dismissElement(arguments[0]);
window.matchMedia = (query) => query === arguments[1] ? {matches: true} : window.__holdToConfirmTestState.nativeMatchMedia(query);
JS, [self::TIP_ID, self::REDUCED_MOTION]);
        $this->holdAndAssertDismissedTipsAreRestored($I, true);
    }

    private function holdAndAssertDismissedTipsAreRestored(\AcceptanceTester $I, bool $reducedMotion): void
    {
        $I->executeInSelenium(static function (RemoteWebDriver $driver): void {
            $driver->action()->clickAndHold($driver->findElement(WebDriverBy::cssSelector(self::RESET_BUTTON)))->perform();
        });

        if ($reducedMotion) {
            $I->waitForJS('return document.querySelector('.json_encode(self::HOLDING_RING, JSON_THROW_ON_ERROR).').style.opacity === \'1\';', \AcceptanceTester::TIMEOUT);
        }

        $I->waitForElement(self::CONFIRMED, \AcceptanceTester::TIMEOUT);
        $I->waitForJS('return localStorage.getItem("dismissedElements") === "[]" && Mautic.dismissedElements.length === 0 && getComputedStyle(document.getElementById("'.self::TIP_ID.'")).display !== "none";', \AcceptanceTester::TIMEOUT);
        $I->executeInSelenium(static function (RemoteWebDriver $driver): void {
            $driver->action()->release()->perform();
        });
        $I->waitForElement(self::IDLE, \AcceptanceTester::TIMEOUT);
        $I->assertStringContainsString($I->grabTextFrom('[data-idle-label]'), $I->grabAttributeFrom(self::RESET_BUTTON, 'aria-label'));
    }
}
