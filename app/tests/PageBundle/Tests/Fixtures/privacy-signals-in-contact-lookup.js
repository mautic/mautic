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
const findLookup = (browser) => browser.requests.find((request) => 'GET' === request.method && request.url.split('?')[0].endsWith('/mtc'));
const signals = (url) => query(url).split('&').filter((pair) => /^(do_not_track|global_privacy_control)=/.test(pair));

/**
 * Returns the signal parameters of the image and of the lookup that followed it.
 */
const sendPageView = async (browserSignals, pageParameters, lookupUrlQuery) => {
    const browser = createBrowser(process.argv[2]);
    Object.assign(browser.window.navigator, browserSignals);

    if (lookupUrlQuery) {
        browser.mautic.contactIdUrl += '?' + lookupUrlQuery;
    }

    browser.window.mt('send', 'pageview', pageParameters || {});
    await wait(50);

    // An answer the script can't use, so the page view goes out as the tracking image
    browser.requests.find((request) => request.url.includes('/mtc/event')).respond(500, '');
    assert.strictEqual(browser.pixels.length, 1, 'the page view goes out as the tracking image');
    browser.pixels[0].onload({type: 'load'});

    const lookup = findLookup(browser);
    assert.ok(lookup, 'the contact is looked up once the image has loaded');

    return {image: signals(browser.pixels[0].url), lookup: signals(lookup.url), lookupQuery: query(lookup.url)};
};

/**
 * Returns the query of the lookup that follows a tracking image the site put on the page itself.
 */
const findPixelOnThePage = async (pixelUrl, browserSignals) => {
    const browser = createBrowser(process.argv[2]);
    Object.assign(browser.window.navigator, browserSignals || {});

    // The script looks for the image a moment after it has loaded, so the page still gets to have one
    browser.document.getElementsByTagName = (tagName) => ('img' === tagName ? [{src: pixelUrl, complete: true, naturalWidth: 1}] : []);
    await wait(50);

    const lookup = findLookup(browser);
    assert.ok(lookup, 'the contact is looked up once the image on the page was found');

    return query(lookup.url);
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
        assert.strictEqual(sent.lookupQuery, sent.lookup.join('&'), scenario.name + ': and nothing else from the page view');
    }

    // A lookup address that already has a query keeps it, and the signals are added to it
    const added = await sendPageView({globalPrivacyControl: true}, {}, 'site=1');
    assert.strictEqual(added.lookupQuery, 'site=1&do_not_track=false&global_privacy_control=true');

    // The parameters of an image on the page go with the lookup as they are written, in every spelling the server
    // reads as one of the two signals. A signal after the # was never sent to the server, so it isn't passed on.
    assert.strictEqual(
        await findPixelOnThePage('https://mautic.example/mtracking.gif?page_title=Page&%20do_not_track=1&do.not.track=1&global_privacy_control=%20true%20&do_not_track%00x=1&do_not_tracking=1#?global_privacy_control=1'),
        '%20do_not_track=1&do.not.track=1&global_privacy_control=%20true%20&do_not_track%00x=1'
    );
    assert.strictEqual(await findPixelOnThePage('https://mautic.example/mtracking.gif?page_title=Page#?do_not_track=1'), '');

    // PHP reads a bracket that is never closed as an underscore, so these two are signals for the server as well
    assert.strictEqual(
        await findPixelOnThePage('https://mautic.example/mtracking.gif?do[not_track=1&global[privacy.control=1&[do_not_track=1&do_not_tracked[=1'),
        'do[not_track=1&global[privacy.control=1'
    );

    // The image on the page was written without the browser, so the lookup adds the signals the browser sends. They
    // go last, where the server reads them over a parameter of the image that says otherwise.
    assert.strictEqual(
        await findPixelOnThePage('https://mautic.example/mtracking.gif?page_title=Page', {globalPrivacyControl: true}),
        'global_privacy_control=true'
    );
    assert.strictEqual(
        await findPixelOnThePage('https://mautic.example/mtracking.gif?page_title=Page', {doNotTrack: '1', globalPrivacyControl: true}),
        'do_not_track=true&global_privacy_control=true'
    );
    assert.strictEqual(
        await findPixelOnThePage('https://mautic.example/mtracking.gif?do_not_track=0&global.privacy.control=false', {doNotTrack: '1', globalPrivacyControl: true}),
        'do_not_track=0&global.privacy.control=false&do_not_track=true&global_privacy_control=true'
    );

    // The tracking script keeps timers running
    process.exit(0);
})().catch((error) => {
    console.error(error);
    process.exit(1);
});
