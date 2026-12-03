<?php

declare(strict_types=1);

namespace Acceptance;

final class ChosenMultiselectCest
{
    public function multiselectKeepsItsHeightWhenFocusLeaves(\AcceptanceTester $I): void
    {
        $I->amOnPage('/s/login');
        $I->waitForJS("return typeof window.Mautic?.activateChosenSelect === 'function' && typeof window.mQuery?.fn.chosen === 'function';", \AcceptanceTester::TIMEOUT);

        $I->executeJS(<<<'JS'
const fixture = document.createElement('div');
const select = document.createElement('select');
const nextField = document.createElement('input');
fixture.id = 'chosen-multiselect-fixture';
fixture.style.cssText = 'display: grid; grid-template-columns: minmax(0, 1fr) max-content; align-items: start; gap: 1rem;';
nextField.id = 'chosen-multiselect-next-field';
select.multiple = true;
select.add(new Option('Selected option', 'selected', true, true));
select.add(new Option('Other option', 'other'));
fixture.append(select, nextField);
document.body.append(fixture);

Mautic.activateChosenSelect(select);
const chosen = select.nextElementSibling;
const choices = chosen.querySelector('.chosen-choices');
const originalHeight = choices.getBoundingClientRect().height;
let clickStartedAt;
nextField.addEventListener('pointerdown', () => {
    clickStartedAt = performance.now();
}, {once: true});

function measureHeight(timestamp) {
    if (choices.getBoundingClientRect().height !== originalHeight) {
        fixture.dataset.heightChanged = 'true';
    }
    // Sample through the closing transition even if WebDriver takes time to click.
    if (clickStartedAt !== undefined && timestamp - clickStartedAt >= 400) {
        fixture.dataset.measurementComplete = 'true';
        return;
    }
    requestAnimationFrame(measureHeight);
}
requestAnimationFrame(measureHeight);
mQuery(select).trigger('chosen:open');
JS);

        $I->waitForJS('return document.querySelector("#chosen-multiselect-fixture .chosen-with-drop") !== null;', \AcceptanceTester::TIMEOUT);
        $I->waitForElementClickable('#chosen-multiselect-next-field', \AcceptanceTester::TIMEOUT);
        $I->click('#chosen-multiselect-next-field');
        $I->waitForJS('return document.querySelector("#chosen-multiselect-fixture[data-measurement-complete]") !== null;', \AcceptanceTester::TIMEOUT);

        /** @var array{closed: bool, stableHeight: bool} $result */
        $result = $I->executeJS(<<<'JS'
const fixture = document.getElementById('chosen-multiselect-fixture');
const closed = fixture.querySelector('.chosen-with-drop, .chosen-container-active') === null;
const stableHeight = fixture.dataset.heightChanged !== 'true';
mQuery(fixture.querySelector('select')).chosen('destroy');
fixture.remove();

return {closed, stableHeight};
JS);

        $I->assertTrue($result['closed'], 'The multiselect should close when clicking away.');
        $I->assertTrue($result['stableHeight'], 'The multiselect should keep its height while opening and losing focus.');
    }
}
