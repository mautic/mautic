'use strict';

/**
 * Withdraws tracking consent while a page event stays on its way for longer than the withdrawal waits. The withdrawal
 * goes out after ten seconds, and what is still on its way is taken back first: its answer would set Mautic's cookie
 * again after Mautic was told to forget the browser.
 *
 * Usage: node consent-withdrawal-after-the-wait.js <path to the tracking script>
 */
const assert        = require('assert');
const createBrowser = require('./fake-browser');

const wait = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));
const find = (browser, path) => browser.requests.find((request) => request.url.split('?')[0].endsWith(path));

(async () => {
    // A page event that went out as a request
    let browser = createBrowser(process.argv[2]);
    browser.window.mt('send', 'pageview');
    await wait(50);

    let answer = null;
    browser.mautic.withdrawTrackingConsent((success, sent) => {
        answer = {success, sent};
    });

    browser.passTime(9000);
    await wait(50);
    assert.strictEqual(find(browser, '/mtc/withdraw'), undefined, 'the withdrawal still waits before the ten seconds are over');
    assert.notStrictEqual(find(browser, '/mtc/event').aborted, true);

    browser.passTime(1000);
    await wait(50);
    assert.strictEqual(find(browser, '/mtc/event').aborted, true, 'the page event is taken back once the wait is over');
    assert.strictEqual(browser.pixels.length, 0, 'and isn\'t sent again as the tracking image');

    const withdrawal = find(browser, '/mtc/withdraw');
    assert.ok(withdrawal, 'the withdrawal goes out after it');
    assert.ok(browser.requests.indexOf(withdrawal) > browser.requests.indexOf(find(browser, '/mtc/event')));

    withdrawal.respond(200, JSON.stringify({success: 1}));
    assert.deepStrictEqual(answer, {success: true, sent: false});
    assert.strictEqual(browser.cookies.size, 0);
    assert.strictEqual(browser.storage.size, 0);

    // A page event that went out as the tracking image
    browser = createBrowser(process.argv[2]);
    const handled = [];
    browser.window.mt('send', 'pageview', {}, {onload: () => handled.push('onload'), onerror: () => handled.push('onerror')});
    await wait(50);
    find(browser, '/mtc/event').respond(0, '');
    assert.strictEqual(browser.pixels.length, 1);

    browser.mautic.withdrawTrackingConsent();
    browser.passTime(10000);
    await wait(50);

    assert.strictEqual(browser.pixels[0].cancelled, true, 'the image stops loading once the wait is over');
    assert.strictEqual(browser.pixels[0].onload, null, 'and the page hears nothing more about it');
    assert.deepStrictEqual(handled, []);
    assert.ok(find(browser, '/mtc/withdraw'), 'the withdrawal goes out after it');

    // The lookup of the contact that follows an image
    browser = createBrowser(process.argv[2]);
    browser.window.mt('send', 'pageview');
    await wait(50);
    // An answer the script can't use, so the page event goes out as the tracking image
    find(browser, '/mtc/event').respond(500, '');
    browser.pixels[0].onload({type: 'load'});

    const lookup = find(browser, '/mtc');
    assert.ok(lookup, 'the contact is looked up once the image has loaded');

    browser.mautic.withdrawTrackingConsent();
    browser.passTime(10000);
    await wait(50);

    assert.strictEqual(lookup.aborted, true, 'the lookup is taken back once the wait is over');
    assert.ok(find(browser, '/mtc/withdraw'), 'the withdrawal goes out after it');
    assert.strictEqual(browser.cookies.size, 0);
    assert.strictEqual(browser.storage.size, 0);

    // The tracking script keeps timers running
    process.exit(0);
})().catch((error) => {
    console.error(error);
    process.exit(1);
});
