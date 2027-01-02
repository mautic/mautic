'use strict';

/**
 * Withdraws tracking consent on a site that Mautic's CORS settings let no answer through for, which is the default
 * for a site on another domain. Mautic still has to get the withdrawal, the script must not claim it was confirmed,
 * and the identifiers must not stay on the site once it was sent.
 *
 * Usage: node consent-withdrawal-refused-by-cors.js <path to the tracking script>
 */
const assert        = require('assert');
const createBrowser = require('./fake-browser');

const {document, mautic, requests, storage, beacons} = createBrowser(process.argv[2]);

document.cookie = 'mautic_device_id=site-device; path=/';
storage.set('mtc_id', '5');
storage.set('mautic_device_id', 'stored-device');

let answer = null;
mautic.withdrawTrackingConsent((success, sent) => {
    answer = {success, sent};
});

setTimeout(() => {
    const withdrawal = requests.find((request) => request.url.includes('/mtc/withdraw'));
    assert.ok(withdrawal, 'the withdrawal is tried as a normal request first');

    // What the browser reports when the CORS answer is missing
    withdrawal.respond(0, '');

    assert.strictEqual(beacons.length, 1, 'the withdrawal is sent again in a way that needs no CORS answer');
    assert.ok(beacons[0].url.includes('/mtc/withdraw'));
    assert.strictEqual(beacons[0].data, 'mautic_device_id=site-device%2Cstored-device', 'with the device IDs the site holds');
    assert.deepStrictEqual(answer, {success: false, sent: true}, 'the callback hears it was sent, not that it was confirmed');
    assert.strictEqual(storage.size, 0, 'the browser delivers the beacon, so no identifier stays in the local storage');
    assert.strictEqual(document.cookie, '', 'nor in a cookie of the site');

    // The tracking script keeps timers running
    process.exit(0);
}, 50);
