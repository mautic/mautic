'use strict';

/**
 * Withdraws tracking consent while a page event is on its way as the tracking image. That is how page events travel
 * from a site on another domain with Mautic's default CORS settings: the request is refused and the image is loaded
 * instead. The image sets Mautic's cookie again, so the withdrawal has to go out after it as well.
 *
 * Usage: node consent-withdrawal-during-tracking-image.js <path to the tracking script>
 */
const assert        = require('assert');
const createBrowser = require('./fake-browser');

const {window, mautic, requests, pixels, beacons} = createBrowser(process.argv[2]);

const find = (path) => requests.find((request) => request.url.includes(path));
const wait = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

(async () => {
    const handled = [];
    window.mt('send', 'pageview', {}, {
        onload: () => handled.push('onload'),
        onerror: () => handled.push('onerror'),
    });
    await wait(50);

    // What the browser reports when the CORS answer is missing
    find('/mtc/event').respond(0, '');

    assert.strictEqual(pixels.length, 1, 'the page event goes out as the tracking image');
    assert.ok(pixels[0].url.includes('mtracking.gif'));

    let answer = null;
    mautic.withdrawTrackingConsent((success, sent) => {
        answer = {success, sent};
    });
    await wait(50);

    assert.strictEqual(find('/mtc/withdraw'), undefined, 'the withdrawal waits for the image that is still loading');
    assert.strictEqual(beacons.length, 0);
    assert.strictEqual(answer, null);

    let delivered = 0;
    window.document.addEventListener('mauticPageEventDelivered', () => delivered++);
    pixels[0].onload({type: 'load'});

    assert.strictEqual(delivered, 1, 'the page still hears that the event was delivered');
    assert.deepStrictEqual(handled, ['onload'], 'and the handler the page passed for the image still runs');

    await wait(50);

    const withdrawal = find('/mtc/withdraw');
    assert.ok(withdrawal, 'the withdrawal goes out once the image has loaded');

    withdrawal.respond(0, '');
    assert.strictEqual(beacons.length, 1, 'and reaches Mautic as a beacon, after the image');
    assert.deepStrictEqual(answer, {success: false, sent: true});

    // An image that fails or is cancelled releases the withdrawal just the same
    for (const outcome of ['onerror', 'onabort']) {
        const browser = createBrowser(process.argv[2]);
        browser.window.mt('send', 'pageview');
        await wait(50);
        browser.requests.find((request) => request.url.includes('/mtc/event')).respond(0, '');
        browser.mautic.withdrawTrackingConsent();
        await wait(50);
        assert.strictEqual(browser.requests.find((request) => request.url.includes('/mtc/withdraw')), undefined);

        browser.pixels[0][outcome]({type: outcome.slice(2)});
        await wait(50);
        assert.ok(browser.requests.find((request) => request.url.includes('/mtc/withdraw')), 'the withdrawal goes out after ' + outcome);
    }

    // The tracking script keeps timers running
    process.exit(0);
})().catch((error) => {
    console.error(error);
    process.exit(1);
});
