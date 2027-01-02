'use strict';

/**
 * Withdraws tracking consent and leaves the page while the withdrawal still waits for a page event that is on its
 * way. The browser delivers a beacon after the page is gone, so the withdrawal goes out as one right away.
 *
 * Usage: node consent-withdrawal-leaving-the-page.js <path to the tracking script>
 */
const assert        = require('assert');
const createBrowser = require('./fake-browser');

const {window, document, mautic, requests, storage, beacons, leavePage} = createBrowser(process.argv[2]);

const find = (path) => requests.find((request) => request.url.includes(path));
const wait = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

(async () => {
    document.cookie = 'mautic_device_id=site-device; path=/';
    storage.set('mtc_id', '5');
    storage.set('mautic_device_id', 'site-device');

    window.mt('send', 'pageview');
    await wait(50);
    assert.ok(find('/mtc/event'), 'a page event is on its way');

    let called = false;
    mautic.withdrawTrackingConsent(() => {
        called = true;
    });
    await wait(50);
    assert.strictEqual(find('/mtc/withdraw'), undefined, 'the withdrawal waits for it');

    leavePage();

    assert.strictEqual(beacons.length, 1, 'leaving the page sends the withdrawal as a beacon');
    assert.strictEqual(beacons[0].data, 'mautic_device_id=site-device');
    assert.strictEqual(storage.size, 0, 'and no identifier stays on the site');
    assert.strictEqual(document.cookie, '');

    leavePage();
    find('/mtc/event').respond(200, JSON.stringify({success: 1, id: 5, sid: 'late-device', device_id: 'late-device', events: []}));
    await wait(50);

    assert.strictEqual(beacons.length, 1, 'it is sent once');
    assert.strictEqual(find('/mtc/withdraw'), undefined, 'and not again as a request');
    assert.strictEqual(document.cookie, '', 'the late answer stores nothing');
    assert.strictEqual(called, false);

    // The tracking script keeps timers running
    process.exit(0);
})().catch((error) => {
    console.error(error);
    process.exit(1);
});
