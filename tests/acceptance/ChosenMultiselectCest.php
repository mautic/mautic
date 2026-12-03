<?php

declare(strict_types=1);

namespace Acceptance;

final class ChosenMultiselectCest
{
    public function multiselectKeepsItsHeightWhenFocusLeaves(\AcceptanceTester $I): void
    {
        $I->amOnPage('/s/login');
        $I->waitForJS("return typeof window.Mautic?.activateChosenSelect === 'function' && typeof window.mQuery?.fn.chosen === 'function';", \AcceptanceTester::TIMEOUT);

        /** @var array{opened: bool, closed: bool, stableHeight: bool} $result */
        $result = $I->executeAsyncJS(<<<'JS'
const done = arguments[arguments.length - 1];
const fixture = document.createElement('div');
const select = document.createElement('select');
const nextField = document.createElement('input');
select.multiple = true;
select.add(new Option('Selected option', 'selected', true, true));
select.add(new Option('Other option', 'other'));
fixture.append(select, nextField);
document.body.append(fixture);

Mautic.activateChosenSelect(select);
const chosen = select.nextElementSibling;
const choices = chosen.querySelector('.chosen-choices');
const originalHeight = choices.getBoundingClientRect().height;
mQuery(select).trigger('chosen:open');

setTimeout(() => {
    const opened = chosen.classList.contains('chosen-with-drop');
    let stableHeight = choices.getBoundingClientRect().height === originalHeight;
    nextField.focus();
    nextField.click();
    const startedAt = performance.now();

    function measureBlur(timestamp) {
        stableHeight = choices.getBoundingClientRect().height === originalHeight && stableHeight;
        if (timestamp - startedAt < 400) {
            requestAnimationFrame(measureBlur);
            return;
        }

        const closed = !chosen.classList.contains('chosen-container-active');
        mQuery(select).chosen('destroy');
        fixture.remove();
        done({opened, closed, stableHeight});
    }
    requestAnimationFrame(measureBlur);
}, 100);
JS);

        $I->assertTrue($result['opened'], 'The multiselect should open.');
        $I->assertTrue($result['closed'], 'The multiselect should close when clicking away.');
        $I->assertTrue($result['stableHeight'], 'The multiselect should keep its height while opening and losing focus.');
    }
}
