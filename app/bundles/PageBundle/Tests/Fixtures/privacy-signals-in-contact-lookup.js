'use strict';

/**
 * Sends a page view as the tracking image and checks the lookup of the contact that follows it. The lookup has to
 * carry the Do Not Track and Global Privacy Control parameters the page view went out with, so that Mautic decides
 * both requests the same way and doesn't recognise a visitor the image just left untracked.
 *
 * Usage: node privacy-signals-in-contact-lookup.js <path to the tracking script>
 */
const assert        = require('assert');
const createBrowser = require('./fake-browser');

const wait = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

const query   = (url) => (url.includes('?') ? url.slice(url.indexOf('?') + 1) : '');
const signals = (url) => query(url).split('&').filter((pair) => /^(do_not_track|global_privacy_control)=/.test(pair));

/**
 * Returns the signal parameters of the image and of the lookup that followed it.
 */
const sendPageView = async (browserSignals, pageParameters) => {
    const browser = createBrowser(process.argv[2]);
    Object.assign(browser.window.navigator, browserSignals);

    browser.window.mt('send', 'pageview', pageParameters || {});
    await wait(50);

    // An answer the script can't use, so the page view goes out as the tracking image
    browser.requests.find((request) => request.url.includes('/mtc/event')).respond(500, '');
    assert.strictEqual(browser.pixels.length, 1, 'the page view goes out as the tracking image');
    browser.pixels[0].onload({type: 'load'});

    const lookup = browser.requests.find((request) => 'GET' === request.method && request.url.split('?')[0].endsWith('/mtc'));
    assert.ok(lookup, 'the contact is looked up once the image has loaded');

    return {image: signals(browser.pixels[0].url), lookup: signals(lookup.url), lookupQuery: query(lookup.url)};
};

(async () => {
    const scenarios = [
        {
            name: 'no signal',
            browserSignals: {},
            expected: ['do_not_track=false', 'global_privacy_control=false'],
        },
        {
            name: 'Global Privacy Control in the browser',
            browserSignals: {globalPrivacyControl: true},
            expected: ['do_not_track=false', 'global_privacy_control=true'],
        },
        {
            name: 'Do Not Track in the browser',
            browserSignals: {doNotTrack: '1'},
            expected: ['global_privacy_control=false', 'do_not_track=true'],
        },
        {
            name: 'both signals in the browser',
            browserSignals: {doNotTrack: '1', globalPrivacyControl: true},
            expected: ['do_not_track=true', 'global_privacy_control=true'],
        },
        {
            name: 'an opt-out the page adds itself',
            browserSignals: {},
            pageParameters: {do_not_track: 1},
            expected: ['do_not_track=1', 'global_privacy_control=false'],
        },
        {
            name: 'a page that tries to take the signal of the browser away',
            browserSignals: {globalPrivacyControl: true},
            pageParameters: {global_privacy_control: false, 'global.privacy.control': 0},
            expected: ['do_not_track=false', 'global_privacy_control=true'],
        },
    ];

    for (const scenario of scenarios) {
        const sent = await sendPageView(scenario.browserSignals, scenario.pageParameters);

        assert.deepStrictEqual(sent.image, scenario.expected, scenario.name + ': the image carries the signals');
        assert.deepStrictEqual(sent.lookup, sent.image, scenario.name + ': the lookup carries the same signals, in the same order');
        assert.deepStrictEqual(sent.lookupQuery.split('&').filter(Boolean), sent.lookup, scenario.name + ': and nothing else from the page view');
    }

    // The tracking script keeps timers running
    process.exit(0);
})().catch((error) => {
    console.error(error);
    process.exit(1);
});
