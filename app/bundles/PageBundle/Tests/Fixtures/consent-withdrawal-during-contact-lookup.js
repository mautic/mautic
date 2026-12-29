'use strict';

/**
 * Withdraws tracking consent while the lookup of the contact is on its way. The tracking script asks Mautic who the
 * visitor is after a page event went out as the tracking image, and the answer sets Mautic's cookie again. So the
 * withdrawal has to go out after it, and the answer must not store anything on the site.
 *
 * Usage: node consent-withdrawal-during-contact-lookup.js <path to the tracking script>
 */
const assert        = require('assert');
const createBrowser = require('./fake-browser');

const wait = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

/**
 * Sends a page event as the tracking image and returns the browser with the contact lookup that followed it.
 */
const browserWithLookupOnItsWay = async () => {
    const browser = createBrowser(process.argv[2]);
    const find    = (path) => browser.requests.find((request) => request.url.split('?')[0].endsWith(path));

    browser.window.mt('send', 'pageview');
    await wait(50);

    // An answer the script can't use, so the page event goes out as the tracking image
    find('/mtc/event').respond(500, '');
    browser.pixels[0].onload({type: 'load'});

    const lookup = find('/mtc');
    assert.ok(lookup, 'the contact is looked up once the image has loaded');

    return {...browser, find, lookup};
};

(async () => {
    const {document, mautic, requests, storage, find, lookup} = await browserWithLookupOnItsWay();

    let confirmed = null;
    mautic.withdrawTrackingConsent((success) => {
        confirmed = success;
    });
    await wait(50);

    assert.strictEqual(find('/mtc/withdraw'), undefined, 'the withdrawal waits for the lookup that is still on its way');
    assert.strictEqual(confirmed, null, 'nothing is confirmed before Mautic answered');

    lookup.respond(200, JSON.stringify({id: 5, sid: 'late-device', device_id: 'late-device'}));

    assert.strictEqual(document.cookie, '', 'an answer that comes after the withdrawal stores no cookie on the site');
    assert.strictEqual(storage.size, 0, 'nor anything in the local storage');

    await wait(50);

    const withdrawal = find('/mtc/withdraw');
    assert.ok(withdrawal, 'the withdrawal goes out once the lookup was answered');
    assert.ok(requests.indexOf(withdrawal) > requests.indexOf(lookup), 'so Mautic gets it with the cookie that answer has set');

    withdrawal.respond(200, JSON.stringify({success: 1}));

    assert.strictEqual(confirmed, true, 'the callback hears that Mautic confirmed it');
    assert.strictEqual(document.cookie, '', 'and no cookie is left on the site in the end');
    assert.strictEqual(storage.size, 0);

    // A lookup that fails releases the withdrawal just the same
    const failing = await browserWithLookupOnItsWay();
    failing.mautic.withdrawTrackingConsent();
    await wait(50);
    assert.strictEqual(failing.find('/mtc/withdraw'), undefined);

    failing.lookup.respond(500, '');
    await wait(50);
    assert.ok(failing.find('/mtc/withdraw'), 'the withdrawal goes out after a lookup that failed');
    assert.strictEqual(failing.document.cookie, '');

    // The tracking script keeps timers running
    process.exit(0);
})().catch((error) => {
    console.error(error);
    process.exit(1);
});
