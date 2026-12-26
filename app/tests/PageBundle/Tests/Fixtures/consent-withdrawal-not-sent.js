'use strict';

/**
 * Withdraws tracking consent in a browser that can send nothing: the request is refused and there is no beacon.
 * Mautic never heard of it, so the device ID stays on the site and the call can be repeated with it.
 *
 * Usage: node consent-withdrawal-not-sent.js <path to the tracking script>
 */
const assert        = require('assert');
const createBrowser = require('./fake-browser');

const {window, document, mautic, requests, storage} = createBrowser(process.argv[2]);

window.navigator.sendBeacon = () => false;

document.cookie = 'mautic_device_id=site-device; path=/';
document.cookie = 'mtc_id=5; path=/';
storage.set('mtc_id', '5');
storage.set('mautic_device_id', 'stored-device');

const withdrawals = () => requests.filter((request) => request.url.includes('/mtc/withdraw'));
const wait        = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

(async () => {
    let answer = null;
    mautic.withdrawTrackingConsent((success, sent) => {
        answer = {success, sent};
    });

    assert.strictEqual(storage.has('mtc_id'), false, 'the contact ID is not sent with the withdrawal, so it goes right away');
    assert.strictEqual(document.cookie, 'mautic_device_id=site-device');

    await wait(50);
    withdrawals()[0].respond(0, '');

    assert.deepStrictEqual(answer, {success: false, sent: false}, 'the callback hears that nothing was sent');
    assert.strictEqual(storage.get('mautic_device_id'), 'stored-device', 'the device ID stays for another try');
    assert.strictEqual(document.cookie, 'mautic_device_id=site-device');

    mautic.withdrawTrackingConsent((success, sent) => {
        answer = {success, sent};
    });
    await wait(50);

    assert.strictEqual(withdrawals().length, 2);
    assert.ok(withdrawals()[1].body.includes('site-device') && withdrawals()[1].body.includes('stored-device'), 'the second try sends the same device IDs');

    withdrawals()[1].respond(200, JSON.stringify({success: 1}));

    assert.deepStrictEqual(answer, {success: true, sent: false});
    assert.strictEqual(storage.size, 0);
    assert.strictEqual(document.cookie, '');

    // The tracking script keeps timers running
    process.exit(0);
})().catch((error) => {
    console.error(error);
    process.exit(1);
});
