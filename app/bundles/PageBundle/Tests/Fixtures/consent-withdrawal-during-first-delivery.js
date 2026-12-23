'use strict';

/**
 * Withdraws tracking consent while the first page event is still on its way. The answer to that event sets Mautic's
 * cookie again, so the withdrawal has to go out after it, and the answer must not store anything on the site.
 *
 * Usage: node consent-withdrawal-during-first-delivery.js <path to the tracking script>
 */
const assert        = require('assert');
const createBrowser = require('./fake-browser');

const {window, document, mautic, requests, storage} = createBrowser(process.argv[2]);

const find = (path) => requests.find((request) => request.url.includes(path));
const wait = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

(async () => {
    window.mt('send', 'pageview');
    await wait(50);

    const pageEvent = find('/mtc/event');
    assert.ok(pageEvent, 'the first page event is on its way');

    let confirmed = null;
    mautic.withdrawTrackingConsent((success) => {
        confirmed = success;
    });
    await wait(50);

    assert.strictEqual(find('/mtc/withdraw'), undefined, 'the withdrawal waits for the page event that is still on its way');
    assert.strictEqual(confirmed, null, 'nothing is confirmed before Mautic answered');

    pageEvent.respond(200, JSON.stringify({success: 1, id: 5, sid: 'late-device', device_id: 'late-device', events: []}));

    assert.strictEqual(document.cookie, '', 'an answer that comes after the withdrawal stores no cookie on the site');
    assert.strictEqual(storage.size, 0, 'nor anything in the local storage');

    await wait(50);

    const withdrawal = find('/mtc/withdraw');
    assert.ok(withdrawal, 'the withdrawal goes out once the page event was answered');
    assert.ok(requests.indexOf(withdrawal) > requests.indexOf(pageEvent), 'so Mautic gets it with the cookie that answer has set');

    withdrawal.respond(200, JSON.stringify({success: 1}));

    assert.strictEqual(confirmed, true, 'the callback hears that Mautic confirmed it');
    assert.strictEqual(document.cookie, '');
    assert.strictEqual(storage.size, 0);
    assert.strictEqual(requests.filter((request) => request.url.includes('/mtc/event')).length, 1, 'no further page event is sent');

    // The tracking script keeps timers running
    process.exit(0);
})().catch((error) => {
    console.error(error);
    process.exit(1);
});
