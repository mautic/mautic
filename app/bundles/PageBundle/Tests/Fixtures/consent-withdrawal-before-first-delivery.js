'use strict';

/**
 * Withdraws tracking consent from a callback that runs before the first event is delivered. No page event may be
 * sent after that.
 *
 * Usage: node consent-withdrawal-before-first-delivery.js <path to the tracking script>
 */
const assert        = require('assert');
const createBrowser = require('./fake-browser');

const {window, mautic, requests, images} = createBrowser(process.argv[2]);

assert.strictEqual(typeof mautic.withdrawTrackingConsent, 'function', 'the tracking script offers the withdrawal');

mautic.beforeFirstEventDelivery(() => mautic.withdrawTrackingConsent());
window.mt('send', 'pageview');

setTimeout(() => {
    const urls = requests.map((request) => request.url);

    assert.ok(urls.some((url) => url.includes('/mtc/withdraw')), 'the withdrawal is sent');
    assert.deepStrictEqual(urls.filter((url) => url.includes('/mtc/event')), [], 'no page event is sent after the withdrawal');
    assert.deepStrictEqual(images.filter((url) => url.includes('mtracking.gif')), [], 'no tracking pixel is loaded after the withdrawal');

    // The tracking script keeps timers running
    process.exit(0);
}, 100);
